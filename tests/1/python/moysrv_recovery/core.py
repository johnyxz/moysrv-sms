"""MOYSRV Recovery domain core. No database or external-system dependencies."""
from __future__ import annotations

from dataclasses import dataclass, field
from datetime import datetime, timedelta, timezone
from enum import Enum
from hashlib import sha256
import ipaddress
import secrets
import string
from typing import Optional, Protocol, Sequence


def _validate_ulid(value: str) -> None:
    """Match the value domain of Rust's typed ulid::Ulid fields."""
    if not isinstance(value, str) or len(value) != 26:
        raise ValueError("ULID must be a 26-character Crockford Base32 string")
    normalized = value.upper()
    if normalized[0] not in "01234567" or any(ch not in _CROCKFORD for ch in normalized):
        raise ValueError("invalid ULID")


def utc_now() -> datetime:
    return datetime.now(timezone.utc)


def _aware(value: datetime) -> datetime:
    if value.tzinfo is None or value.utcoffset() is None:
        raise ValueError("datetime must be timezone-aware")
    return value.astimezone(timezone.utc)


_CROCKFORD = "0123456789ABCDEFGHJKMNPQRSTVWXYZ"


def new_ulid(now: Optional[datetime] = None) -> str:
    """Generate a canonical 26-character ULID (48-bit ms timestamp + 80-bit randomness)."""
    stamp = int(_aware(now or utc_now()).timestamp() * 1000)
    if not 0 <= stamp < 2**48:
        raise ValueError("ULID timestamp out of range")
    value = (stamp << 80) | secrets.randbits(80)
    chars = []
    for _ in range(26):
        chars.append(_CROCKFORD[value & 31])
        value >>= 5
    return "".join(reversed(chars))


class RecoveryError(Exception):
    def __init__(self, code: str, message: str):
        super().__init__(message)
        self.code = code
        self.message = message


@dataclass(frozen=True)
class RecoveryRequester:
    ip: Optional[ipaddress.IPv4Address | ipaddress.IPv6Address] = None
    user_agent: Optional[str] = None
    abuse_subjects: tuple["AbuseSubject", ...] = ()

    def __post_init__(self):
        if self.ip is not None and not isinstance(
            self.ip, (ipaddress.IPv4Address, ipaddress.IPv6Address)
        ):
            object.__setattr__(self, "ip", ipaddress.ip_address(self.ip))


@dataclass(frozen=True)
class RecoveryReceipt:
    grant_id: str
    identity_provider: str
    subject_id: str

    def __post_init__(self):
        _validate_ulid(self.grant_id)


@dataclass
class RecoveryGrant:
    id: str
    identity_provider: str
    subject_id: str
    token_hash: bytes
    requester_ip: Optional[ipaddress.IPv4Address | ipaddress.IPv6Address]
    user_agent: Optional[str]
    human_name: Optional[str]
    created_at: datetime
    expires_at: datetime
    consumed_at: Optional[datetime] = None

    def __post_init__(self):
        _validate_ulid(self.id)
        self.created_at = _aware(self.created_at)
        self.expires_at = _aware(self.expires_at)
        if self.consumed_at is not None:
            self.consumed_at = _aware(self.consumed_at)
        if len(self.token_hash) != 32:
            raise ValueError("token_hash must contain exactly 32 bytes")
        if self.requester_ip is not None and not isinstance(
            self.requester_ip, (ipaddress.IPv4Address, ipaddress.IPv6Address)
        ):
            self.requester_ip = ipaddress.ip_address(self.requester_ip)

    def is_valid_at(self, now: datetime) -> bool:
        now = _aware(now)
        return self.consumed_at is None and self.expires_at > now and self.expires_at > self.created_at

    def is_consumed_valid_at(self, now: datetime) -> bool:
        now = _aware(now)
        return self.consumed_at is not None and self.expires_at > now and self.expires_at > self.created_at


class RecoveryOperationStatus(str, Enum):
    CLAIMED = "Claimed"
    PROVISIONING = "Provisioning"
    RETRYABLE = "Retryable"
    COMPLETED = "Completed"
    FAILED = "Failed"
    EXPIRED = "Expired"


