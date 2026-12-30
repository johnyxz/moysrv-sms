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
    RecoveryCoordinator, PersistentRecoveryCoordinator, RecoveryRequester, RecoveryError, new_ulid,
    AccountLinkLookupRequest, VerifiedPhoneRequest,
)

from moysrv_recovery import JoomlaHmacConfig, JoomlaHmacError, SignedHeaders, AbuseFingerprintError, AbuseFingerprintKeyring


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

    def test_protocol_v1_golden_fixture(self):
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
        self.assertTrue(wire["verified_at"].endswith("Z"))
        self.assertEqual(VerifiedPhoneResponse.from_dict(wire), phone)


class CoreTests(unittest.TestCase):
    def test_grant_expired_and_invalid_lifetime_boundaries(self):
        now = datetime.now(timezone.utc)
        expired = RecoveryGrant("01ARZ3NDEKTSV4RRFFQ69G5FAV", "moysrv", "sub",
                                b"x" * 32, None, None, None,
                                now - timedelta(minutes=10), now - timedelta(minutes=1))
        self.assertFalse(expired.is_valid_at(now))
        self.assertFalse(expired.is_consumed_valid_at(now))
        inverted = RecoveryGrant("01ARZ3NDEKTSV4RRFFQ69G5FAV", "moysrv", "sub",
                                 b"x" * 32, None, None, None, now,
                                 now - timedelta(seconds=1))
        self.assertFalse(inverted.is_valid_at(now))

    def test_grant_consumption_and_expiry(self):
        now = datetime.now(timezone.utc)
        grant = RecoveryGrant("01ARZ3NDEKTSV4RRFFQ69G5FAV", "moysrv", "@u:moysrv.ru",
                              b"x" * 32, None, None, None, now, now + timedelta(minutes=5))
        self.assertTrue(grant.is_valid_at(now))
        grant.consumed_at = now
        self.assertFalse(grant.is_valid_at(now))
        self.assertTrue(grant.is_consumed_valid_at(now))

    def test_operation_new_state_and_successful_completion(self):
        now = datetime.now(timezone.utc)
        op = RecoveryOperation.new("01ARZ3NDEKTSV4RRFFQ69G5FAV",
                                   now, now + timedelta(minutes=5))
        self.assertEqual(op.status, RecoveryOperationStatus.CLAIMED)
        self.assertEqual(op.attempt_count, 0)
        self.assertIsNone(op.lease_until)
        self.assertFalse(op.is_terminal())
        attempt = op.begin_provisioning(now, timedelta(seconds=30))
        self.assertEqual(attempt, 1)
        op.mark_completed(now, attempt)
        self.assertEqual(op.status, RecoveryOperationStatus.COMPLETED)
        self.assertIsNone(op.lease_until)
        self.assertTrue(op.is_terminal())

    def test_completed_operation_cannot_be_replayed(self):
        now = datetime.now(timezone.utc)
        op = RecoveryOperation.new("01ARZ3NDEKTSV4RRFFQ69G5FAV",
                                   now, now + timedelta(minutes=5))
        attempt = op.begin_provisioning(now, timedelta(seconds=30))
        op.mark_completed(now, attempt)
        with self.assertRaises(OperationTransitionError) as err:
            op.begin_provisioning(now, timedelta(seconds=30))
        self.assertEqual(err.exception.code, OperationTransitionError.INVALID_TRANSITION)

    def test_expired_operation_cannot_start_provisioning(self):
        now = datetime.now(timezone.utc)
        expiry = now + timedelta(minutes=1)
        op = RecoveryOperation.new("01ARZ3NDEKTSV4RRFFQ69G5FAV", now, expiry)
        with self.assertRaises(OperationTransitionError) as err:
            op.begin_provisioning(expiry, timedelta(seconds=30))
        self.assertEqual(err.exception.code, OperationTransitionError.EXPIRED)
        self.assertEqual(op.status, RecoveryOperationStatus.EXPIRED)
        self.assertTrue(op.is_terminal())
        self.assertIsNone(op.lease_until)

    def test_operation_rejects_invalid_expiry_and_lease_beyond_expiry(self):
        now = datetime.now(timezone.utc)
        with self.assertRaises(OperationTransitionError) as err:
            RecoveryOperation.new("01ARZ3NDEKTSV4RRFFQ69G5FAV", now, now)
        self.assertEqual(err.exception.code, OperationTransitionError.INVALID_EXPIRY)
        op = RecoveryOperation.new("01ARZ3NDEKTSV4RRFFQ69G5FAV",
                                   now, now + timedelta(seconds=10))
        with self.assertRaises(OperationTransitionError) as err:
            op.begin_provisioning(now, timedelta(seconds=11))
        self.assertEqual(err.exception.code, OperationTransitionError.INVALID_LEASE_DURATION)
        self.assertEqual(op.status, RecoveryOperationStatus.CLAIMED)
        self.assertEqual(op.attempt_count, 0)

    def test_operation_id_is_stable_across_retry(self):
        now = datetime.now(timezone.utc)
        op = RecoveryOperation.new("01ARZ3NDEKTSV4RRFFQ69G5FAV",
                                   now, now + timedelta(minutes=5))
        original_id = op.id
        first = op.begin_provisioning(now, timedelta(seconds=30))
        op.mark_retryable(now, first, "temporary_error")
        op.begin_provisioning(now, timedelta(seconds=30))
        self.assertEqual(op.id, original_id)

    def test_stale_worker_cannot_commit_after_lease_takeover(self):
        now = datetime.now(timezone.utc)
        op = RecoveryOperation.new("01ARZ3NDEKTSV4RRFFQ69G5FAV",
                                   now, now + timedelta(minutes=5))
        first = op.begin_provisioning(now, timedelta(seconds=30))
        takeover = now + timedelta(seconds=31)
        second = op.begin_provisioning(takeover, timedelta(seconds=30))
        with self.assertRaises(OperationTransitionError) as err:
            op.mark_completed(takeover, first)
        self.assertEqual(err.exception.code, OperationTransitionError.STALE_ATTEMPT)
        self.assertEqual(op.status, RecoveryOperationStatus.PROVISIONING)
        self.assertEqual(op.attempt_count, second)
        op.mark_completed(takeover, second)
        self.assertEqual(op.status, RecoveryOperationStatus.COMPLETED)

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

    def test_abuse_permanent_lock_and_lifetime_boundaries(self):
        now = datetime.now(timezone.utc)
        subject = AbuseSubject(AbuseSubjectKind.IP, SubjectFingerprint(1, b"a" * 32))
        lock = AbuseLock(new_ulid(now), subject, "manual_lock", now)
        self.assertTrue(lock.is_active_at(now + timedelta(days=365)))
        timed = AbuseLock(new_ulid(now), subject, "temporary", now,
                          now + timedelta(hours=1))
        self.assertFalse(timed.is_active_at(now - timedelta(seconds=1)))
        self.assertTrue(timed.is_active_at(now))
        self.assertTrue(timed.is_active_at(now + timedelta(minutes=30)))
        self.assertFalse(timed.is_active_at(now + timedelta(hours=1)))

    def test_abuse_lock_rejects_invalid_reason_and_expiry(self):
        now = datetime.now(timezone.utc)
        subject = AbuseSubject(AbuseSubjectKind.PHONE, SubjectFingerprint(1, b"b" * 32))
        with self.assertRaises(AbuseModelError) as err:
            AbuseLock(new_ulid(now), subject, " ", now)
        self.assertEqual(err.exception.code, AbuseModelError.INVALID_REASON_CODE)
        with self.assertRaises(AbuseModelError) as err:
            AbuseLock(new_ulid(now), subject, "x" * 129, now)
        self.assertEqual(err.exception.code, AbuseModelError.INVALID_REASON_CODE)
        with self.assertRaises(AbuseModelError) as err:
            AbuseLock(new_ulid(now), subject, "valid", now, now)
        self.assertEqual(err.exception.code, AbuseModelError.INVALID_LOCK_EXPIRY)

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


    async def test_policy_rejection_stops_before_provisioning(self):
        now = datetime.now(timezone.utc)
        grant = RecoveryGrant("01ARZ3NDEKTSV4RRFFQ69G5FAV", "moysrv", "@u:moysrv.ru",
                              b"x" * 32, None, None, None, now,
                              now + timedelta(minutes=5), now)
        class Store:
            async def consume(self, token_hash):
                return grant
        class Policy:
            async def check(self, *args):
                raise RecoveryError("policy_denied", "Recovery is not allowed")
        class Provisioner:
            called = False
            async def provision(self, *args):
                self.called = True
        provisioner = Provisioner()
        with self.assertRaises(RecoveryError) as err:
            await RecoveryCoordinator(Store(), Policy(), provisioner).execute(
                "one-time-secret", RecoveryRequester())
        self.assertEqual(err.exception.code, "policy_denied")
        self.assertFalse(provisioner.called)

    async def test_provisioning_failure_is_propagated(self):
        now = datetime.now(timezone.utc)
        grant = RecoveryGrant("01ARZ3NDEKTSV4RRFFQ69G5FAV", "moysrv", "@u:moysrv.ru",
                              b"x" * 32, None, None, None, now,
                              now + timedelta(minutes=5), now)
        class Store:
            async def consume(self, token_hash):
                return grant
        class Policy:
            async def check(self, *args):
                pass
        class Provisioner:
            async def provision(self, *args):
                raise RecoveryError("mas_unavailable", "MAS is unavailable")
        with self.assertRaises(RecoveryError) as err:
            await RecoveryCoordinator(Store(), Policy(), Provisioner()).execute(
                "one-time-secret", RecoveryRequester())
        self.assertEqual(err.exception.code, "mas_unavailable")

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



