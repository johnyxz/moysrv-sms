# MOYSRV Account Recovery — Python implementation

The target implementation is Python 3.12+. Domain and protocol logic use the
standard library; PostgreSQL persistence uses the pinned psycopg 3 driver in
`requirements.txt`.

The package contains:
- versioned JSON protocol models and validation;
- recovery grants and bearer-token hashing;
- recovery operation state machine with leases, retries and stale-worker fencing;
- abuse-protection domain models;
- asynchronous coordinator interfaces for policy and provisioning;
- an async PostgreSQL adapter for grant issuance, atomic grant claim + operation
  creation, lease acquisition, fenced completion/retry/failure and expiry sweeping;
- a PostgreSQL-backed abuse policy with durable event windows, explicit lock
  creation/release and per-subject transaction serialization;
- an HMAC-SHA256 fingerprint keyring for IP, E.164 phone and OIDC account
  subjects, with explicit key versions and rotation support. Use `ip_subjects()`,
  `phone_subjects()` and `account_subjects()` so old and active key versions
  are presented together; retain old keys while their locks/events remain relevant.
- a persistent recovery coordinator that evaluates abuse observations, atomically
  claims grants with operation creation, acquires a fenced provisioning lease,
  and persists retryable/failed/completed outcomes. Its authenticated internal
  `resume(operation_id, requester)` path reloads the grant and retries using a
  new fenced lease without requiring the original bearer token;
- shared JSON fixtures and Python scenario tests.

Install dependencies and run tests from this directory:

```sh
python3 -m pip install -r requirements.txt
python3 -m unittest -v
```

`PostgresRecoveryStore.verify_schema()` is read-only. The adapter does not
create tables or run migrations. Review and apply numbered SQL migrations
separately before enabling the adapters against a database. Migration 0004 adds
privacy-preserving abuse events and locks; it stores only 32-byte keyed
fingerprints plus their key version, never raw IPs, phone numbers or account IDs.

The existing Rust source remains untouched and is not part of the Python
build or test pipeline.

Not implemented yet: HTTP/service endpoints, Joomla/MAS integration, production
Huawei SMS dispatch wiring. Abuse thresholds remain application configuration;
the adapter does not invent default limits or automatically create locks when a
limit is exceeded. A configured limit returns REQUIRE_ADDITIONAL_VERIFICATION;
an active explicit lock returns DENY. `PersistentRecoveryCoordinator` is the workflow path for durable deployments;
it requires the caller to supply keyed IP/phone/account fingerprints from `AbuseFingerprintKeyring` in
`RecoveryRequester.abuse_subjects`. Use the `*_subjects()` methods, not the
single-active-version convenience methods, during key rotation. Retain prior
keys while their locks/events remain relevant. The keyring uses HMAC-SHA256
with a minimum 32-byte server secret; raw identifiers are not persisted. The legacy `RecoveryCoordinator` remains for compatibility
with the original grant-only protocol. The resume method must be exposed only through a trusted internal worker/queue;
operation IDs must not be accepted as unauthenticated public retry credentials.


Runtime configuration helpers are available in `moysrv_recovery.configuration`:
- `parse_abuse_limits()` accepts an explicit JSON array of rules. Each rule
  names an action, subject kind, maximum attempts and whole-second rolling
  window. An empty array means no rolling thresholds; there are no implicit
  defaults. Duplicate action/subject pairs and unknown fields are rejected.
- `load_abuse_limits(path)` reads that non-secret configuration.
- `parse_fingerprint_keyring()` parses versioned HMAC key material, while
  `load_fingerprint_keyring(path)` reads it only from a regular, root-owned,
  non-group/world-writable file without following symlinks. The key file format
  is JSON: `{"active_version":2,"keys":{"1":"<64+ hex chars>","2":"<64+ hex chars>"}}`.
  Keep prior key versions until every event and lock that references them has
  expired or been deliberately retired. The service account needs read access;
  a root-owned 0640 file with a dedicated service group is suitable; world permissions must be zero.
- Do not commit real keys or put them in environment variables, logs, or
  application source. Generate and install production keys separately during
  deployment; this repository contains no secret material.


The Joomla HMAC signer uses the same canonical message agreed for
`RecoveryMachineAuth`: uppercase ASCII method, exact request URI, Unix
timestamp, 64-character hexadecimal nonce, and lowercase SHA-256 hex of the
raw request body, joined with LF characters; the HMAC-SHA256 result is lowercase
hex. It emits the four `X-MOYSRV-*` authentication headers. PHP's verifier
enforces a 60-second timestamp window and persists nonce hashes to reject
replays. The Python signer now rejects non-ASCII methods before uppercasing,
matching the PHP/Rust ASCII behavior. Its deterministic signature vector is
covered by the Python test suite. Final byte-for-byte server verification still
requires running that vector through the deployed PHP service source.


The production `JoomlaHmacConfig.load()` path additionally requires a regular
root-owned config file with no world permissions and no group write/execute;
`root:dedicated-service-group 0640` is suitable. `from_file()` remains a
parser/testing entry point and does not replace the production permission check.


Use `requester_abuse_subjects(keyring, ip, phone_e164, identity_provider,
subject_id)` when constructing a `RecoveryRequester`. It expands IP, E.164
phone and case-sensitive OIDC account fingerprints across every retained key
version, preventing callers from accidentally supplying only the active version.
The raw identifiers are inputs to HMAC only; the returned objects contain
fingerprint digests and key versions.


The Joomla verifier source was checked against the Python signer contract:
- key IDs are ASCII `[A-Za-z0-9_-]`, 1–32 characters;
- the secret is hexadecimal and decodes to at least 32 bytes (not necessarily
  exactly 32);
- timestamp is 10–12 decimal digits;
- nonce is exactly 64 hexadecimal characters. Joomla lowercases it before
  signature verification and nonce hashing, so Python normalizes uppercase
  input to lowercase before canonicalization;
- method is uppercased, URI is signed exactly as received, and the raw body is
  bound through its lowercase SHA-256 digest;
- the signature is lowercase HMAC-SHA256 hex and the four header names match
  the PHP verifier.

The PHP side loads a PHP-returned array from
`/etc/moysrv-account-recovery/joomla-hmac.php`. Python deliberately uses a
separate plain key/value file at
`/etc/moysrv-account-recovery/joomla-hmac.conf`; these are two representations
of the same `key_id` and `secret_hex`, not interchangeable file formats.
Both files must be provisioned from the same secret during deployment. Do not
point Python at the PHP file or attempt to parse/execute PHP from Python.
