# MOYSRV SMS security model

This document describes the MOYSRV security primitives currently implemented in the work branch. It is not a production deployment approval.

## Key derivation

`MOYSRV\\Sms\\Security\\PhoneCrypto` accepts the Joomla application secret as master key material. It requires at least 32 bytes and derives independent 32-byte keys using HKDF-SHA-256:

- `moysrv-sms/phone-encryption/v1` for authenticated encryption;
- `moysrv-sms/phone-lookup/v1` for blind indexes and OTP hashes.

The master secret and derived keys must never be committed, logged, or stored in extension tables.

## Phone storage

Phone ciphertext uses AES-256-GCM with a fresh 96-bit nonce and 128-bit authentication tag. The serialized format is:

`v1:base64(nonce || tag || ciphertext)`

The fixed AAD value `moysrv-sms:phone:v1` binds ciphertext to this data type. Authentication failure raises an exception; callers must not interpret a failure as an empty phone number.

Phone lookup uses HMAC-SHA-256 over a domain-separated normalized number. The same number under a different master secret produces a different index.

## IP privacy

IP addresses used for abuse-control aggregation are validated and converted to keyed HMAC-SHA-256 values. Raw IP addresses must not be stored in OTP challenge rows or audit metadata unless a separately reviewed operational requirement explicitly demands short-lived retention.

## OTP

The implemented primitive accepts exactly six decimal digits and binds the HMAC to purpose and Joomla account ID. Verification uses `hash_equals`. OTP plaintext must exist only in process memory long enough to compose the outgoing SMS; never persist it or include it in logs.

The database service still needs a separate implementation of atomic issue/verify, persistent rate-limit counters, account/phone/IP blocks, expiry and consumed-state enforcement. The upstream kwtSMS OTP service is retained only as an audit reference and is not approved unchanged for production.

## Huawei transport

The MOYSRV transport calls the pre-existing `/usr/local/bin/huawei-sms` helper using an argument vector, never a shell-concatenated command. An ambiguous timeout is reported as UNKNOWN and must not trigger an automatic retry. ACCEPTED means the helper accepted the request, not that the handset received the SMS.

## Compatibility and migration

The new `PhoneCrypto` format is versioned and intentionally does not silently decrypt legacy CBC ciphertext. A migration must identify existing data, decrypt it using the legacy implementation in a controlled offline process, re-encrypt it with v1, verify row counts and authentication, and retain a rollback backup before any production change.

## Release gate

No production installation until the following are complete:

1. Joomla 6 component and plugin manifests, services and ACL reviewed.
2. Phone registry enforcing a maximum of five independently verified numbers per account.
3. Atomic OTP issue, send-result handling, verification and one-time consumption.
4. Persistent rate limits and lockouts by phone, IP, account and global scope.
5. MFA-after-password and standalone SMS login implemented as separate flows.
6. Huawei test mode and real helper integration tests verified on a non-production environment.
7. Joomla package install/update/uninstall tested on a disposable Joomla 6.2 instance.
8. Matrix recovery integration implemented separately and restricted to trusted-device recovery/rebinding.
