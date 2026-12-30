"""Async PostgreSQL persistence for MOYSRV Recovery.

Requires psycopg 3. All state transitions are serialized with row locks and
re-validated by the domain state machine before being committed.
"""
from __future__ import annotations

import ipaddress
from datetime import datetime, timedelta, timezone
from typing import Optional

from psycopg import AsyncConnection
from psycopg.rows import dict_row

from .core import (
    OperationTransitionError,
    RecoveryGrant,
    RecoveryOperation,
    RecoveryOperationStatus,
    new_ulid,
)


class RecoveryStoreError(RuntimeError):
    """Persistence contract or database schema error."""


def _grant(row: dict) -> RecoveryGrant:
    ip = row["requester_ip"]
    if ip is not None:
        # psycopg decodes inet as an ipaddress interface (address/prefix).
        ip = ip.ip if hasattr(ip, "ip") else ipaddress.ip_address(str(ip).split("/")[0])
    return RecoveryGrant(
        id=row["id"].strip(),
        identity_provider=row["identity_provider"],
        subject_id=row["subject_id"],
        token_hash=bytes(row["token_hash"]),
        requester_ip=ip,
        user_agent=row["user_agent"],
        human_name=row["human_name"],
        created_at=row["created_at"],
        expires_at=row["expires_at"],
        consumed_at=row["consumed_at"],
    )


def _operation(row: dict) -> RecoveryOperation:
    return RecoveryOperation(
        id=row["id"].strip(),
        grant_id=row["grant_id"].strip(),
        status=RecoveryOperationStatus(str(row["status"]).capitalize()),
        attempt_count=row["attempt_count"],
        created_at=row["created_at"],
        updated_at=row["updated_at"],
        expires_at=row["expires_at"],
        lease_until=row["lease_until"],
        last_error_code=row["last_error_code"],
    )


