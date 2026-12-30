"""PostgreSQL integration tests; enabled when RECOVERY_TEST_DSN is set."""
from __future__ import annotations

import asyncio
import os
import time
import unittest
from datetime import datetime, timedelta, timezone
from hashlib import sha256

from psycopg import AsyncConnection

from moysrv_recovery.core import OperationTransitionError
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


if __name__ == "__main__":
    unittest.main()
