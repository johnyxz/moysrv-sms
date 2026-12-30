from datetime import datetime, timedelta, timezone
import unittest
from uuid import uuid4, UUID
from pathlib import Path
import json

from moysrv_recovery import (
    AccountLinkStatus, AccountLinkResponse, ContractError, MatrixIdentity,
    VerifiedPhoneResponse, RecoveryOperation, RecoveryOperationStatus,
    OperationTransitionError, AbuseLock, AbuseSubject, AbuseSubjectKind,
    SubjectFingerprint, AbuseModelError, RecoveryGrant, AbuseAction, AbuseLimit,
    AbuseObservation, AbuseDecision, AbuseEvaluation, ExceededAbuseLimit,
    RecoveryCoordinator, RecoveryRequester, RecoveryError, new_ulid,
    AccountLinkLookupRequest, VerifiedPhoneRequest,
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

    def test_shared_rust_python_protocol_golden_fixture(self):
        fixture_path = Path(__file__).parents[1] / "fixtures" / "protocol-v1.json"
        fixture = json.loads(fixture_path.read_text(encoding="utf-8"))
        identity = MatrixIdentity("https://auth.moysrv.ru/", "matrix-user-subject")
        link_id = UUID("018f47a2-7b3c-7def-8abc-1234567890ab")
        lookup = AccountLinkLookupRequest(identity)
        link = AccountLinkResponse(link_id, identity, AccountLinkStatus.ACTIVE)
        request = VerifiedPhoneRequest(link_id)
        phone = VerifiedPhoneResponse(
            link_id, "+4915112345678",
            datetime(2026, 12, 30, 9, 10, 11, 123000, tzinfo=timezone.utc),
        )
        self.assertEqual(lookup.to_dict(), fixture["account_link_lookup_request"])
        self.assertEqual(link.to_dict(), fixture["account_link_response"])
        self.assertEqual(request.to_dict(), fixture["verified_phone_request"])
        self.assertEqual(phone.to_dict(), fixture["verified_phone_response"])

    def test_protocol_json_round_trip_and_chrono_timestamp_format(self):
        link_id = uuid4()
        lookup = AccountLinkLookupRequest(MatrixIdentity("https://auth.moysrv.ru/", "sub"))
        self.assertEqual(AccountLinkLookupRequest.from_dict(lookup.to_dict()), lookup)
        request = VerifiedPhoneRequest(link_id)
        self.assertEqual(VerifiedPhoneRequest.from_dict(request.to_dict()), request)
        phone = VerifiedPhoneResponse(link_id, "+4915112345678",
                                      datetime(2026, 12, 30, 9, 10, 11, tzinfo=timezone.utc))
        wire = phone.to_dict()
        self.assertTrue(wire["verified_at"].endswith("+00:00"))
        self.assertEqual(VerifiedPhoneResponse.from_dict(wire), phone)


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

    def test_ulid_fields_reject_values_rust_ulid_would_reject(self):
        now = datetime.now(timezone.utc)
        with self.assertRaises(ValueError):
            RecoveryGrant("not-a-ulid", "moysrv", "sub", b"x" * 32,
                          None, None, None, now, now + timedelta(minutes=1))
        with self.assertRaises(ValueError):
            RecoveryOperation.new("not-a-ulid", now, now + timedelta(minutes=1))
        with self.assertRaises(ValueError):
            AbuseLock("not-a-ulid",
                      AbuseSubject(AbuseSubjectKind.PHONE, SubjectFingerprint(1, b"x" * 32)),
                      "manual", now)

    def test_operation_permanent_failure_is_terminal(self):
        now = datetime.now(timezone.utc)
        op = RecoveryOperation.new("01ARZ3NDEKTSV4RRFFQ69G5FAV",
                                   now, now + timedelta(minutes=5))
        attempt = op.begin_provisioning(now, timedelta(seconds=30))
        op.mark_failed(now, attempt, "identity_rejected")
        self.assertTrue(op.is_terminal())
        with self.assertRaises(OperationTransitionError) as err:
            op.begin_provisioning(now, timedelta(seconds=30))
        self.assertEqual(err.exception.code, OperationTransitionError.INVALID_TRANSITION)

    def test_operation_active_lease_and_takeover(self):
        now = datetime.now(timezone.utc)
        op = RecoveryOperation.new("01ARZ3NDEKTSV4RRFFQ69G5FAV",
                                   now, now + timedelta(minutes=5))
        first = op.begin_provisioning(now, timedelta(seconds=30))
        with self.assertRaises(OperationTransitionError) as err:
            op.begin_provisioning(now + timedelta(seconds=10), timedelta(seconds=30))
        self.assertEqual(err.exception.code, OperationTransitionError.LEASE_ACTIVE)
        second = op.begin_provisioning(now + timedelta(seconds=30), timedelta(seconds=30))
        self.assertEqual((first, second), (1, 2))

    def test_operation_expiry_and_invalid_lease(self):
        now = datetime.now(timezone.utc)
        op = RecoveryOperation.new("01ARZ3NDEKTSV4RRFFQ69G5FAV",
                                   now, now + timedelta(minutes=1))
        with self.assertRaises(OperationTransitionError) as err:
            op.begin_provisioning(now, timedelta(0))
        self.assertEqual(err.exception.code, OperationTransitionError.INVALID_LEASE_DURATION)
        with self.assertRaises(OperationTransitionError) as err:
            op.expire(now)
        self.assertEqual(err.exception.code, OperationTransitionError.NOT_EXPIRED)
        op.expire(now + timedelta(minutes=1))
        self.assertEqual(op.status, RecoveryOperationStatus.EXPIRED)

    def test_abuse_limit_and_observation_validation(self):
        with self.assertRaises(AbuseModelError):
            AbuseLimit(AbuseAction.SMS_DISPATCH, AbuseSubjectKind.PHONE, 0,
                       timedelta(minutes=1))
        with self.assertRaises(AbuseModelError):
            AbuseLimit(AbuseAction.SMS_DISPATCH, AbuseSubjectKind.PHONE, 2,
                       timedelta(0))
        subject = AbuseSubject(AbuseSubjectKind.IP, SubjectFingerprint(1, b"i" * 32))
        with self.assertRaises(AbuseModelError):
            AbuseObservation(AbuseAction.RECOVERY_REQUEST, (), datetime.now(timezone.utc))
        with self.assertRaises(AbuseModelError):
            AbuseObservation(AbuseAction.RECOVERY_REQUEST, (subject, subject),
                             datetime.now(timezone.utc))

    def test_abuse_lock_expiry_and_release_errors(self):
        now = datetime.now(timezone.utc)
        subject = AbuseSubject(AbuseSubjectKind.PHONE, SubjectFingerprint(1, b"p" * 32))
        lock = AbuseLock(new_ulid(now), subject, "sms_abuse", now,
                         now + timedelta(seconds=5))
        with self.assertRaises(AbuseModelError) as err:
            lock.release(now + timedelta(seconds=5))
        self.assertEqual(err.exception.code, AbuseModelError.LOCK_NOT_ACTIVE)
        permanent = AbuseLock(new_ulid(now), subject, "manual_lock", now)
        permanent.release(now + timedelta(seconds=1))
        with self.assertRaises(AbuseModelError) as err:
            permanent.release(now + timedelta(seconds=2))
        self.assertEqual(err.exception.code, AbuseModelError.LOCK_ALREADY_RELEASED)

    def test_abuse_evaluation_constructors(self):
        self.assertEqual(AbuseEvaluation.allow().decision, AbuseDecision.ALLOW)
        self.assertEqual(AbuseEvaluation.deny("locked").decision, AbuseDecision.DENY)
        self.assertEqual(
            AbuseEvaluation.require_additional_verification("risk").decision,
            AbuseDecision.REQUIRE_ADDITIONAL_VERIFICATION,
        )
        self.assertEqual(
            ExceededAbuseLimit(AbuseAction.SMS_DISPATCH, AbuseSubjectKind.PHONE,
                               3, timedelta(minutes=1)).max_attempts,
            3,
        )


class CoordinatorTests(unittest.IsolatedAsyncioTestCase):
    async def test_coordinator_hashes_bearer_and_provisions_once(self):
        now = datetime.now(timezone.utc)
        grant = RecoveryGrant("01ARZ3NDEKTSV4RRFFQ69G5FAV", "moysrv", "@u:moysrv.ru",
                              b"x" * 32, None, None, None, now,
                              now + timedelta(minutes=5), now)
        class Store:
            async def consume(self, token_hash):
                self.token_hash = token_hash
                return grant
        class Policy:
            async def check(self, identity_provider, subject_id, requester):
                self.called = (identity_provider, subject_id, requester)
        class Provisioner:
            async def provision(self, identity_provider, subject_id, requester):
                self.called = (identity_provider, subject_id, requester)
        store, policy, provisioner = Store(), Policy(), Provisioner()
        receipt = await RecoveryCoordinator(store, policy, provisioner).execute(
            "one-time-secret", RecoveryRequester("192.0.2.10", "test-agent"))
        import hashlib
        self.assertEqual(store.token_hash, hashlib.sha256(b"one-time-secret").digest())
        self.assertEqual(receipt.grant_id, grant.id)
        self.assertEqual(policy.called[0:2], ("moysrv", "@u:moysrv.ru"))
        self.assertEqual(provisioner.called[0:2], ("moysrv", "@u:moysrv.ru"))

    async def test_coordinator_rejects_empty_token_before_store(self):
        class Store:
            called = False
            async def consume(self, token_hash):
                self.called = True
                return None
        class Noop:
            async def check(self, *args):
                pass
            async def provision(self, *args):
                pass
        store = Store()
        with self.assertRaises(RecoveryError) as err:
            await RecoveryCoordinator(store, Noop(), Noop()).execute(
                "", RecoveryRequester())
        self.assertEqual(err.exception.code, "invalid_token")
        self.assertFalse(store.called)


if __name__ == "__main__":
    unittest.main()