class PostgresRecoveryStore:
    """Persistence adapter for the existing recovery_grants/operations schema.

    conninfo is a libpq connection string. Connections are short-lived so this
    adapter does not own a process-global pool and can be used by ASGI workers.
    """

    def __init__(self, conninfo: str):
        if not isinstance(conninfo, str) or not conninfo.strip():
            raise ValueError("conninfo must be a non-empty PostgreSQL connection string")
        self._conninfo = conninfo

    async def _connect(self):
        return await AsyncConnection.connect(
            self._conninfo, row_factory=dict_row, autocommit=False
        )

    async def verify_schema(self) -> None:
        """Read-only compatibility check; never creates or alters tables."""
        expected = {
            "recovery_grants": {
                "id", "identity_provider", "subject_id", "token_hash",
                "requester_ip", "user_agent", "human_name", "created_at",
                "expires_at", "consumed_at",
            },
            "recovery_operations": {
                "id", "grant_id", "status", "attempt_count", "created_at",
                "updated_at", "expires_at", "lease_until", "last_error_code",
            },
        }
        async with await self._connect() as conn:
            async with conn.cursor() as cur:
                await cur.execute(
                    """
                    SELECT table_name, column_name, data_type
                    FROM information_schema.columns
                    WHERE table_schema = 'public'
                      AND table_name IN ('recovery_grants', 'recovery_operations')
                    """
                )
                actual: dict[str, set[str]] = {}
                types: dict[tuple[str, str], str] = {}
                for row in await cur.fetchall():
                    actual.setdefault(row["table_name"], set()).add(row["column_name"])
                    types[(row["table_name"], row["column_name"])] = row["data_type"]
        missing = {
            table: sorted(columns - actual.get(table, set()))
            for table, columns in expected.items()
            if columns - actual.get(table, set())
        }
        if missing:
            raise RecoveryStoreError(f"incompatible Recovery schema; missing columns: {missing}")
        counter_type = types.get(("recovery_operations", "attempt_count"))
        if counter_type != "bigint":
            raise RecoveryStoreError(
                "incompatible recovery_operations.attempt_count type: "
                f"expected bigint after migration 0003, found {counter_type!r}"
            )

    async def insert_grant(self, grant: RecoveryGrant) -> RecoveryGrant:
        """Persist a newly issued, unconsumed grant and return the database row."""
        if not isinstance(grant, RecoveryGrant):
            raise TypeError("grant must be a RecoveryGrant")
        if grant.consumed_at is not None:
            raise ValueError("new recovery grant must not already be consumed")
        if grant.expires_at <= grant.created_at:
            raise ValueError("grant expiry must be later than creation")
        if not isinstance(grant.token_hash, bytes) or len(grant.token_hash) != 32:
            raise ValueError("token_hash must contain exactly 32 bytes")

        async with await self._connect() as conn:
            async with conn.transaction():
                async with conn.cursor() as cur:
                    await cur.execute(
                        """
                        INSERT INTO public.recovery_grants
                            (id, identity_provider, subject_id, token_hash,
                             requester_ip, user_agent, human_name, created_at,
                             expires_at, consumed_at)
                        VALUES (%s, %s, %s, %s, %s, %s, %s, %s, %s, NULL)
                        RETURNING id, identity_provider, subject_id, token_hash,
                                  requester_ip, user_agent, human_name, created_at,
                                  expires_at, consumed_at
                        """,
                        (
                            grant.id, grant.identity_provider, grant.subject_id,
                            grant.token_hash, grant.requester_ip, grant.user_agent,
                            grant.human_name, grant.created_at, grant.expires_at,
                        ),
                    )
                    return _grant(await cur.fetchone())

    async def claim(self, token_hash: bytes) -> Optional[tuple[RecoveryGrant, RecoveryOperation]]:
        """Consume a grant and create its operation in one transaction.

        A failed insert rolls back consumption. Concurrent claims serialize on
        the grant row; only one transaction can return the grant.
        """
        if not isinstance(token_hash, bytes) or len(token_hash) != 32:
            raise ValueError("token_hash must contain exactly 32 bytes")
        async with await self._connect() as conn:
            async with conn.transaction():
                async with conn.cursor() as cur:
                    await cur.execute(
                        """
                        UPDATE public.recovery_grants
                           SET consumed_at = statement_timestamp()
                         WHERE token_hash = %s
                           AND consumed_at IS NULL
                           AND expires_at > statement_timestamp()
                        RETURNING id, identity_provider, subject_id, token_hash,
                                  requester_ip, user_agent, human_name, created_at,
                                  expires_at, consumed_at
                        """,
                        (token_hash,),
                    )
                    row = await cur.fetchone()
                    if row is None:
                        return None
                    grant = _grant(row)
                    now = row["consumed_at"]
                    if grant.expires_at <= now:
                        return None
                    operation = RecoveryOperation.new(grant.id, now, grant.expires_at)
                    await cur.execute(
                        """
                        INSERT INTO public.recovery_operations
                            (id, grant_id, status, attempt_count, created_at,
                             updated_at, expires_at, lease_until, last_error_code)
                        VALUES (%s, %s, 'claimed', 0, %s, %s, %s, NULL, NULL)
                        RETURNING id, grant_id, status, attempt_count, created_at,
                                  updated_at, expires_at, lease_until, last_error_code
                        """,
                        (
                            operation.id, operation.grant_id, operation.created_at,
                            operation.updated_at, operation.expires_at,
                        ),
                    )
                    return grant, _operation(await cur.fetchone())

    async def consume(self, token_hash: bytes) -> Optional[RecoveryGrant]:
        """Compatibility method for RecoveryGrantStore; prefer claim()."""
        if not isinstance(token_hash, bytes) or len(token_hash) != 32:
            raise ValueError("token_hash must contain exactly 32 bytes")
        async with await self._connect() as conn:
            async with conn.cursor() as cur:
                await cur.execute(
                    """
                    UPDATE public.recovery_grants
                       SET consumed_at = statement_timestamp()
                     WHERE token_hash = %s
                       AND consumed_at IS NULL
                       AND expires_at > statement_timestamp()
                    RETURNING id, identity_provider, subject_id, token_hash,
                              requester_ip, user_agent, human_name, created_at,
                              expires_at, consumed_at
                    """,
                    (token_hash,),
                )
                row = await cur.fetchone()
                return _grant(row) if row else None

    async def get_grant_for_operation(self, operation_id: str) -> Optional[RecoveryGrant]:
        """Load the consumed grant associated with a durable operation for retry workers."""
        async with await self._connect() as conn:
            async with conn.cursor() as cur:
                await cur.execute(
                    """
                    SELECT g.id, g.identity_provider, g.subject_id, g.token_hash,
                           g.requester_ip, g.user_agent, g.human_name,
                           g.created_at, g.expires_at, g.consumed_at
                      FROM public.recovery_grants AS g
                      JOIN public.recovery_operations AS o ON o.grant_id = g.id
                     WHERE o.id = %s
                    """,
                    (operation_id,),
                )
                row = await cur.fetchone()
                return _grant(row) if row else None

    async def get_operation(self, operation_id: str) -> Optional[RecoveryOperation]:
        async with await self._connect() as conn:
            async with conn.cursor() as cur:
                await cur.execute(
                    """
                    SELECT id, grant_id, status, attempt_count, created_at,
                           updated_at, expires_at, lease_until, last_error_code
                    FROM public.recovery_operations WHERE id = %s
                    """,
                    (operation_id,),
                )
                row = await cur.fetchone()
                return _operation(row) if row else None

    async def begin_provisioning(
        self, operation_id: str, lease_duration: timedelta
    ) -> int:
        expired = False
        attempt = 0
        async with await self._connect() as conn:
            async with conn.transaction():
                async with conn.cursor() as cur:
                    row = await self._lock_operation(cur, operation_id)
                    op = _operation(row)
                    now = await self._database_now(cur)
                    if now >= op.expires_at:
                        op.expire(now)
                        await cur.execute(
                            """
                            UPDATE public.recovery_operations
                               SET status = 'expired', updated_at = %s,
                                   lease_until = NULL
                             WHERE id = %s
                            """,
                            (now, operation_id),
                        )
                        expired = True
                    else:
                        attempt = op.begin_provisioning(now, lease_duration)
                        await cur.execute(
                            """
                            UPDATE public.recovery_operations
                               SET status = 'provisioning', attempt_count = %s,
                                   updated_at = %s, lease_until = %s,
                                   last_error_code = NULL
                             WHERE id = %s
                            """,
                            (op.attempt_count, op.updated_at, op.lease_until, operation_id),
                        )
        if expired:
            raise OperationTransitionError(OperationTransitionError.EXPIRED)
        return attempt

    async def mark_retryable(self, operation_id: str, attempt: int, error_code: str) -> None:
        await self._finish_attempt(operation_id, attempt, "retryable", error_code)

    async def mark_failed(self, operation_id: str, attempt: int, error_code: str) -> None:
        await self._finish_attempt(operation_id, attempt, "failed", error_code)

    async def mark_completed(self, operation_id: str, attempt: int) -> None:
        await self._finish_attempt(operation_id, attempt, "completed", None)

    async def _finish_attempt(
        self, operation_id: str, attempt: int, target: str, error_code: Optional[str]
    ) -> None:
        if target not in {"retryable", "failed", "completed"}:
            raise ValueError("invalid terminal transition")
        expired = False
        async with await self._connect() as conn:
            async with conn.transaction():
                async with conn.cursor() as cur:
                    row = await self._lock_operation(cur, operation_id)
                    op = _operation(row)
                    now = await self._database_now(cur)
                    if now >= op.expires_at:
                        op.expire(now)
                        await cur.execute(
                            """
                            UPDATE public.recovery_operations
                               SET status = 'expired', updated_at = %s,
                                   lease_until = NULL
                             WHERE id = %s
                            """,
                            (now, operation_id),
                        )
                        expired = True
                    else:
                        if target == "retryable":
                            op.mark_retryable(now, attempt, error_code or "unknown")
                        elif target == "failed":
                            op.mark_failed(now, attempt, error_code or "unknown")
                        else:
                            op.mark_completed(now, attempt)
                        await cur.execute(
                            """
                            UPDATE public.recovery_operations
                               SET status = %s, updated_at = %s, lease_until = NULL,
                                   last_error_code = %s
                             WHERE id = %s
                            """,
                            (target, op.updated_at, op.last_error_code, operation_id),
                        )
        if expired:
            raise OperationTransitionError(OperationTransitionError.EXPIRED)

    async def expire_due_operations(self, limit: int = 100) -> int:
        if isinstance(limit, bool) or not isinstance(limit, int) or not 1 <= limit <= 10000:
            raise ValueError("limit must be between 1 and 10000")
        async with await self._connect() as conn:
            async with conn.transaction():
                async with conn.cursor() as cur:
                    await cur.execute(
                        """
                        WITH due AS (
                            SELECT id
                              FROM public.recovery_operations
                             WHERE status NOT IN ('completed', 'failed', 'expired')
                               AND expires_at <= statement_timestamp()
                             ORDER BY expires_at
                             FOR UPDATE SKIP LOCKED
                             LIMIT %s
                        )
                        UPDATE public.recovery_operations AS op
                           SET status = 'expired',
                               updated_at = statement_timestamp(),
                               lease_until = NULL
                          FROM due
                         WHERE op.id = due.id
                        """,
                        (limit,),
                    )
                    return cur.rowcount

    async def _lock_operation(self, cur, operation_id: str) -> dict:
        await cur.execute(
            """
            SELECT id, grant_id, status, attempt_count, created_at,
                   updated_at, expires_at, lease_until, last_error_code
              FROM public.recovery_operations
             WHERE id = %s
             FOR UPDATE
            """,
            (operation_id,),
        )
        row = await cur.fetchone()
        if row is None:
            raise RecoveryStoreError("recovery operation not found")
        return row

    async def _database_now(self, cur) -> datetime:
        await cur.execute("SELECT statement_timestamp() AS now")
        return (await cur.fetchone())["now"].astimezone(timezone.utc)
