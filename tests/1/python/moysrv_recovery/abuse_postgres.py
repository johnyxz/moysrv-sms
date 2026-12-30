"""Durable PostgreSQL abuse policy for MOYSRV Recovery.

Only keyed subject fingerprints are persisted; raw IP addresses, phone numbers,
and account identifiers are deliberately outside this adapter.
"""
from __future__ import annotations

from datetime import datetime, timedelta, timezone
from typing import Iterable
from uuid import uuid4

from psycopg import AsyncConnection
from psycopg.rows import dict_row

from .core import (
    AbuseAction,
    AbuseDecision,
    AbuseEvaluation,
    AbuseLimit,
    AbuseLock,
    AbuseObservation,
    AbuseSubject,
    AbuseSubjectKind,
    ExceededAbuseLimit,
    new_ulid,
)


_KIND_TO_DB = {
    AbuseSubjectKind.IP: "ip",
    AbuseSubjectKind.PHONE: "phone",
    AbuseSubjectKind.ACCOUNT: "account",
}
_ACTION_TO_DB = {
    AbuseAction.RECOVERY_REQUEST: "recovery_request",
    AbuseAction.SMS_DISPATCH: "sms_dispatch",
    AbuseAction.GRANT_CLAIM: "grant_claim",
}


class AbuseStoreError(RuntimeError):
    """Abuse persistence contract or database schema error."""


def _subject_columns(subject: AbuseSubject) -> tuple[str, int, bytes]:
    return (
        _KIND_TO_DB[subject.kind],
        subject.fingerprint.key_version,
        subject.fingerprint.digest,
    )


def _lock(row: dict) -> AbuseLock:
    kind = {
        "ip": AbuseSubjectKind.IP,
        "phone": AbuseSubjectKind.PHONE,
        "account": AbuseSubjectKind.ACCOUNT,
    }[row["subject_kind"]]
    from .core import SubjectFingerprint
    subject = AbuseSubject(
        kind,
        SubjectFingerprint(row["fingerprint_key_version"], bytes(row["fingerprint_hash"])),
    )
    return AbuseLock(
        id=row["id"].strip(),
        subject=subject,
        reason_code=row["reason_code"],
        created_at=row["created_at"],
        expires_at=row["expires_at"],
        released_at=row["released_at"],
    )


