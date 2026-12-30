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
- an async PostgreSQL adapter for atomic grant claim + operation creation,
  lease acquisition, fenced completion/retry/failure and expiry sweeping;
- shared JSON fixtures and Python scenario tests.

Install dependencies and run tests from this directory:

```sh
python3 -m pip install -r requirements.txt
python3 -m unittest -v
```

`PostgresRecoveryStore.verify_schema()` is read-only. The adapter does not
create tables or run migrations. Review and apply numbered SQL migrations
separately before enabling the adapter against a database.

The existing Rust source remains untouched and is not part of the Python
build or test pipeline.

Not implemented yet: HTTP/service endpoints, Joomla/MAS integration, durable
abuse-policy storage and production Huawei SMS dispatch wiring. The existing
`RecoveryCoordinator` still uses the grant-only protocol; production flow
must be switched to the transactional `claim()` path before activation.