class OperationTransitionError(ValueError):
    INVALID_TRANSITION = "InvalidTransition"
    EXPIRED = "Expired"
    NOT_EXPIRED = "NotExpired"
    INVALID_EXPIRY = "InvalidExpiry"
    INVALID_LEASE_DURATION = "InvalidLeaseDuration"
    LEASE_ACTIVE = "LeaseActive"
    LEASE_EXPIRED = "LeaseExpired"
    STALE_ATTEMPT = "StaleAttempt"
    ATTEMPT_LIMIT_REACHED = "AttemptLimitReached"

    def __init__(self, code: str):
        super().__init__(code)
        self.code = code


@dataclass
class RecoveryOperation:
    id: str
    grant_id: str
    status: RecoveryOperationStatus
    attempt_count: int
    created_at: datetime
    updated_at: datetime
    expires_at: datetime
    lease_until: Optional[datetime] = None
    last_error_code: Optional[str] = None

    def __post_init__(self):
        _validate_ulid(self.id)
        _validate_ulid(self.grant_id)
        if isinstance(self.attempt_count, bool) or not isinstance(self.attempt_count, int) or not 0 <= self.attempt_count <= 2**32 - 1:
            raise ValueError("attempt_count must fit Rust u32")
        self.created_at = _aware(self.created_at)
        self.updated_at = _aware(self.updated_at)
        self.expires_at = _aware(self.expires_at)
        if self.lease_until is not None:
            self.lease_until = _aware(self.lease_until)

    @classmethod
    def new(cls, grant_id: str, now: datetime, expires_at: datetime) -> "RecoveryOperation":
        now, expires_at = _aware(now), _aware(expires_at)
        if expires_at <= now:
            raise OperationTransitionError(OperationTransitionError.INVALID_EXPIRY)
        return cls(new_ulid(now), grant_id, RecoveryOperationStatus.CLAIMED, 0,
                   now, now, expires_at)

    def begin_provisioning(self, now: datetime, lease_duration: timedelta) -> int:
        now = _aware(now)
        self._expire_if_due(now)
        if lease_duration <= timedelta(0):
            raise OperationTransitionError(OperationTransitionError.INVALID_LEASE_DURATION)

        if self.status in (RecoveryOperationStatus.CLAIMED, RecoveryOperationStatus.RETRYABLE):
            pass
        elif self.status is RecoveryOperationStatus.PROVISIONING:
            if self.lease_until is None:
                raise OperationTransitionError(OperationTransitionError.INVALID_TRANSITION)
            if now < self.lease_until:
                raise OperationTransitionError(OperationTransitionError.LEASE_ACTIVE)
        else:
            raise OperationTransitionError(OperationTransitionError.INVALID_TRANSITION)

        if self.attempt_count >= 2**32 - 1:
            raise OperationTransitionError(OperationTransitionError.ATTEMPT_LIMIT_REACHED)
        next_attempt = self.attempt_count + 1
        lease_until = now + lease_duration
        if lease_until > self.expires_at:
            raise OperationTransitionError(OperationTransitionError.INVALID_LEASE_DURATION)

        self.attempt_count = next_attempt
        self.status = RecoveryOperationStatus.PROVISIONING
        self.updated_at = now
        self.lease_until = lease_until
        self.last_error_code = None
        return next_attempt

    def mark_retryable(self, now: datetime, attempt: int, error_code: str) -> None:
        self._validate_active_attempt(now, attempt)
        self.status = RecoveryOperationStatus.RETRYABLE
        self.updated_at = _aware(now)
        self.lease_until = None
        self.last_error_code = error_code

    def mark_failed(self, now: datetime, attempt: int, error_code: str) -> None:
        self._validate_active_attempt(now, attempt)
        self.status = RecoveryOperationStatus.FAILED
        self.updated_at = _aware(now)
        self.lease_until = None
        self.last_error_code = error_code

    def mark_completed(self, now: datetime, attempt: int) -> None:
        self._validate_active_attempt(now, attempt)
        self.status = RecoveryOperationStatus.COMPLETED
        self.updated_at = _aware(now)
        self.lease_until = None
        self.last_error_code = None

    def expire(self, now: datetime) -> None:
        now = _aware(now)
        if self.is_terminal():
            raise OperationTransitionError(OperationTransitionError.INVALID_TRANSITION)
        if now < self.expires_at:
            raise OperationTransitionError(OperationTransitionError.NOT_EXPIRED)
        self.status = RecoveryOperationStatus.EXPIRED
        self.updated_at = now
        self.lease_until = None

    def is_terminal(self) -> bool:
        return self.status in (RecoveryOperationStatus.COMPLETED,
                               RecoveryOperationStatus.FAILED,
                               RecoveryOperationStatus.EXPIRED)

    def _validate_active_attempt(self, now: datetime, attempt: int) -> None:
        now = _aware(now)
        self._expire_if_due(now)
        if self.status is not RecoveryOperationStatus.PROVISIONING:
            raise OperationTransitionError(OperationTransitionError.INVALID_TRANSITION)
        if attempt != self.attempt_count:
            raise OperationTransitionError(OperationTransitionError.STALE_ATTEMPT)
        if self.lease_until is None:
            raise OperationTransitionError(OperationTransitionError.INVALID_TRANSITION)
        if now >= self.lease_until:
            raise OperationTransitionError(OperationTransitionError.LEASE_EXPIRED)

    def _expire_if_due(self, now: datetime) -> None:
        if _aware(now) >= self.expires_at:
            self.status = RecoveryOperationStatus.EXPIRED
            self.updated_at = _aware(now)
            self.lease_until = None
            raise OperationTransitionError(OperationTransitionError.EXPIRED)


