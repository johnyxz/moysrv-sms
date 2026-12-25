# MOYSRV SMS security model

This document describes the MOYSRV security primitives currently implemented in the work branch. It is not a production deployment approval.

## Key derivation

`PhoneCryptoFactory` loads a single 32-byte SMS master secret from `#__moysrv_sms_crypto`. The row is created by the Joomla installer after the SQL schema is applied. The secret is stored as 64 lowercase hexadecimal characters and decoded to 32 raw bytes before constructing `PhoneCrypto`. The factory refuses malformed or unsupported records and never silently replaces them. `PhoneCrypto` derives independent 32-byte keys using HKDF-SHA-256:

- `moysrv-sms/phone-encryption/v1` for authenticated encryption;
- `moysrv-sms/phone-lookup/v1` for blind indexes and OTP hashes.

The master secret and derived keys must never be committed or logged. The master secret is intentionally stored in the component's own database table so installation, backup and restoration do not depend on a forgotten manual server file. A database dump containing this table and the encrypted phone records also contains the key; this design prioritizes recoverability and operational simplicity over protection against full-database disclosure.

## Persistent secret and recovery

The component owns one singleton row in `#__moysrv_sms_crypto` (ID 1). Its `secret_hex` value is generated with `random_bytes(32)` during component installation and inserted with `INSERT IGNORE`, so concurrent first requests cannot replace the winning key. Updates never regenerate or overwrite an existing row. `format_version` currently must be `1`; unknown versions, malformed values and missing/unreadable tables fail closed. Do not delete this row while encrypted phone data exists. Include this table in every Joomla database backup and restore it together with the phone registry. If the database is restored without this row, existing ciphertext and keyed indexes cannot be recovered; do not generate a replacement key and pretend the old data is usable.

The SQL schema is in `sql/install.mysql.utf8.sql`. The Joomla component manifest `com_moysrv_sms.xml` applies the SQL schema. Its installer callback calls `PhoneCryptoFactory::initialize()` after installation SQL has run. The component service provider (`services/provider.php`) exposes `PhoneCrypto` through Joomla's dependency-injection container; runtime resolution calls `create()`, which only loads an existing key and fails closed if it is missing. Component updates validate the existing key and never generate or rotate it. Full component uninstall drops the crypto table together with the phone registry and other component data.

## Phone storage

Phone ciphertext uses AES-256-GCM with a fresh 96-bit nonce and 128-bit authentication tag. The serialized format is:

`v1:base64(nonce || tag || ciphertext)`

The fixed AAD value `moysrv-sms:phone:v1` binds ciphertext to this data type. Authentication failure raises an exception; callers must not interpret a failure as an empty phone number.

Phone lookup uses HMAC-SHA-256 over a domain-separated normalized number. The same number under a different master secret produces a different index.

## IP privacy

IP addresses used for abuse-control aggregation are validated and converted to keyed HMAC-SHA-256 values. Raw IP addresses must not be stored in OTP challenge rows or audit metadata unless a separately reviewed operational requirement explicitly demands short-lived retention.

## OTP

The implemented primitive accepts exactly six decimal digits and binds the HMAC to purpose and Joomla account ID. Verification uses `hash_equals`. OTP plaintext must exist only in process memory long enough to compose the outgoing SMS; never persist it or include it in logs.

`OtpChallengeService` creates account-bound `phone_verify` and `mfa` challenges, stores only the purpose/account-bound OTP HMAC, and verifies under a row lock before consuming the challenge. It uses UTC hourly/daily rate-limit buckets for phone, IP, account and global scopes; failed attempts update the challenge and persist phone/IP/account lockouts. `PhoneVerificationService` coordinates `OtpChallengeService` with `HuaweiSmsTransport`. A challenge starts as `pending`; ACCEPTED and UNKNOWN are recorded explicitly, while REJECTED and DISABLED consume the challenge. UNKNOWN is never retried automatically, but remains verifiable until expiry because the handset may have received the SMS. A challenge is not verifiable while dispatch remains pending or was rejected. Successful `phone_verify` checks the submitted number's keyed hash against the challenge and inserts its AES-GCM ciphertext into the phone registry in the same transaction that consumes the OTP. The first verified phone becomes primary; no more than five verified numbers are allowed per Joomla account. The component schema migration adds `dispatch_status` to existing challenge tables. Audit rows contain hashes and non-secret result metadata only. Standalone SMS login is excluded until a separate phone-to-account resolution flow is designed. The upstream kwtSMS OTP service remains an audit reference and is not approved unchanged for production.

## Huawei transport

The MOYSRV transport calls the pre-existing `/usr/local/bin/huawei-sms` helper using an argument vector, never a shell-concatenated command. An ambiguous timeout is reported as UNKNOWN and must not trigger an automatic retry. ACCEPTED means the helper accepted the request, not that the handset received the SMS.

## Compatibility and migration

The new `PhoneCrypto` format is versioned and intentionally does not silently decrypt legacy CBC ciphertext. A migration must identify existing data, decrypt it using the legacy implementation in a controlled offline process, re-encrypt it with v1, verify row counts and authentication, and retain a rollback backup before any production change.

## Release gate

No production installation until the following are complete:

1. Joomla 6 component and plugin manifests, services and ACL reviewed.
2. Phone registry enforcing a maximum of five independently verified numbers per account.
3. Public Joomla phone-verification form, CSRF/ACL checks, atomic OTP issue, send-result handling, verification and one-time phone-registry insertion.
4. Persistent rate limits and lockouts by phone, IP, account and global scope.
5. MFA-after-password and standalone SMS login implemented as separate flows.
6. Huawei test mode and real helper integration tests verified on a non-production environment.
7. Joomla package install/update/uninstall tested on a disposable Joomla 6.2 instance.
8. Matrix recovery integration implemented separately and restricted to trusted-device recovery/rebinding.
