# Roadmap

This is a work-in-progress plan, not a declaration that these features are implemented.

## 0.1.0 — project foundation
- Preserve upstream GPL notices and document provenance.
- Establish Joomla package structure and Huawei transport adapter.
- Add automated static checks and a reproducible package build.
- No production installation until install, update and uninstall paths are tested.

## 0.2.0 — verified phone registry
- Add/remove phone numbers, verify ownership, choose primary.
- Enforce maximum five verified numbers per Joomla account.
- Encrypt stored phone values and use keyed hashes for lookup/uniqueness.
- Add CSRF, ACL and transaction-safe operations.

## 0.3.0 — OTP and abuse protection
- Add challenge lifecycle, expiry, attempt limits and one-time consumption.
- Persistent per-phone, per-IP, per-account and global limits.
- Audit history and administrator review/lock controls.
- Privacy-safe logs and test mode.

## 0.4.0 — authentication flows
- Joomla-native MFA after password login.
- Standalone SMS login as a separate flow, preserving normal password login.
- Tests for session fixation, account enumeration, replay and rate-limit bypass.

## Later — Matrix/MAS recovery
- Integrate only the emergency trusted-device recovery/re-binding flow.
- Preserve confirmation from an already-authorized device.
- No SMS challenge on normal Matrix sign-in.