class AbuseSubjectKind(str, Enum):
    IP = "Ip"
    PHONE = "Phone"
    ACCOUNT = "Account"


class AbuseAction(str, Enum):
    RECOVERY_REQUEST = "RecoveryRequest"
    SMS_DISPATCH = "SmsDispatch"
    GRANT_CLAIM = "GrantClaim"


class AbuseDecision(str, Enum):
    ALLOW = "Allow"
    DENY = "Deny"
    REQUIRE_ADDITIONAL_VERIFICATION = "RequireAdditionalVerification"


class AbuseModelError(ValueError):
    INVALID_FINGERPRINT_VERSION = "InvalidFingerprintVersion"
    INVALID_ATTEMPT_LIMIT = "InvalidAttemptLimit"
    INVALID_WINDOW = "InvalidWindow"
    INVALID_REASON_CODE = "InvalidReasonCode"
    INVALID_LOCK_EXPIRY = "InvalidLockExpiry"
    LOCK_ALREADY_RELEASED = "LockAlreadyReleased"
    INVALID_RELEASE_TIME = "InvalidReleaseTime"
    LOCK_NOT_ACTIVE = "LockNotActive"
    NO_SUBJECTS = "NoSubjects"
    DUPLICATE_SUBJECTS = "DuplicateSubjects"

    def __init__(self, code: str):
        super().__init__(code)
        self.code = code


@dataclass(frozen=True)
class SubjectFingerprint:
    key_version: int
    digest: bytes

    def __post_init__(self):
        if isinstance(self.key_version, bool) or not isinstance(self.key_version, int) or not 1 <= self.key_version <= 65535:
            raise AbuseModelError(AbuseModelError.INVALID_FINGERPRINT_VERSION)
        if len(self.digest) != 32:
            raise ValueError("fingerprint digest must contain exactly 32 bytes")


@dataclass(frozen=True)
class AbuseSubject:
    kind: AbuseSubjectKind
    fingerprint: SubjectFingerprint


