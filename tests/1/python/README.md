# MOYSRV Recovery Python port

Python standard-library implementation of the Rust `recovery-protocol` and `recovery-core` crates. The Rust sources under `tests/1/crates/` remain unchanged.

Run from this directory:

```sh
python3 -m unittest -v
```

The port preserves the v1 JSON field names, uppercase account-link status values, E.164 validation, SHA-256 bearer-token lookup, grant consumption contract, operation state machine with lease/fencing attempts, and abuse-protection domain models. Storage, HTTP/service wiring, Joomla/MAS connectors and Huawei transport are intentionally outside this step.