class PostgresAbusePolicy:
    """Atomic rolling-window evaluator backed by PostgreSQL.

    Limits are supplied by application configuration; this class deliberately
    invents no thresholds. A subject over a configured limit requires additional
    verification. An active explicit lock denies the observation.

    Advisory transaction locks serialize evaluations for each fingerprint across
    workers, so concurrent requests cannot all pass a threshold check based on a
    stale counter. Hash collisions only cause extra serialization, not bypass.
    """

    def __init__(self, conninfo: str, limits: Iterable[AbuseLimit] = ()):
        if not isinstance(conninfo, str) or not conninfo.strip():
            raise ValueError("conninfo must be a non-empty PostgreSQL connection string")
        self._conninfo = conninfo
        self._limits = tuple(limits)
        if any(not isinstance(limit, AbuseLimit) for limit in self._limits):
            raise TypeError("limits must contain AbuseLimit values")
        keys = [(item.action, item.subject_kind) for item in self._limits]
        if len(keys) != len(set(keys)):
            raise ValueError("only one limit may be configured per action and subject kind")

    async def _connect(self):
        return await AsyncConnection.connect(
            self._conninfo, row_factory=dict_row, autocommit=False
        )

    async def verify_schema(self) -> None:
        expected = {
            "recovery_abuse_events": {
                "id", "observation_id", "action", "subject_kind",
                "fingerprint_key_version", "fingerprint_hash", "observed_at",
            },
            "recovery_abuse_locks": {
                "id", "subject_kind", "fingerprint_key_version",
                "fingerprint_hash", "reason_code", "created_at",
                "expires_at", "released_at",
            },
        }
        async with await self._connect() as conn:
            async with conn.cursor() as cur:
                await cur.execute(
                    """
                    SELECT table_name, column_name
                      FROM information_schema.columns
                     WHERE table_schema = 'public'
                       AND table_name IN ('recovery_abuse_events', 'recovery_abuse_locks')
                    """
                )
                actual: dict[str, set[str]] = {}
                for row in await cur.fetchall():
                    actual.setdefault(row["table_name"], set()).add(row["column_name"])
        missing = {
            table: sorted(columns - actual.get(table, set()))
            for table, columns in expected.items()
            if columns - actual.get(table, set())
        }
        if missing:
            raise AbuseStoreError(f"incompatible abuse schema; missing columns: {missing}")

    async def evaluate(self, observation: AbuseObservation) -> AbuseEvaluation:
        if not isinstance(observation, AbuseObservation):
            raise TypeError("observation must be an AbuseObservation")

        # Stable ordering prevents deadlocks when observations contain several
        # subjects and concurrent requests overlap only partially.
        subjects = sorted(
            observation.subjects,
            key=lambda item: (
                _KIND_TO_DB[item.kind],
                item.fingerprint.key_version,
                item.fingerprint.digest,
            ),
        )
        action = _ACTION_TO_DB[observation.action]
        observation_id = uuid4()
        matched_lock_ids: set[str] = set()
        exceeded: set[ExceededAbuseLimit] = set()

        async with await self._connect() as conn:
            async with conn.transaction():
                async with conn.cursor() as cur:
                    for subject in subjects:
                        kind, version, digest = _subject_columns(subject)
                        lock_key = f"{kind}:{version}:{digest.hex()}"
                        await cur.execute(
                            "SELECT pg_advisory_xact_lock(hashtextextended(%s, 0))",
                            (lock_key,),
                        )

                    for subject in subjects:
                        kind, version, digest = _subject_columns(subject)
                        await cur.execute(
                            """
                            INSERT INTO public.recovery_abuse_events
                                (observation_id, action, subject_kind,
                                 fingerprint_key_version, fingerprint_hash, observed_at)
                            VALUES (%s, %s, %s, %s, %s, %s)
                            """,
                            (observation_id, action, kind, version, digest,
                             observation.observed_at),
                        )

                    for subject in subjects:
                        kind, version, digest = _subject_columns(subject)
                        await cur.execute(
                            """
                            SELECT id
                              FROM public.recovery_abuse_locks
                             WHERE subject_kind = %s
                               AND fingerprint_key_version = %s
                               AND fingerprint_hash = %s
                               AND created_at <= %s
                               AND released_at IS NULL
                               AND (expires_at IS NULL OR expires_at > %s)
                             ORDER BY created_at, id
                            """,
                            (kind, version, digest,
                             observation.observed_at, observation.observed_at),
                        )
                        matched_lock_ids.update(
                            row["id"].strip() for row in await cur.fetchall()
                        )

                    # One logical observation may have a fingerprint row for
                    # every retained key version. Count distinct observation_id
                    # so key rotation does not multiply attempts or reset limits.
                    for kind_enum in AbuseSubjectKind:
                        kind_subjects = [
                            item for item in subjects if item.kind is kind_enum
                        ]
                        if not kind_subjects:
                            continue
                        kind = _KIND_TO_DB[kind_enum]
                        for limit in self._limits:
                            if (
                                limit.action is not observation.action
                                or limit.subject_kind is not kind_enum
                            ):
                                continue
                            cutoff = observation.observed_at - limit.window
                            alternatives = " OR ".join(
                                "(fingerprint_key_version = %s AND fingerprint_hash = %s)"
                                for _ in kind_subjects
                            )
                            fingerprint_params = [
                                value
                                for item in kind_subjects
                                for value in (
                                    item.fingerprint.key_version,
                                    item.fingerprint.digest,
                                )
                            ]
                            await cur.execute(
                                f"""
                                SELECT count(DISTINCT observation_id) AS attempts
                                  FROM public.recovery_abuse_events
                                 WHERE action = %s
                                   AND subject_kind = %s
                                   AND ({alternatives})
                                   AND observed_at > %s
                                   AND observed_at <= %s
                                """,
                                (action, kind, *fingerprint_params, cutoff,
                                 observation.observed_at),
                            )
                            attempts = (await cur.fetchone())["attempts"]
                            if attempts > limit.max_attempts:
                                exceeded.add(ExceededAbuseLimit(
                                    limit.action, limit.subject_kind,
                                    limit.max_attempts, limit.window,
                                ))

        exceeded_limits = tuple(sorted(
            exceeded,
            key=lambda item: (
                _ACTION_TO_DB[item.action],
                _KIND_TO_DB[item.subject_kind],
                item.max_attempts,
                item.window.total_seconds(),
            ),
        ))
        locks = tuple(sorted(matched_lock_ids))
        reasons = []
        if locks:
            reasons.append("active_abuse_lock")
        if exceeded_limits:
            reasons.append("abuse_limit_exceeded")
        if locks:
            decision = AbuseDecision.DENY
        elif exceeded_limits:
            decision = AbuseDecision.REQUIRE_ADDITIONAL_VERIFICATION
        else:
            decision = AbuseDecision.ALLOW
        return AbuseEvaluation(
            decision=decision,
            matched_lock_ids=locks,
            exceeded_limits=exceeded_limits,
            reason_codes=tuple(reasons),
        )

    async def create_lock(self, lock: AbuseLock) -> None:
        if not isinstance(lock, AbuseLock):
            raise TypeError("lock must be an AbuseLock")
        kind, version, digest = _subject_columns(lock.subject)
        async with await self._connect() as conn:
            async with conn.transaction():
                async with conn.cursor() as cur:
                    key = f"{kind}:{version}:{digest.hex()}"
                    await cur.execute(
                        "SELECT pg_advisory_xact_lock(hashtextextended(%s, 0))",
                        (key,),
                    )
                    await cur.execute(
                        """
                        INSERT INTO public.recovery_abuse_locks
                            (id, subject_kind, fingerprint_key_version,
                             fingerprint_hash, reason_code, created_at,
                             expires_at, released_at)
                        VALUES (%s, %s, %s, %s, %s, %s, %s, %s)
                        """,
                        (lock.id, kind, version, digest, lock.reason_code,
                         lock.created_at, lock.expires_at, lock.released_at),
                    )

    async def get_lock(self, lock_id: str) -> AbuseLock | None:
        async with await self._connect() as conn:
            async with conn.cursor() as cur:
                await cur.execute(
                    """
                    SELECT id, subject_kind, fingerprint_key_version,
                           fingerprint_hash, reason_code, created_at,
                           expires_at, released_at
                      FROM public.recovery_abuse_locks
                     WHERE id = %s
                    """,
                    (lock_id,),
                )
                row = await cur.fetchone()
                return _lock(row) if row else None

    async def release_lock(self, lock_id: str, now: datetime | None = None) -> AbuseLock:
        """Release an active lock under a row lock; expired locks remain historical."""
        now = now or datetime.now(timezone.utc)
        async with await self._connect() as conn:
            async with conn.transaction():
                async with conn.cursor() as cur:
                    await cur.execute(
                        """
                        SELECT id, subject_kind, fingerprint_key_version,
                               fingerprint_hash, reason_code, created_at,
                               expires_at, released_at
                          FROM public.recovery_abuse_locks
                         WHERE id = %s
                         FOR UPDATE
                        """,
                        (lock_id,),
                    )
                    row = await cur.fetchone()
                    if row is None:
                        raise AbuseStoreError("abuse lock not found")
                    lock = _lock(row)
                    lock.release(now)
                    await cur.execute(
                        """
                        UPDATE public.recovery_abuse_locks
                           SET released_at = %s
                         WHERE id = %s
                        """,
                        (lock.released_at, lock.id),
                    )
                    return lock


__all__ = ["AbuseStoreError", "PostgresAbusePolicy"]
