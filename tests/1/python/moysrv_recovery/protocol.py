"""Versioned JSON contracts shared by Recovery, Joomla and MAS (Rust parity)."""
from __future__ import annotations

from dataclasses import dataclass
from datetime import datetime, timezone
from enum import Enum
import re
from uuid import UUID


class ContractError(ValueError):
    EMPTY_ISSUER = "EmptyIssuer"
    EMPTY_SUBJECT = "EmptySubject"
    ACCOUNT_LINK_NOT_ACTIVE = "AccountLinkNotActive"
    INVALID_PHONE = "InvalidPhone"


def _utc(value: datetime) -> datetime:
    if value.tzinfo is None or value.utcoffset() is None:
        raise ValueError("datetime must be timezone-aware")
    return value.astimezone(timezone.utc)


def _format_datetime(value: datetime) -> str:
    """Match chrono DateTime<Utc> RFC3339 AutoSi output."""
    value = _utc(value)
    base = value.strftime("%Y-%m-%dT%H:%M:%S")
    if value.microsecond:
        fraction = f"{value.microsecond:06d}".rstrip("0")
        base += "." + fraction
    return base + "+00:00"


def _parse_datetime(value: str) -> datetime:
    parsed = datetime.fromisoformat(value.replace("Z", "+00:00"))
    return _utc(parsed)


@dataclass(frozen=True)
class MatrixIdentity:
    issuer: str
    subject: str

    def validate(self) -> None:
        if not self.issuer.strip():
            raise ContractError(ContractError.EMPTY_ISSUER)
        if not self.subject.strip():
            raise ContractError(ContractError.EMPTY_SUBJECT)

    def to_dict(self) -> dict:
        return {"issuer": self.issuer, "subject": self.subject}

    @classmethod
    def from_dict(cls, data: dict) -> "MatrixIdentity":
        return cls(issuer=data["issuer"], subject=data["subject"])


@dataclass(frozen=True)
class AccountLinkLookupRequest:
    identity: MatrixIdentity

    def to_dict(self) -> dict:
        return {"identity": self.identity.to_dict()}

    @classmethod
    def from_dict(cls, data: dict) -> "AccountLinkLookupRequest":
        return cls(MatrixIdentity.from_dict(data["identity"]))


class AccountLinkStatus(str, Enum):
    PENDING = "PENDING"
    ACTIVE = "ACTIVE"
    REVOKED = "REVOKED"


@dataclass(frozen=True)
class AccountLinkResponse:
    link_id: UUID
    identity: MatrixIdentity
    status: AccountLinkStatus

    def validate_for_recovery(self) -> None:
        self.identity.validate()
        if self.status is not AccountLinkStatus.ACTIVE:
            raise ContractError(ContractError.ACCOUNT_LINK_NOT_ACTIVE)

    def to_dict(self) -> dict:
        return {"link_id": str(self.link_id), "identity": self.identity.to_dict(),
                "status": self.status.value}

    @classmethod
    def from_dict(cls, data: dict) -> "AccountLinkResponse":
        return cls(UUID(data["link_id"]), MatrixIdentity.from_dict(data["identity"]),
                   AccountLinkStatus(data["status"]))


@dataclass(frozen=True)
class VerifiedPhoneRequest:
    link_id: UUID

    def to_dict(self) -> dict:
        return {"link_id": str(self.link_id)}

    @classmethod
    def from_dict(cls, data: dict) -> "VerifiedPhoneRequest":
        return cls(UUID(data["link_id"]))


_E164 = re.compile(r"\+[1-9][0-9]{7,14}\Z", re.ASCII)


@dataclass(frozen=True)
class VerifiedPhoneResponse:
    link_id: UUID
    phone_e164: str
    verified_at: datetime

    def __post_init__(self) -> None:
        object.__setattr__(self, "verified_at", _utc(self.verified_at))

    def validate(self) -> None:
        if not _E164.fullmatch(self.phone_e164):
            raise ContractError(ContractError.INVALID_PHONE)

    def to_dict(self) -> dict:
        return {"link_id": str(self.link_id), "phone_e164": self.phone_e164,
                "verified_at": _format_datetime(self.verified_at)}

    @classmethod
    def from_dict(cls, data: dict) -> "VerifiedPhoneResponse":
        return cls(UUID(data["link_id"]), data["phone_e164"],
                   _parse_datetime(data["verified_at"]))
