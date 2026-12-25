# MOYSRV SMS

**Status: WIP — active development. Version 0.2.0 adds a Joomla administrator dashboard with environment/Huawei-helper diagnostics and a read-only decrypted phone registry; SMS sending and login integration are not enabled.**

Open-source Joomla SMS integration using a locally controlled Huawei HiLink modem instead of a commercial SMS gateway API.

This project is being developed for MOYSRV and other Joomla administrators with compatible Huawei HiLink SMS hardware.

## Current repository contents

- Huawei helper transport adapter with argument-array process invocation, E.164 normalization, test mode and explicit accepted/rejected/unknown outcomes.
- Initial transactional OTP challenge service for account-bound phone verification and post-password MFA, with single-use verification, persistent rate-limit buckets, lockouts and audit metadata. SMS dispatch and the standalone SMS-login flow are not yet integrated.
- Initial MySQL schema for verified phone registry, OTP challenges, persistent rate limits, audit events and the component-owned SMS crypto secret.
- Joomla database-backed `PhoneCryptoFactory`: initializes one 32-byte master secret during component installation and never overwrites an existing key.
- Joomla component manifest, installer lifecycle and DI service provider for `PhoneCrypto`.
- Administrator dashboard for PHP/OpenSSL/proc_open, Huawei helper presence/permissions, SMS database tables, crypto-key metadata and a read-only phone registry. It never displays the secret or sends a test SMS.
- Architecture, database, security and implementation roadmap documentation.
- PHP syntax/test workflow for GitHub Actions.

This is still a development repository: the Joomla manifest and crypto installer/DI wiring are now present, but the administrator interface, login integration, full package assembly and production-ready MFA plugin are not complete. Do not install it on a production site.

## Core goals

- Joomla 6-compatible package and administrator component.
- Existing host helper `/usr/local/bin/huawei-sms` as the only SMS transport boundary.
- Preserve normal Joomla username/password authentication.
- Keep SMS MFA after password authentication separate from standalone SMS login.
- Add a standalone phone-number + one-time-code login flow without weakening the normal login.
- Support up to five independently verified phone numbers per Joomla account, with one primary number.
- Enforce limits across phone, IP, account and global site budgets, with persistent lockouts and audit history.
- Keep SMS delivery failures from breaking unrelated Joomla operations.

## Huawei helper contract

The adapter invokes the pre-existing helper as an argument array, never as a shell-concatenated command:

```text
/usr/local/bin/huawei-sms +79991234567 "message text"
```

The extension must not replace, rewrite, chmod or chown the helper. A successful helper exit means the modem accepted the request; it does not prove handset delivery. An ambiguous timeout is classified as unknown and is never automatically retried.

## Development checks

```sh
php -l src/Transport/HuaweiSmsResult.php
php -l src/Transport/HuaweiSmsTransport.php
php tests/run.php
```

## License and attribution

GPL-2.0-or-later. The intended upstream starting point is kwtSMS for Joomla by kwtSMS / BoxLink Center. Original copyright and license notices must be retained in any files actually derived from upstream. MOYSRV-authored code is marked separately. See [NOTICE.md](NOTICE.md).