@dataclass(frozen=True)
class AbuseLimit:
    action: AbuseAction
    subject_kind: AbuseSubjectKind
    max_attempts: int
    window: timedelta

    def __post_init__(self):
        if isinstance(self.max_attempts, bool) or not isinstance(self.max_attempts, int) or not 1 <= self.max_attempts <= 2**32 - 1:
            raise AbuseModelError(AbuseModelError.INVALID_ATTEMPT_LIMIT)
        if self.window <= timedelta(0):
            raise AbuseModelError(AbuseModelError.INVALID_WINDOW)


@dataclass
class AbuseLock:
    id: str
    subject: AbuseSubject
    reason_code: str
    created_at: datetime
    expires_at: Optional[datetime] = None
    released_at: Optional[datetime] = None

    def __post_init__(self):
        _validate_ulid(self.id)
        self.created_at = _aware(self.created_at)
        if self.expires_at is not None:
            self.expires_at = _aware(self.expires_at)
        if self.released_at is not None:
            self.released_at = _aware(self.released_at)
        if not self.reason_code.strip() or len(self.reason_code.encode("utf-8")) > 128:
            raise AbuseModelError(AbuseModelError.INVALID_REASON_CODE)
        if self.expires_at is not None and self.expires_at <= self.created_at:
            raise AbuseModelError(AbuseModelError.INVALID_LOCK_EXPIRY)

    def is_active_at(self, now: datetime) -> bool:
        now = _aware(now)
        return (self.created_at <= now and self.released_at is None and
                (self.expires_at is None or now < self.expires_at))

    def release(self, now: datetime) -> None:
        now = _aware(now)
        if self.released_at is not None:
            raise AbuseModelError(AbuseModelError.LOCK_ALREADY_RELEASED)
        if now < self.created_at:
            raise AbuseModelError(AbuseModelError.INVALID_RELEASE_TIME)
        if not self.is_active_at(now):
            raise AbuseModelError(AbuseModelError.LOCK_NOT_ACTIVE)
        self.released_at = now


@dataclass(frozen=True)
class AbuseObservation:
    action: AbuseAction
    subjects: tuple[AbuseSubject, ...]
    observed_at: datetime

    def __post_init__(self):
        object.__setattr__(self, "observed_at", _aware(self.observed_at))
        if not self.subjects:
            raise AbuseModelError(AbuseModelError.NO_SUBJECTS)
        if len(set(self.subjects)) != len(self.subjects):
            raise AbuseModelError(AbuseModelError.DUPLICATE_SUBJECTS)


@dataclass(frozen=True)
class ExceededAbuseLimit:
    action: AbuseAction
    subject_kind: AbuseSubjectKind
    max_attempts: int
    window: timedelta

    def __post_init__(self):
        if isinstance(self.max_attempts, bool) or not isinstance(self.max_attempts, int) or not 0 <= self.max_attempts <= 2**32 - 1:
            raise ValueError("max_attempts must fit Rust u32")


@dataclass(frozen=True)
class AbuseEvaluation:
    decision: AbuseDecision
    matched_lock_ids: tuple[str, ...] = ()
    exceeded_limits: tuple[ExceededAbuseLimit, ...] = ()
    reason_codes: tuple[str, ...] = ()

    def __post_init__(self):
        for lock_id in self.matched_lock_ids:
            _validate_ulid(lock_id)

    @classmethod
    def allow(cls) -> "AbuseEvaluation":
        return cls(AbuseDecision.ALLOW)

    @classmethod
    def deny(cls, reason_code: str) -> "AbuseEvaluation":
        return cls(AbuseDecision.DENY, reason_codes=(reason_code,))

    @classmethod
    def require_additional_verification(cls, reason_code: str) -> "AbuseEvaluation":
        return cls(AbuseDecision.REQUIRE_ADDITIONAL_VERIFICATION,
                   reason_codes=(reason_code,))


@dataclass(frozen=True)
class AbusePolicyError(Exception):
    code: str
    message: str

    def __str__(self):
        return f"{self.code}: {self.message}"


class AbusePolicy(Protocol):
    async def evaluate(self, observation: AbuseObservation) -> AbuseEvaluation: ...


