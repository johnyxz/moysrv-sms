"""Versioned keyed fingerprints for abuse-policy subjects.

The HMAC key is a server-side secret. Only the resulting 32-byte digest and
its non-secret key version are persisted by PostgresAbusePolicy.
"""
from __future__ import annotations

import hashlib
import hmac
import ipaddress
import re
from collections.abc import Mapping

from .core import AbuseSubject, AbuseSubjectKind, SubjectFingerprint


_PHONE_E164 = re.compile(r"^\+[1-9][0-9]{1,14}$")
_DOMAIN = b"MOYSRV-ACCOUNT-RECOVERY-ABUSE\x00"


class AbuseFingerprintError(ValueError):
    """Invalid or unavailable keyed fingerprint configuration/input."""


class AbuseFingerprintKeyring:
    def __init__(
        self, keys: Mapping[int, bytes], active_version: int
    ):
        if not isinstance(keys, Mapping) or not keys:
            raise AbuseFingerprintError("at least one fingerprint key is required")
        normalized: dict[int, bytes] = {}
        for version, key in keys.items():
            if isinstance(version, bool) or not isinstance(version, int) or not 1 <= version <= 65535:
                raise AbuseFingerprintError("key versions must be integers from 1 to 65535")
            if not isinstance(key, bytes) or len(key) < 32:
                raise AbuseFingerprintError("each fingerprint key must contain at least 32 bytes")
            normalized[version] = bytes(key)
        if active_version not in normalized:
            raise AbuseFingerprintError("active key version is not present in the keyring")
        self._keys = normalized
        self.active_version = active_version

    def _fingerprint(self, kind: AbuseSubjectKind, payload: bytes) -> AbuseSubject:
        version = self.active_version
        message = (
            _DOMAIN
            + version.to_bytes(2, "big")
            + kind.value.encode("ascii")
            + b"\x00"
            + payload
        )
        digest = hmac.new(self._keys[version], message, hashlib.sha256).digest()
        return AbuseSubject(kind, SubjectFingerprint(version, digest))

    def ip(self, value: str | ipaddress.IPv4Address | ipaddress.IPv6Address) -> AbuseSubject:
        try:
            address = ipaddress.ip_address(value)
        except ValueError as exc:
            raise AbuseFingerprintError("invalid IP address") from exc
        return self._fingerprint(AbuseSubjectKind.IP, address.compressed.encode("ascii"))

    def phone(self, value: str) -> AbuseSubject:
        if not isinstance(value, str) or not _PHONE_E164.fullmatch(value):
            raise AbuseFingerprintError("phone number must be canonical E.164")
        return self._fingerprint(AbuseSubjectKind.PHONE, value.encode("ascii"))

    def account(self, identity_provider: str, subject_id: str) -> AbuseSubject:
        if not isinstance(identity_provider, str) or not identity_provider:
            raise AbuseFingerprintError("identity_provider must be non-empty text")
        if not isinstance(subject_id, str) or not subject_id:
            raise AbuseFingerprintError("subject_id must be non-empty text")
        issuer = identity_provider.encode("utf-8")
        subject = subject_id.encode("utf-8")
        # Length-prefixing makes the pair unambiguous without altering
        # case-sensitive OIDC subject identifiers.
        payload = (
            len(issuer).to_bytes(4, "big") + issuer
            + len(subject).to_bytes(4, "big") + subject
        )
        return self._fingerprint(AbuseSubjectKind.ACCOUNT, payload)


__all__ = ["AbuseFingerprintError", "AbuseFingerprintKeyring"]