class PersistentCoordinatorTests(unittest.IsolatedAsyncioTestCase):
    def _fixtures(self):
        now = datetime.now(timezone.utc)
        grant = RecoveryGrant(
            "01ARZ3NDEKTSV4RRFFQ69G5FAV", "moysrv", "@u:moysrv.ru",
            b"x" * 32, None, None, None, now,
            now + timedelta(minutes=5), now,
        )
        operation = RecoveryOperation.new(grant.id, now, grant.expires_at)
        subject = AbuseSubject(
            AbuseSubjectKind.IP, SubjectFingerprint(1, b"p" * 32)
        )
        requester = RecoveryRequester("192.0.2.10", "test-agent", (subject,))
        return grant, operation, requester

    async def test_persistent_coordinator_runs_full_fenced_lifecycle(self):
        grant, operation, requester = self._fixtures()

        class Store:
            calls = []
            async def claim(self, token_hash):
                self.calls.append(("claim", token_hash))
                return grant, operation
            async def begin_provisioning(self, operation_id, lease_duration):
                self.calls.append(("begin", operation_id, lease_duration))
                return 1
            async def mark_completed(self, operation_id, attempt):
                self.calls.append(("completed", operation_id, attempt))
            async def mark_failed(self, *args):
                self.calls.append(("failed", *args))
            async def mark_retryable(self, *args):
                self.calls.append(("retryable", *args))

        class Abuse:
            actions = []
            async def evaluate(self, observation):
                self.actions.append(observation.action)
                return AbuseEvaluation.allow()

        class Policy:
            async def check(self, *args):
                self.called = True

        class Provisioner:
            async def provision(self, *args):
                self.called = True

        store, abuse, policy, provisioner = Store(), Abuse(), Policy(), Provisioner()
        receipt = await PersistentRecoveryCoordinator(
            store, abuse, policy, provisioner
        ).execute("one-time-secret", requester)

        self.assertEqual(receipt.grant_id, grant.id)
        self.assertEqual(abuse.actions, [
            AbuseAction.RECOVERY_REQUEST, AbuseAction.GRANT_CLAIM
        ])
        self.assertEqual([call[0] for call in store.calls],
                         ["claim", "begin", "completed"])
        self.assertTrue(policy.called)
        self.assertTrue(provisioner.called)

    async def test_abuse_denial_happens_before_grant_is_consumed(self):
        grant, operation, requester = self._fixtures()

        class Store:
            called = False
            async def claim(self, token_hash):
                self.called = True
                return grant, operation

        class Abuse:
            async def evaluate(self, observation):
                return AbuseEvaluation.deny("active_abuse_lock")

        class Noop:
            async def check(self, *args): pass
            async def provision(self, *args): pass

        store = Store()
        with self.assertRaises(RecoveryError) as err:
            await PersistentRecoveryCoordinator(
                store, Abuse(), Noop(), Noop()
            ).execute("one-time-secret", requester)
        self.assertEqual(err.exception.code, "abuse_denied")
        self.assertFalse(store.called)

    async def test_provisioning_failure_marks_operation_retryable(self):
        grant, operation, requester = self._fixtures()

        class Store:
            transition = None
            async def claim(self, token_hash): return grant, operation
            async def begin_provisioning(self, *args): return 1
            async def mark_retryable(self, *args): self.transition = ("retryable", args)
            async def mark_failed(self, *args): self.transition = ("failed", args)
            async def mark_completed(self, *args): self.transition = ("completed", args)

        class Abuse:
            async def evaluate(self, observation): return AbuseEvaluation.allow()
        class Policy:
            async def check(self, *args): pass
        class Provisioner:
            async def provision(self, *args):
                raise RecoveryError("mas_unavailable", "MAS unavailable")

        store = Store()
        with self.assertRaises(RecoveryError):
            await PersistentRecoveryCoordinator(
                store, Abuse(), Policy(), Provisioner()
            ).execute("one-time-secret", requester)
        self.assertEqual(store.transition[0], "retryable")
        self.assertEqual(store.transition[1][2], "mas_unavailable")

    async def test_missing_keyed_fingerprints_rejected(self):
        grant, operation, requester = self._fixtures()
        requester = RecoveryRequester(requester.ip, requester.user_agent)
        class Never:
            async def claim(self, *args): self.fail("must not claim")
            async def evaluate(self, *args): self.fail("must not evaluate")
            async def check(self, *args): pass
            async def provision(self, *args): pass
        with self.assertRaises(RecoveryError) as err:
            await PersistentRecoveryCoordinator(
                Never(), Never(), Never(), Never()
            ).execute("one-time-secret", requester)
        self.assertEqual(err.exception.code, "abuse_fingerprints_required")


    async def test_resume_retries_without_original_bearer_token(self):
        grant, operation, requester = self._fixtures()

        class Store:
            calls = []
            async def get_grant_for_operation(self, operation_id):
                self.calls.append(("load_grant", operation_id))
                return grant
            async def begin_provisioning(self, operation_id, lease_duration):
                self.calls.append(("begin", operation_id))
                return 2
            async def mark_completed(self, operation_id, attempt):
                self.calls.append(("completed", operation_id, attempt))
            async def mark_retryable(self, *args):
                self.calls.append(("retryable", *args))
            async def mark_failed(self, *args):
                self.calls.append(("failed", *args))

        class Abuse:
            async def evaluate(self, observation):
                return AbuseEvaluation.allow()
        class Policy:
            async def check(self, *args): pass
        class Provisioner:
            async def provision(self, *args):
                self.called = True

        store, provisioner = Store(), Provisioner()
        receipt = await PersistentRecoveryCoordinator(
            store, Abuse(), Policy(), provisioner
        ).resume(operation.id, requester)
        self.assertEqual(receipt.grant_id, grant.id)
        self.assertEqual(
            [call[0] for call in store.calls],
            ["load_grant", "begin", "completed"],
        )
        self.assertTrue(provisioner.called)

    async def test_resume_rejects_missing_or_expired_grant_before_lease(self):
        grant, operation, requester = self._fixtures()
        class Store:
            begin_called = False
            async def get_grant_for_operation(self, operation_id): return None
            async def begin_provisioning(self, *args):
                self.begin_called = True
                return 1
        class Noop:
            async def check(self, *args): pass
            async def provision(self, *args): pass
        store = Store()
        with self.assertRaises(RecoveryError) as err:
            await PersistentRecoveryCoordinator(
                store, Noop(), Noop(), Noop()
            ).resume(operation.id, requester)
        self.assertEqual(err.exception.code, "invalid_operation")
        self.assertFalse(store.begin_called)