class RecoveryGrantStore(Protocol):
    async def consume(self, token_hash: bytes) -> Optional[RecoveryGrant]: ...


class RecoveryWorkflowStore(Protocol):
    """Atomic persistence contract for a complete recovery attempt lifecycle."""

    async def claim(
        self, token_hash: bytes
    ) -> Optional[tuple[RecoveryGrant, RecoveryOperation]]: ...
    async def get_grant_for_operation(
        self, operation_id: str
    ) -> Optional[RecoveryGrant]: ...
    async def begin_provisioning(
        self, operation_id: str, lease_duration: timedelta
    ) -> int: ...
    async def mark_retryable(
        self, operation_id: str, attempt: int, error_code: str
    ) -> None: ...
    async def mark_failed(
        self, operation_id: str, attempt: int, error_code: str
    ) -> None: ...
    async def mark_completed(self, operation_id: str, attempt: int) -> None: ...


class RecoveryPolicy(Protocol):
    async def check(self, identity_provider: str, subject_id: str,
                    requester: RecoveryRequester) -> None: ...


class RecoveryProvisioner(Protocol):
    async def provision(self, identity_provider: str, subject_id: str,
                        requester: RecoveryRequester) -> None: ...


class RecoveryCoordinator:
    def __init__(self, store: RecoveryGrantStore, policy: RecoveryPolicy,
                 provisioner: RecoveryProvisioner):
        self._store = store
        self._policy = policy
        self._provisioner = provisioner

    async def execute(self, bearer_token: str, requester: RecoveryRequester) -> RecoveryReceipt:
        if not bearer_token:
            raise RecoveryError("invalid_token", "Recovery token is empty")
        token_hash = sha256(bearer_token.encode("utf-8")).digest()
        grant = await self._store.consume(token_hash)
        if grant is None:
            raise RecoveryError("invalid_or_consumed_grant",
                                "Recovery grant is invalid, expired or already consumed")
        if not grant.is_consumed_valid_at(utc_now()):
            raise RecoveryError("invalid_grant_state", "Consumed grant has an invalid state")
        await self._policy.check(grant.identity_provider, grant.subject_id, requester)
        await self._provisioner.provision(grant.identity_provider, grant.subject_id, requester)
        return RecoveryReceipt(grant.id, grant.identity_provider, grant.subject_id)


