from datetime import datetime, timedelta, timezone
import unittest
from uuid import uuid4

from moysrv_recovery import (
    AccountLinkStatus, AccountLinkResponse, ContractError, MatrixIdentity,
    VerifiedPhoneResponse, RecoveryOperation, RecoveryOperationStatus,
    OperationTransitionError, AbuseLock, AbuseSubject, AbuseSubjectKind,
    SubjectFingerprint, AbuseModelError, RecoveryGrant,
)


class ProtocolTests(unittest.TestCase):
    def test_identity_validation_and_active_link(self):
        identity = MatrixIdentity("https://auth.moysrv.ru/", "subject")
        identity.validate()
        AccountLinkResponse(uuid4(), identity, AccountLinkStatus.ACTIVE).validate_for_recovery()
        with self.assertRaises(ContractError):
            AccountLinkResponse(uuid4(), identity, AccountLinkStatus.PENDING).validate_for_recovery()

    def test_phone_e164(self):
        now = datetime.now(timezone.utc)
        VerifiedPhoneResponse(uuid4(), "+4915112345678", now).validate()
        with self.assertRaises(ContractError):
            VerifiedPhoneResponse(uuid4(), "+0123456789", now).validate()


class CoreTests(unittest.TestCase):
    def test_grant_consumption_and_expiry(self):
        now = datetime.now(timezone.utc)
        grant = RecoveryGrant("01ARZ3NDEKTSV4RRFFQ69G5FAV", "moysrv", "@u:moysrv.ru",
                              b"x" * 32, None, None, None, now, now + timedelta(minutes=5))
        self.assertTrue(grant.is_valid_at(now))
        grant.consumed_at = now
        self.assertFalse(grant.is_valid_at(now))
        self.assertTrue(grant.is_consumed_valid_at(now))

    def test_operation_fencing_and_retry(self):
        now = datetime.now(timezone.utc)
        op = RecoveryOperation.new("01ARZ3NDEKTSV4RRFFQ69G5FAV", now, now + timedelta(minutes=5))
        first = op.begin_provisioning(now, timedelta(seconds=30))
        op.mark_retryable(now, first, "temporary")
        second = op.begin_provisioning(now, timedelta(seconds=30))
        self.assertEqual((first, second), (1, 2))
        with self.assertRaises(OperationTransitionError) as err:
            op.mark_completed(now, first)
        self.assertEqual(err.exception.code, OperationTransitionError.STALE_ATTEMPT)
        op.mark_completed(now, second)
        self.assertEqual(op.status, RecoveryOperationStatus.COMPLETED)

    def test_expired_lease_cannot_commit(self):
        now = datetime.now(timezone.utc)
        op = RecoveryOperation.new("01ARZ3NDEKTSV4RRFFQ69G5FAV", now, now + timedelta(minutes=5))
        attempt = op.begin_provisioning(now, timedelta(seconds=5))
        with self.assertRaises(OperationTransitionError) as err:
            op.mark_completed(now + timedelta(seconds=5), attempt)
        self.assertEqual(err.exception.code, OperationTransitionError.LEASE_EXPIRED)

    def test_abuse_lock_lifecycle(self):
        now = datetime.now(timezone.utc)
        subject = AbuseSubject(AbuseSubjectKind.PHONE, SubjectFingerprint(1, b"z" * 32))
        lock = AbuseLock("01ARZ3NDEKTSV4RRFFQ69G5FAV", subject, "manual_lock", now)
        self.assertTrue(lock.is_active_at(now + timedelta(days=1)))
        lock.release(now + timedelta(seconds=1))
        self.assertFalse(lock.is_active_at(now + timedelta(seconds=1)))

    def test_fingerprint_rejects_zero_key_version(self):
        with self.assertRaises(AbuseModelError):
            SubjectFingerprint(0, b"x" * 32)


if __name__ == "__main__":
    unittest.main()
