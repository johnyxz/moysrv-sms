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
