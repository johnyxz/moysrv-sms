"""PostgreSQL integration tests; enabled when RECOVERY_TEST_DSN is set."""
from __future__ import annotations

import asyncio
import os
import time
import unittest
from datetime import datetime, timedelta, timezone
from hashlib import sha256

from psycopg import AsyncConnection

from moysrv_recovery.core import OperationTransitionError, RecoveryGrant, new_ulid
from moysrv_recovery.postgres import PostgresRecoveryStore

DSN = os.environ.get("RECOVERY_TEST_DSN")


@unittest.skipUnless(DSN, "RECOVERY_TEST_DSN is not configured")
class PostgresRecoveryStoreTests(unittest.IsolatedAsyncioTestCase):
    async def asyncSetUp(self):
        self.store = PostgresRecoveryStore(DSN)
        async with await AsyncConnection.connect(DSN) as conn:
            await conn.execute(
                "TRUNCATE public.recovery_operations, public.recovery_grants CASCADE"
            )
            await conn.commit()

    async def _insert_grant(self, token: bytes, ttl_seconds: float = 300) -> bytes:
        token_hash = sha256(token).digest()
        async with await AsyncConnection.connect(DSN) as conn:
            await conn.execute(
                """
                INSERT INTO public.recovery_grants
                    (id, identity_provider, subject_id, token_hash,
                     created_at, expires_at)
                VALUES (
                    %s, 'test', '@integration:moysrv.ru', %s,
                    clock_timestamp(),
                    clock_timestamp() + (%s * interval '1 second')
                )
                """,
                ("01JGFJJZ000000000000000001", token_hash, ttl_seconds),
            )
            await conn.commit()
        return token_hash

    async def test_schema_check_and_atomic_single_claim(self):
        await self.store.verify_schema()
        token_hash = await self._insert_grant(b"concurrent-claim")
        first, second = await asyncio.gather(
            self.store.claim(token_hash), self.store.claim(token_hash)
        )
        self.assertEqual(sum(item is not None for item in (first, second)), 1)
        claimed = first or second
        self.assertIsNotNone(claimed)
        grant, operation = claimed
        self.assertEqual(grant.id, operation.grant_id)
        self.assertEqual(operation.status.value, "Claimed")
        self.assertIsNone(await self.store.claim(token_hash))

    async def test_lease_takeover_fences_old_worker(self):
        token_hash = await self._insert_grant(b"lease-fencing")
        claimed = await self.store.claim(token_hash)
        self.assertIsNotNone(claimed)
        _, operation = claimed

        first_attempt = await self.store.begin_provisioning(
            operation.id, timedelta(milliseconds=100)
        )
        await asyncio.sleep(0.2)
        second_attempt = await self.store.begin_provisioning(
            operation.id, timedelta(seconds=10)
        )
        self.assertEqual((first_attempt, second_attempt), (1, 2))

        with self.assertRaises(OperationTransitionError) as raised:
            await self.store.mark_completed(operation.id, first_attempt)
        self.assertEqual(raised.exception.code, OperationTransitionError.STALE_ATTEMPT)

        await self.store.mark_completed(operation.id, second_attempt)
        current = await self.store.get_operation(operation.id)
        self.assertEqual(current.status.value, "Completed")
        self.assertIsNone(current.lease_until)

    async def test_expiry_is_persisted_when_worker_attempts_to_start(self):
        token_hash = await self._insert_grant(b"expiry-transition", 0.15)
        claimed = await self.store.claim(token_hash)
        self.assertIsNotNone(claimed)
        _, operation = claimed
        await asyncio.sleep(0.2)

        with self.assertRaises(OperationTransitionError) as raised:
            await self.store.begin_provisioning(operation.id, timedelta(seconds=5))
        self.assertEqual(raised.exception.code, OperationTransitionError.EXPIRED)

        current = await self.store.get_operation(operation.id)
        self.assertEqual(current.status.value, "Expired")
        self.assertIsNone(current.lease_until)


    async def test_insert_grant_round_trip_and_claim(self):
        now = datetime.now(timezone.utc)
        grant = RecoveryGrant(
            new_ulid(now), "moysrv", "@issued:moysrv.ru",
            sha256(b"issued-bearer").digest(), "192.0.2.44",
            "integration-agent", "Test User", now,
            now + timedelta(minutes=5),
        )
        stored = await self.store.insert_grant(grant)
        self.assertEqual(stored.id, grant.id)
        self.assertEqual(stored.token_hash, grant.token_hash)
        self.assertEqual(str(stored.requester_ip), "192.0.2.44")
        self.assertIsNone(stored.consumed_at)

        claimed = await self.store.claim(grant.token_hash)
        self.assertIsNotNone(claimed)
        claimed_grant, operation = claimed
        self.assertEqual(claimed_grant.id, grant.id)
        self.assertEqual(operation.grant_id, grant.id)

    async def test_insert_grant_rejects_consumed_domain_object(self):
        now = datetime.now(timezone.utc)
        grant = RecoveryGrant(
            new_ulid(now), "moysrv", "@issued:moysrv.ru",
            b"g" * 32, None, None, None, now,
            now + timedelta(minutes=5), now,
        )
        with self.assertRaises(ValueError):
            await self.store.insert_grant(grant)


