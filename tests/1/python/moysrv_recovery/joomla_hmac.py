"""HMAC-SHA256 request authentication for the Joomla recovery connector."""
from __future__ import annotations
import hashlib
import hmac
import os
import stat
from pathlib import Path
import re
import time
from dataclasses import dataclass

DEFAULT_CONFIG = "/etc/moysrv-account-recovery/joomla-hmac.conf"
_HEX_64 = re.compile(r"[0-9a-fA-F]{64}\Z", re.ASCII)
_SECRET_HEX = re.compile(r"(?:[0-9a-fA-F]{2}){32,}\Z", re.ASCII)
_KEY_ID = re.compile(r"[a-zA-Z0-9_-]{1,32}\Z", re.ASCII)
_TIMESTAMP = re.compile(r"[0-9]{10,12}\Z", re.ASCII)

class JoomlaHmacError(ValueError):
    """Invalid HMAC configuration or request canonicalization input."""

@dataclass(frozen=True)
class SignedHeaders:
    key_id: str
    timestamp: str
    nonce: str
    signature: str

    def as_http_headers(self) -> dict[str, str]:
        """Return the exact header names consumed by Joomla RecoveryMachineAuth."""
        return {
            "X-MOYSRV-Key-Id": self.key_id,
            "X-MOYSRV-Timestamp": self.timestamp,
            "X-MOYSRV-Nonce": self.nonce,
            "X-MOYSRV-Signature": self.signature,
        }

@dataclass(frozen=True)
class JoomlaHmacConfig:
    key_id: str
    secret: bytes

    def __post_init__(self):
        if not isinstance(self.key_id, str) or not _KEY_ID.fullmatch(self.key_id):
            raise JoomlaHmacError("key_id must match Joomla ASCII key identifier format")
        if not isinstance(self.secret, bytes) or len(self.secret) < 32:
            raise JoomlaHmacError("secret must contain at least 32 bytes")

    @classmethod
    def load(cls):
        return cls.from_file(
            os.environ.get("MOYSRV_JOOMLA_HMAC_CONFIG", DEFAULT_CONFIG),
            require_secure=True,
        )

    @classmethod
    def from_file(cls, path, *, require_secure=False):
        try:
            if require_secure:
                flags = os.O_RDONLY | getattr(os, "O_CLOEXEC", 0) | getattr(os, "O_NOFOLLOW", 0)
                fd = os.open(os.fspath(path), flags)
                try:
                    info = os.fstat(fd)
                    if not stat.S_ISREG(info.st_mode) or info.st_uid != 0:
                        raise JoomlaHmacError("HMAC config must be a regular root-owned file")
                    if info.st_mode & 0o027:
                        raise JoomlaHmacError("HMAC config must be root:group 0640 or stricter")
                    chunks = []
                    while True:
                        chunk = os.read(fd, 65536)
                        if not chunk:
                            break
                        chunks.append(chunk)
                    contents = b"".join(chunks).decode("utf-8")
                finally:
                    os.close(fd)
            else:
                contents = Path(path).read_text(encoding="utf-8")
        except JoomlaHmacError:
            raise
        except (OSError, UnicodeDecodeError) as exc:
            raise JoomlaHmacError(f"configuration I/O error: {exc}") from exc
        values = {}
        for raw_line in contents.splitlines():
            line = raw_line.strip()
            if not line or line.startswith("#"):
                continue
            if "=" not in line:
                raise JoomlaHmacError("expected key=value")
            key, value = (part.strip() for part in line.split("=", 1))
            if key not in ("key_id", "secret_hex"):
                raise JoomlaHmacError("unknown field")
            if key in values:
                raise JoomlaHmacError("duplicate field")
            values[key] = value
        key_id = values.get("key_id", "")
        if not _KEY_ID.fullmatch(key_id):
            raise JoomlaHmacError("missing or invalid key_id")
        secret_hex = values.get("secret_hex")
        if secret_hex is None:
            raise JoomlaHmacError("missing secret_hex")
        if not _SECRET_HEX.fullmatch(secret_hex):
            raise JoomlaHmacError("secret_hex must encode at least 32 bytes")
        return cls(key_id, bytes.fromhex(secret_hex))

    def sign_request(self, method, request_uri, body):
        return self.sign_at(method, request_uri, int(time.time()), os.urandom(32).hex(), body)

    def sign_at(self, method, request_uri, timestamp, nonce, body):
        if not isinstance(method, str) or not method or not method.isascii():
            raise JoomlaHmacError("invalid HTTP method")
        normalized_method = method.upper()
        if not all(char.isupper() or char == "-" for char in normalized_method):
            raise JoomlaHmacError("invalid HTTP method")
        if (not isinstance(request_uri, str) or not request_uri
                or "\r" in request_uri or "\n" in request_uri):
            raise JoomlaHmacError("invalid request URI")
        if (isinstance(timestamp, bool) or not isinstance(timestamp, int)
                or not _TIMESTAMP.fullmatch(str(timestamp))):
            raise JoomlaHmacError("timestamp must contain 10 to 12 decimal digits")
        if not isinstance(nonce, str) or not _HEX_64.fullmatch(nonce):
            raise JoomlaHmacError("nonce must contain exactly 64 hexadecimal characters")
        nonce = nonce.lower()
        if not isinstance(body, bytes):
            raise JoomlaHmacError("body must be bytes")
        body_hash = hashlib.sha256(body).hexdigest()
        canonical = f"{normalized_method}\n{request_uri}\n{timestamp}\n{nonce}\n{body_hash}"
        signature = hmac.new(self.secret, canonical.encode("utf-8"), hashlib.sha256).hexdigest()
        return SignedHeaders(self.key_id, str(timestamp), nonce, signature)