class AbuseFingerprintTests(unittest.TestCase):
    def test_ip_canonicalization_and_deterministic_hmac(self):
        keyring = AbuseFingerprintKeyring({1: b"k" * 32}, 1)
        first = keyring.ip("2001:0db8:0:0::1")
        second = keyring.ip("2001:db8::1")
        self.assertEqual(first, second)
        self.assertEqual(first.kind, AbuseSubjectKind.IP)
        self.assertEqual(first.fingerprint.key_version, 1)
        self.assertEqual(len(first.fingerprint.digest), 32)

    def test_phone_requires_canonical_e164(self):
        keyring = AbuseFingerprintKeyring({1: b"k" * 32}, 1)
        self.assertEqual(
            keyring.phone("+4915112345678").kind, AbuseSubjectKind.PHONE
        )
        for value in ("4915112345678", "+012345", "+49 151 12345678"):
            with self.subTest(value=value), self.assertRaises(AbuseFingerprintError):
                keyring.phone(value)

    def test_account_pair_is_unambiguous_and_case_sensitive(self):
        keyring = AbuseFingerprintKeyring({1: b"k" * 32}, 1)
        a = keyring.account("ab", "c")
        b = keyring.account("a", "bc")
        self.assertNotEqual(a.fingerprint.digest, b.fingerprint.digest)
        self.assertNotEqual(
            a.fingerprint.digest,
            keyring.account("ab", "C").fingerprint.digest,
        )

    def test_key_rotation_changes_versioned_fingerprint(self):
        old = AbuseFingerprintKeyring({1: b"a" * 32}, 1)
        rotated = AbuseFingerprintKeyring(
            {1: b"a" * 32, 2: b"b" * 32}, 2
        )
        first = old.phone("+4915112345678")
        second = rotated.phone("+4915112345678")
        self.assertEqual(first.fingerprint.key_version, 1)
        self.assertEqual(second.fingerprint.key_version, 2)
        self.assertNotEqual(first.fingerprint.digest, second.fingerprint.digest)
        retained = rotated.phone_subjects("+4915112345678")
        self.assertEqual(
            [item.fingerprint.key_version for item in retained], [1, 2]
        )

    def test_keyring_rejects_weak_or_missing_active_key(self):
        with self.assertRaises(AbuseFingerprintError):
            AbuseFingerprintKeyring({1: b"short"}, 1)
        with self.assertRaises(AbuseFingerprintError):
            AbuseFingerprintKeyring({1: b"k" * 32}, 2)