from moysrv_recovery.abuse_postgres import PostgresAbusePolicy
from moysrv_recovery.fingerprints import AbuseFingerprintKeyring
from moysrv_recovery.core import (
    AbuseAction, AbuseDecision, AbuseLimit, AbuseLock, AbuseObservation,
    AbuseSubject, AbuseSubjectKind, SubjectFingerprint, new_ulid,
)


@unittest.skipUnless(DSN, "RECOVERY_TEST_DSN is not configured")
class PostgresAbusePolicyTests(unittest.IsolatedAsyncioTestCase):
    async def asyncSetUp(self):
        async with await AsyncConnection.connect(DSN) as conn:
            await conn.execute(
                "TRUNCATE public.recovery_abuse_events, public.recovery_abuse_locks RESTART IDENTITY"
            )
            await conn.commit()

    def _subject(self, digest: bytes = b"f" * 32):
        return AbuseSubject(
            AbuseSubjectKind.PHONE,
            SubjectFingerprint(1, digest),
        )

    async def test_schema_and_rolling_window_limit(self):
        limit = AbuseLimit(
            AbuseAction.SMS_DISPATCH, AbuseSubjectKind.PHONE,
            max_attempts=2, window=timedelta(minutes=1),
        )
        policy = PostgresAbusePolicy(DSN, [limit])
        await policy.verify_schema()
        subject = self._subject()
        now = datetime.now(timezone.utc)
        results = await asyncio.gather(*[
            policy.evaluate(AbuseObservation(
                AbuseAction.SMS_DISPATCH, (subject,), now
            ))
            for _ in range(8)
        ])
        self.assertEqual(
            sum(result.decision is AbuseDecision.ALLOW for result in results), 2
        )
        self.assertEqual(
            sum(result.decision is AbuseDecision.REQUIRE_ADDITIONAL_VERIFICATION
                for result in results), 6
        )
        self.assertTrue(all(
            result.exceeded_limits
            for result in results
            if result.decision is AbuseDecision.REQUIRE_ADDITIONAL_VERIFICATION
        ))

    async def test_old_events_do_not_count_in_current_window(self):
        limit = AbuseLimit(
            AbuseAction.RECOVERY_REQUEST, AbuseSubjectKind.IP,
            max_attempts=1, window=timedelta(minutes=5),
        )
        policy = PostgresAbusePolicy(DSN, [limit])
        subject = AbuseSubject(
            AbuseSubjectKind.IP, SubjectFingerprint(3, b"i" * 32)
        )
        now = datetime.now(timezone.utc)
        old = AbuseObservation(
            AbuseAction.RECOVERY_REQUEST, (subject,), now - timedelta(minutes=10)
        )
        await policy.evaluate(old)
        current = await policy.evaluate(AbuseObservation(
            AbuseAction.RECOVERY_REQUEST, (subject,), now
        ))
        self.assertIs(current.decision, AbuseDecision.ALLOW)

    async def test_lock_denies_until_explicit_release(self):
        policy = PostgresAbusePolicy(DSN)
        subject = self._subject(b"l" * 32)
        now = datetime.now(timezone.utc)
        lock = AbuseLock(
            new_ulid(now), subject, "manual_review", now,
            now + timedelta(minutes=10),
        )
        await policy.create_lock(lock)
        denied = await policy.evaluate(AbuseObservation(
            AbuseAction.GRANT_CLAIM, (subject,), now + timedelta(seconds=1)
        ))
        self.assertIs(denied.decision, AbuseDecision.DENY)
        self.assertEqual(denied.matched_lock_ids, (lock.id,))
        released = await policy.release_lock(
            lock.id, now + timedelta(seconds=2)
        )
        self.assertEqual(released.released_at, now + timedelta(seconds=2))
        allowed = await policy.evaluate(AbuseObservation(
            AbuseAction.GRANT_CLAIM, (subject,), now + timedelta(seconds=3)
        ))
        self.assertIs(allowed.decision, AbuseDecision.ALLOW)

    async def test_fingerprints_are_stored_without_raw_subject_values(self):
        policy = PostgresAbusePolicy(DSN)
        subject = self._subject(b"h" * 32)
        now = datetime.now(timezone.utc)
        await policy.evaluate(AbuseObservation(
            AbuseAction.SMS_DISPATCH, (subject,), now
        ))
        async with await AsyncConnection.connect(DSN) as conn:
            row = await (await conn.execute(
                """
                SELECT subject_kind, fingerprint_key_version, fingerprint_hash
                  FROM public.recovery_abuse_events
                 LIMIT 1
                """
            )).fetchone()
        self.assertEqual(row, ("phone", 1, b"h" * 32))


    async def test_key_rotation_keeps_old_locks_and_rolling_counts(self):
        old = AbuseFingerprintKeyring({1: b"a" * 32}, 1)
        rotated = AbuseFingerprintKeyring(
            {1: b"a" * 32, 2: b"b" * 32}, 2
        )
        old_subjects = old.phone_subjects("+4915112345678")
        all_subjects = rotated.phone_subjects("+4915112345678")
        self.assertEqual(len(old_subjects), 1)
        self.assertEqual(len(all_subjects), 2)

        policy = PostgresAbusePolicy(DSN, [
            AbuseLimit(
                AbuseAction.SMS_DISPATCH, AbuseSubjectKind.PHONE,
                max_attempts=1, window=timedelta(minutes=1),
            )
        ])
        now = datetime.now(timezone.utc)
        lock = AbuseLock(
            new_ulid(now), old_subjects[0], "legacy_key_lock", now,
            now + timedelta(minutes=5),
        )
        await policy.create_lock(lock)

        first = await policy.evaluate(AbuseObservation(
            AbuseAction.SMS_DISPATCH, old_subjects, now
        ))
        self.assertIs(first.decision, AbuseDecision.DENY)

        # Use a distinct fingerprint pair without the lock to verify counters:
        # first observation under v1, second after rotation under v1+v2.
        other_old = old.phone_subjects("+4915112345679")
        other_all = rotated.phone_subjects("+4915112345679")
        await policy.evaluate(AbuseObservation(
            AbuseAction.SMS_DISPATCH, other_old, now
        ))
        second = await policy.evaluate(AbuseObservation(
            AbuseAction.SMS_DISPATCH, other_all, now + timedelta(seconds=1)
        ))
        self.assertIs(
            second.decision, AbuseDecision.REQUIRE_ADDITIONAL_VERIFICATION
        )


if __name__ == "__main__":
    unittest.main()
