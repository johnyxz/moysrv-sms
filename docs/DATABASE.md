# Database model (draft)

The install SQL creates four InnoDB tables:

- `#__moysrv_sms_phones`: encrypted phone value, keyed lookup hash, per-user verification and primary state.
- `#__moysrv_sms_challenges`: OTP challenge hash, purpose, expiry, attempt count, one-time consumption and temporary lock.
- `#__moysrv_sms_rate_limits`: persistent counters and block deadlines by scope (phone, IP, account or global).
- `#__moysrv_sms_audit`: privacy-safe event history.

## Required application invariants

The schema alone does not enforce the five-number limit. The phone enrollment service must lock the Joomla user row (or a dedicated per-user lock row) and count verified plus pending registrations in one transaction before creating another number. The unique phone hash prevents the same normalized number being bound to two accounts.

Phone encryption must use authenticated encryption (AES-256-GCM or libsodium secretbox) with a key stored outside the database. Lookup hashes must use HMAC-SHA-256 with a separate secret key; plain SHA-256 is not sufficient because phone numbers have a small searchable space.

OTP verification must lock the challenge row, check expiry/consumption/attempts, compare hashes in constant time, and set `consumed_at` in the same transaction. Rate counters and audit writes must be transactionally consistent with challenge creation and verification.

The application must never log raw OTP values or full phone numbers. Retention cleanup must preserve security-relevant lockouts and audit records according to configured policy.