class SharedCoreScenarioTests(unittest.TestCase):
    def test_shared_operation_scenarios(self):
        fixture_path = Path(__file__).parents[1] / "fixtures" / "core-scenarios-v1.json"
        fixture = json.loads(fixture_path.read_text(encoding="utf-8"))
        base = datetime.fromisoformat(fixture["base_time"].replace("Z", "+00:00"))
        fixed_id = "01ARZ3NDEKTSV4RRFFQ69G5FAV"
        for scenario in fixture["operation_scenarios"]:
            with self.subTest(scenario=scenario["name"]):
                op = RecoveryOperation(
                    fixed_id, fixed_id, RecoveryOperationStatus.CLAIMED, 0,
                    base, base, base + timedelta(seconds=scenario["expires_after_seconds"])
                )
                for event in scenario["events"]:
                    now = base + timedelta(seconds=event["at_seconds"])
                    attempt = event.get("attempt", 0)
                    action = event["action"]
                    try:
                        if action == "begin":
                            result = op.begin_provisioning(now, timedelta(seconds=event["lease_seconds"]))
                        elif action == "retryable":
                            op.mark_retryable(now, attempt, event["error_code"])
                            result = None
                        elif action == "complete":
                            op.mark_completed(now, attempt)
                            result = None
                        else:
                            self.fail(f"unknown fixture action: {action}")
                    except OperationTransitionError as exc:
                        self.assertEqual(exc.code, event.get("expected_error"))
                    else:
                        self.assertNotIn("expected_error", event)
                        if "expected_attempt" in event:
                            self.assertEqual(result, event["expected_attempt"])
                    self.assertEqual(op.status.value, event["expected_status"])

    def test_shared_abuse_lock_lifetime(self):
        fixture_path = Path(__file__).parents[1] / "fixtures" / "core-scenarios-v1.json"
        fixture = json.loads(fixture_path.read_text(encoding="utf-8"))
        base = datetime.fromisoformat(fixture["base_time"].replace("Z", "+00:00"))
        subject = AbuseSubject(AbuseSubjectKind.PHONE, SubjectFingerprint(1, bytes([0x5a]) * 32))
        for scenario in fixture["abuse_scenarios"]:
            created = base + timedelta(seconds=scenario["created_after_seconds"])
            expires = base + timedelta(seconds=scenario["expires_after_seconds"])
            lock = AbuseLock(new_ulid(base), subject, "sms_abuse", created, expires)
            for probe in scenario["probes"]:
                now = base + timedelta(seconds=probe["at_seconds"])
                with self.subTest(scenario=scenario["name"], at=probe["at_seconds"]):
                    self.assertEqual(lock.is_active_at(now), probe["expected_active"])



