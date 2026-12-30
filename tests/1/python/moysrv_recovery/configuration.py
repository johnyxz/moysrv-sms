"""Strict runtime configuration loaders for recovery abuse protection.

Secrets are read from a dedicated root-owned JSON file. No defaults are
provided for abuse thresholds: deployments must configure every intended rule.
"""
from __future__ import annotations

import json
import math
import os
import re
import stat
from datetime import timedelta
from pathlib import Path
from typing import Any

from .core import AbuseAction, AbuseLimit, AbuseSubjectKind
from .fingerprints import AbuseFingerprintError, AbuseFingerprintKeyring


class RecoveryConfigError(ValueError):
    """Invalid or insecure recovery runtime configuration."""


_HEX = re.compile(r"(?:[0-9a-fA-F]{2})+\Z", re.ASCII)
_ACTIONS = {item.value: item for item in AbuseAction}
_KINDS = {item.value: item for item in AbuseSubjectKind}


def _read_root_secret_file(path: str | os.PathLike[str]) -> bytes:
    """Read a regular root-owned secret file; allow only dedicated-group read access."""
    flags = os.O_RDONLY | getattr(os, "O_CLOEXEC", 0) | getattr(os, "O_NOFOLLOW", 0)
    try:
        fd = os.open(os.fspath(path), flags)
    except OSError as exc:
        raise RecoveryConfigError(f"cannot open secret file: {exc}") from exc
    try:
        info = os.fstat(fd)
        if not stat.S_ISREG(info.st_mode):
            raise RecoveryConfigError("secret path must be a regular file")
        if info.st_uid != 0:
            raise RecoveryConfigError("secret file must be owned by root")
        if info.st_mode & 0o027:
            raise RecoveryConfigError("secret file must be root:group 0640 or stricter (no world access)")
        chunks = []
        while True:
            chunk = os.read(fd, 65536)
            if not chunk:
                break
            chunks.append(chunk)
        return b"".join(chunks)
    finally:
        os.close(fd)


def _decode_json(raw: bytes, label: str) -> dict[str, Any]:
    try:
        value = json.loads(raw.decode("utf-8"))
    except (UnicodeDecodeError, json.JSONDecodeError) as exc:
        raise RecoveryConfigError(f"{label} must be valid UTF-8 JSON") from exc
    if not isinstance(value, dict):
        raise RecoveryConfigError(f"{label} root must be a JSON object")
    return value


def parse_fingerprint_keyring(raw: str | bytes) -> AbuseFingerprintKeyring:
    """Load versioned HMAC keys from a protected root-owned JSON file.

    Format: {"active_version": 2, "keys": {"1": "<hex>", "2": "<hex>"}}
    Every retained key is loaded so historical fingerprints/locks remain usable.
    """
    payload = raw.encode("utf-8") if isinstance(raw, str) else raw
    if not isinstance(payload, bytes):
        raise RecoveryConfigError("fingerprint key configuration must be text or bytes")
    data = _decode_json(payload, "fingerprint key file")
    if set(data) != {"active_version", "keys"}:
        raise RecoveryConfigError("fingerprint key file requires only active_version and keys")
    active = data["active_version"]
    entries = data["keys"]
    if isinstance(active, bool) or not isinstance(active, int):
        raise RecoveryConfigError("active_version must be an integer")
    if not isinstance(entries, dict) or not entries:
        raise RecoveryConfigError("keys must be a non-empty object")
    keys: dict[int, bytes] = {}
    for raw_version, raw_key in entries.items():
        if not isinstance(raw_version, str) or not raw_version.isascii() or not raw_version.isdecimal():
            raise RecoveryConfigError("key versions must be decimal strings")
        version = int(raw_version)
        if str(version) != raw_version or not 1 <= version <= 65535:
            raise RecoveryConfigError("key versions must be canonical integers from 1 to 65535")
        if not isinstance(raw_key, str) or not _HEX.fullmatch(raw_key):
            raise RecoveryConfigError(f"key version {version} must be hexadecimal")
        key = bytes.fromhex(raw_key)
        if len(key) < 32:
            raise RecoveryConfigError(f"key version {version} must contain at least 32 bytes")
        keys[version] = key
    try:
        return AbuseFingerprintKeyring(keys, active)
    except AbuseFingerprintError as exc:
        raise RecoveryConfigError(str(exc)) from exc


def load_fingerprint_keyring(path: str | os.PathLike[str]) -> AbuseFingerprintKeyring:
    """Load keys only from a protected root-owned secret file."""
    return parse_fingerprint_keyring(_read_root_secret_file(path))


def parse_abuse_limits(raw: str | bytes) -> tuple[AbuseLimit, ...]:
    """Parse explicitly configured rolling-window limits; empty means no limits."""
    try:
        value = json.loads(raw.decode("utf-8") if isinstance(raw, bytes) else raw)
    except (UnicodeDecodeError, json.JSONDecodeError, TypeError) as exc:
        raise RecoveryConfigError("abuse limits must be valid JSON") from exc
    if not isinstance(value, list):
        raise RecoveryConfigError("abuse limits root must be a JSON array")
    limits = []
    seen = set()
    for index, item in enumerate(value):
        if not isinstance(item, dict) or set(item) != {
            "action", "subject_kind", "max_attempts", "window_seconds"
        }:
            raise RecoveryConfigError(f"abuse limit {index} has an invalid shape")
        action = _ACTIONS.get(item["action"]) if isinstance(item["action"], str) else None
        kind = _KINDS.get(item["subject_kind"]) if isinstance(item["subject_kind"], str) else None
        attempts = item["max_attempts"]
        seconds = item["window_seconds"]
        if action is None or kind is None:
            raise RecoveryConfigError(f"abuse limit {index} has an unknown action or subject_kind")
        if isinstance(attempts, bool) or not isinstance(attempts, int):
            raise RecoveryConfigError(f"abuse limit {index} max_attempts must be an integer")
        if isinstance(seconds, bool) or not isinstance(seconds, (int, float)):
            raise RecoveryConfigError(f"abuse limit {index} window_seconds must be numeric")
        if isinstance(seconds, float) and (not math.isfinite(seconds) or not seconds.is_integer()):
            raise RecoveryConfigError(f"abuse limit {index} window_seconds must be a finite whole number")
        if seconds <= 0:
            raise RecoveryConfigError(f"abuse limit {index} window_seconds must be positive")
        key = (action, kind)
        if key in seen:
            raise RecoveryConfigError(f"duplicate abuse limit for {action.value}/{kind.value}")
        seen.add(key)
        try:
            limits.append(AbuseLimit(action, kind, attempts, timedelta(seconds=int(seconds))))
        except (ValueError, OverflowError) as exc:
            raise RecoveryConfigError(f"invalid abuse limit {index}: {exc}") from exc
    return tuple(limits)


def load_abuse_limits(path: str | os.PathLike[str]) -> tuple[AbuseLimit, ...]:
    try:
        raw = Path(path).read_bytes()
    except OSError as exc:
        raise RecoveryConfigError(f"cannot read abuse limits file: {exc}") from exc
    return parse_abuse_limits(raw)


__all__ = [
    "RecoveryConfigError",
    "parse_fingerprint_keyring",
    "load_fingerprint_keyring",
    "parse_abuse_limits",
    "load_abuse_limits",
]