class PersistentRecoveryCoordinator:
    """Execute recovery through the atomic grant/operation workflow store.

    The caller must provide keyed AbuseSubject fingerprints in RecoveryRequester.
    This coordinator never derives persistent fingerprints from raw identifiers.
    """

    def __init__(
        self,
        store: RecoveryWorkflowStore,
        abuse_policy: AbusePolicy,
        policy: RecoveryPolicy,
        provisioner: RecoveryProvisioner,
        lease_duration: timedelta = timedelta(minutes=2),
    ):
        if lease_duration <= timedelta(0):
            raise ValueError("lease_duration must be positive")
        self._store = store
        self._abuse_policy = abuse_policy
        self._policy = policy
        self._provisioner = provisioner
        self._lease_duration = lease_duration

    async def execute(
        self, bearer_token: str, requester: RecoveryRequester
    ) -> RecoveryReceipt:
        if not bearer_token:
            raise RecoveryError("invalid_token", "Recovery token is empty")
        if not requester.abuse_subjects:
            raise RecoveryError(
                "abuse_fingerprints_required",
                "Keyed IP, phone or account fingerprints are required",
            )

        token_hash = sha256(bearer_token.encode("utf-8")).digest()
        subjects = requester.abuse_subjects

        request_evaluation = await self._abuse_policy.evaluate(
            AbuseObservation(AbuseAction.RECOVERY_REQUEST, subjects, utc_now())
        )
        self._enforce_abuse_evaluation(request_evaluation)
        claim_evaluation = await self._abuse_policy.evaluate(
            AbuseObservation(AbuseAction.GRANT_CLAIM, subjects, utc_now())
        )
        self._enforce_abuse_evaluation(claim_evaluation)

        claimed = await self._store.claim(token_hash)
        if claimed is None:
            raise RecoveryError(
                "invalid_or_consumed_grant",
                "Recovery grant is invalid, expired or already consumed",
            )
        grant, operation = claimed
        if not grant.is_consumed_valid_at(utc_now()):
            raise RecoveryError("invalid_grant_state", "Consumed grant has an invalid state")

        attempt = await self._store.begin_provisioning(
            operation.id, self._lease_duration
        )
        try:
            await self._policy.check(
                grant.identity_provider, grant.subject_id, requester
            )
        except RecoveryError as exc:
            await self._store.mark_failed(operation.id, attempt, exc.code)
            raise
        except Exception:
            await self._store.mark_failed(operation.id, attempt, "policy_error")
            raise

        try:
            await self._provisioner.provision(
                grant.identity_provider, grant.subject_id, requester
            )
        except Exception as exc:
            error_code = (
                exc.code if isinstance(exc, RecoveryError) else "provisioning_error"
            )
            # Leave a durable retryable operation; a later worker must acquire
            # a fresh lease and use the persisted operation ID/attempt fencing.
            await self._store.mark_retryable(operation.id, attempt, error_code)
            raise

        await self._store.mark_completed(operation.id, attempt)
        return RecoveryReceipt(grant.id, grant.identity_provider, grant.subject_id)

    async def resume(
        self, operation_id: str, requester: RecoveryRequester
    ) -> RecoveryReceipt:
        """Resume a persisted retryable operation without requiring the bearer token.

        This method is intended only for an authenticated internal worker. The
        operation ID must come from the trusted queue/database, never directly
        from an unauthenticated public request.
        """
        grant = await self._store.get_grant_for_operation(operation_id)
        if grant is None or not grant.is_consumed_valid_at(utc_now()):
            raise RecoveryError("invalid_operation", "Recovery operation has no valid grant")

        attempt = await self._store.begin_provisioning(
            operation_id, self._lease_duration
        )
        try:
            await self._policy.check(
                grant.identity_provider, grant.subject_id, requester
            )
        except RecoveryError as exc:
            await self._store.mark_failed(operation_id, attempt, exc.code)
            raise
        except Exception:
            await self._store.mark_failed(operation_id, attempt, "policy_error")
            raise

        try:
            await self._provisioner.provision(
                grant.identity_provider, grant.subject_id, requester
            )
        except Exception as exc:
            error_code = (
                exc.code if isinstance(exc, RecoveryError) else "provisioning_error"
            )
            await self._store.mark_retryable(operation_id, attempt, error_code)
            raise

        await self._store.mark_completed(operation_id, attempt)
        return RecoveryReceipt(grant.id, grant.identity_provider, grant.subject_id)

    @staticmethod
    def _enforce_abuse_evaluation(evaluation: AbuseEvaluation) -> None:
        if evaluation.decision is AbuseDecision.DENY:
            raise RecoveryError(
                "abuse_denied",
                ",".join(evaluation.reason_codes) or "Recovery blocked by abuse policy",
            )
        if evaluation.decision is AbuseDecision.REQUIRE_ADDITIONAL_VERIFICATION:
            raise RecoveryError(
                "additional_verification_required",
                ",".join(evaluation.reason_codes) or "Additional verification required",
            )


__all__ = [
    "RecoveryError", "RecoveryRequester", "RecoveryReceipt", "RecoveryGrant",
    "RecoveryOperationStatus", "OperationTransitionError", "RecoveryOperation",
    "AbuseSubjectKind", "AbuseAction", "AbuseDecision", "AbuseModelError",
    "SubjectFingerprint", "AbuseSubject", "AbuseLimit", "AbuseLock",
    "AbuseObservation", "ExceededAbuseLimit", "AbuseEvaluation",
    "AbusePolicyError", "AbusePolicy", "RecoveryGrantStore", "RecoveryWorkflowStore", "RecoveryPolicy",
    "RecoveryProvisioner", "RecoveryCoordinator", "PersistentRecoveryCoordinator", "new_ulid",
]