class JoomlaHmacTests(unittest.TestCase):
    def setUp(self):
        self.config = JoomlaHmacConfig("v1", bytes([7]) * 32)

    def test_signature_matches_canonical_hmac_sha256(self):
        import hashlib, hmac
        nonce = "ab" * 32
        body = b'{"link_id":"test"}'
        signed = self.config.sign_at("post", "/api/index.php/v1/moysrvrecovery/verified-phone",
                                     1_800_000_000, nonce, body)
        canonical = ("POST\n/api/index.php/v1/moysrvrecovery/verified-phone\n1800000000\n"
                     + nonce + "\n" + hashlib.sha256(body).hexdigest())
        expected = hmac.new(bytes([7]) * 32, canonical.encode(), hashlib.sha256).hexdigest()
        self.assertEqual((signed.key_id, signed.timestamp, signed.signature),
                         ("v1", "1800000000", expected))
        self.assertEqual(
            signed.signature,
            "92d1043074b9f1af9a57ecaa9a458bd07841cfc113939e49a51368085d8d3580",
        )
        self.assertEqual(signed.as_http_headers(), {
            "X-MOYSRV-Key-Id": "v1",
            "X-MOYSRV-Timestamp": "1800000000",
            "X-MOYSRV-Nonce": nonce,
            "X-MOYSRV-Signature": signed.signature,
        })

        upper_nonce = nonce.upper()
        normalized = self.config.sign_at("POST", "/api/test", 1_800_000_000,
                                         upper_nonce, b"body")
        lower = self.config.sign_at("POST", "/api/test", 1_800_000_000,
                                    nonce, b"body")
        self.assertEqual(normalized.nonce, nonce)
        self.assertEqual(normalized.signature, lower.signature)

    def test_method_normalization_and_body_binding(self):
        nonce = "cd" * 32
        a = self.config.sign_at("post", "/api/test", 1_800_000_000, nonce, b"first")
        b = self.config.sign_at("POST", "/api/test", 1_800_000_000, nonce, b"first")
        c = self.config.sign_at("POST", "/api/test", 1_800_000_000, nonce, b"second")
        self.assertEqual(a.signature, b.signature)
        self.assertNotEqual(a.signature, c.signature)

    def test_rejects_invalid_request_fields(self):
        cases = [
            lambda: self.config.sign_at("POST 1", "/api", 1, "aa" * 32, b""),
            lambda: self.config.sign_at("ß", "/api", 1, "aa" * 32, b""),
            lambda: self.config.sign_at("POST", "https://example.test", 1, "aa" * 32, b""),
            lambda: self.config.sign_at("POST", "/api#frag", 1, "aa" * 32, b""),
            lambda: self.config.sign_at("POST", "/api\nX", 1, "aa" * 32, b""),
            lambda: self.config.sign_at("POST", "/api", 1, "short", b""),
            lambda: self.config.sign_at("POST", "/api", -1, "aa" * 32, b""),
            lambda: self.config.sign_at("POST", "/api", True, "aa" * 32, b""),
            lambda: self.config.sign_at("POST", "/api", 1, "aa" * 32, "text"),
        ]
        for action in cases:
            with self.subTest(action=action), self.assertRaises(JoomlaHmacError):
                action()

    def test_config_parser_strictness_and_valid_secret(self):
        import tempfile
        from pathlib import Path
        invalid = [
            "key_id=v1\nkey_id=v2\nsecret_hex=" + "00" * 32,
            "key_id=v1\nsecret_hex=" + "00" * 32 + "\nother=x",
            "key_id=v1\nsecret_hex=xyz",
            "key_id=v1",
        ]
        for contents in invalid:
            with tempfile.TemporaryDirectory() as directory:
                path = Path(directory) / "hmac.conf"
                path.write_text(contents, encoding="utf-8")
                with self.subTest(contents=contents), self.assertRaises(JoomlaHmacError):
                    JoomlaHmacConfig.from_file(path)
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / "hmac.conf"
            path.write_text("# protected config\nkey_id=v1\nsecret_hex=" + "07" * 32,
                            encoding="utf-8")
            self.assertEqual(JoomlaHmacConfig.from_file(path), self.config)
            path.write_text("key_id=key_2-prod\nsecret_hex=" + "08" * 48, encoding="utf-8")
            loaded = JoomlaHmacConfig.from_file(path)
            self.assertEqual(loaded.key_id, "key_2-prod")
            self.assertEqual(loaded.secret, bytes([8]) * 48)


if __name__ == "__main__":
    unittest.main()
