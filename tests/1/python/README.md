# MOYSRV Account Recovery — Python implementation

The target implementation is Python 3.12 using only the standard library.

The package currently contains:
- versioned JSON protocol models and validation;
- recovery grants and bearer-token hashing;
- recovery operation state machine with leases, retries and stale-worker fencing;
- abuse-protection domain models;
- asynchronous coordinator interfaces for storage, policy and provisioning;
- shared JSON fixtures and Python-only scenario tests.

Run from this directory:

```sh
python3 -m unittest -v
```

The Python package is the implementation being developed. The existing Rust code is not part of the Python test or build pipeline.

Not implemented yet: persistent storage adapters, HTTP/service endpoints, Joomla/MAS integration and production Huawei SMS dispatch wiring.
