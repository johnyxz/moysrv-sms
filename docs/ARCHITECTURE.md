# Architecture (draft)

## Joomla layer

The extension is planned as a Joomla package containing:
- `com_moysrv_sms`: administration, phone enrollment/verification, logs, abuse review and configuration.
- `plg_system_moysrv_sms`: shared runtime hooks and narrowly scoped integration glue.
- `plg_multifactorauth_moysrv_sms`: Joomla-native second factor after the user's normal password authentication.

Standalone SMS login is a separate authentication flow and must not be implemented by weakening or replacing Joomla's existing password authentication or MFA plugin.

## Huawei transport boundary

The Joomla code calls only the pre-existing host helper `/usr/local/bin/huawei-sms` using an argument-vector process invocation. It does not construct a shell command, call the modem's web interface directly, or manage helper ownership/permissions.

Transport outcomes are classified as:
- accepted: helper exits successfully; modem accepted the request, delivery is not guaranteed;
- rejected: helper returns a definite failure;
- unknown: timeout, process interruption or ambiguous result. Unknown outcomes are never retried automatically.

## Phone ownership

A number becomes eligible for login/MFA only after a challenge has been verified. A legacy Joomla profile/custom-field phone value is not proof of ownership.

The target account limit is five independently verified numbers. Store normalized number encrypted at rest and a keyed lookup hash for uniqueness/search. Keep verification and primary-number state per number. Enforce the limit transactionally on the server, not only in UI.

## OTP lifecycle

OTP values are generated cryptographically, shown to the user only through the SMS channel, and stored as a keyed hash. Challenges have a short expiry, bounded attempts, one-time consumption, resend cooldown and persistent rate limits. Verification and consumption must be atomic.

## Abuse controls

Rate limits are independently enforced by phone hash, source IP, Joomla account and global site budget. Lockouts and audit events are persistent. Logs must not store plaintext OTP values or full phone numbers.

## Matrix/MAS boundary

Matrix recovery is a later, separate integration. SMS is for emergency recovery/re-binding when no already-authorized device is available. It is not mandatory MFA for ordinary Matrix login. Existing device-to-device confirmation remains the preferred path.
