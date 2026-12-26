# MOYSRV SMS

**Status: WIP — active development. Version 0.5.9 updates the SMS verification message wording. The Joomla package containing the SMS component and a user plugin that embeds phone verification into the standard existing-user profile form. Normal Joomla password login is unchanged; SMS login and password MFA are not enabled.**

Open-source Joomla SMS integration using a locally controlled Huawei HiLink modem instead of a commercial SMS gateway API.

This project is being developed for MOYSRV and other Joomla administrators with compatible Huawei HiLink SMS hardware.

## Current repository contents

- Huawei helper transport adapter with argument-array process invocation, E.164 normalization, test mode and explicit accepted/rejected/unknown outcomes.
- Transactional OTP challenge service with single-use verification, persistent rate-limit buckets, lockouts and audit metadata.
- `PhoneVerificationService` coordinates OTP creation, Huawei helper invocation and ACCEPTED/REJECTED/UNKNOWN dispatch outcomes. REJECTED/DISABLED challenges are consumed; UNKNOWN is not automatically retried and remains verifiable if the handset received the code.
- Successful phone verification and encrypted phone-registry insertion occur in one database transaction. A maximum of five verified phone numbers per Joomla account is enforced; the first verified number becomes primary.
- Initial MySQL schema for verified phone registry, OTP challenges, persistent rate limits, audit events and the component-owned SMS crypto secret.
- Joomla database-backed `PhoneCryptoFactory`: initializes one 32-byte master secret during component installation and never overwrites an existing key.
- Joomla user-profile plugin replaces the legacy Joomla custom field `phone` in the existing-user profile form (hiding it without deleting stored data) with an inline verified-phone manager. It lists verified numbers, requests an OTP for an additional number, confirms the OTP from the same profile form, allows changing the primary number, and prevents deleting the last verified number. Removing the primary number automatically promotes another verified number. The Joomla profile save carries the existing CSRF token; the account ID is taken from the authenticated identity and the pending challenge is bound to the Joomla session and account. A maximum of five verified numbers is enforced by the existing transactional service.
- Joomla component manifest, installer lifecycle and DI service provider for crypto, OTP challenge, Huawei transport and phone verification services. The unified `pkg_moysrv_sms` installer contains both the component and the user-profile plugin.
- Administrator dashboard for PHP/OpenSSL/proc_open, Huawei helper presence/permissions, SMS database tables, crypto-key metadata and a read-only phone registry. It never displays the secret or sends a test SMS.
- Architecture, database, security and implementation roadmap documentation.
- PHP syntax/test workflow for GitHub Actions.

This is still a development repository. The settings UI, MFA plugin, standalone SMS login and production acceptance tests are not complete. The profile plugin and unified package are implemented but still require runtime verification on the target Joomla 6 installation and a real Huawei modem test. Do not enable this on a production site.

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


## SMS message wording observation

During testing with the MOYSRV Huawei HiLink setup and the test recipient, messages containing the phrase "Код подтверждения MOYSRV" were accepted by the modem but were not observed as delivered. Messages beginning with "Проверочный код MOYSRV" were delivered in the same test context. This is a limited operational observation, not proof of a specific carrier filtering rule or a universal delivery guarantee. The wording change does not alter OTP generation, validation, the five-minute expiry, rate limits, cryptography, or Huawei transport behavior.
