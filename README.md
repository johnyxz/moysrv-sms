# MOYSRV SMS

**Status: WIP — architecture and implementation in progress. Not an installable release.**

MOYSRV SMS is an open-source Joomla SMS integration intended to use a locally controlled Huawei HiLink modem instead of a commercial SMS gateway API.

The project starts from the GPL-licensed kwtSMS for Joomla codebase. Original copyright and license notices will be retained in files derived from upstream; MOYSRV changes will be identified separately.

## Goals

- Native Joomla component and plugins, compatible with the MOYSRV Joomla 6 deployment.
- Huawei HiLink transport through the existing host helper at `/usr/local/bin/huawei-sms`.
- Preserve Joomla username/password authentication.
- Keep SMS two-factor authentication after password authentication separate from standalone SMS login.
- Add an independently designed standalone phone-number + one-time-code login flow.
- Support up to five independently verified phone numbers per Joomla account, with one primary number.
- Apply abuse controls across phone number, IP address, account and site, with persistent lockouts and audit history.
- Keep SMS delivery failures from breaking unrelated Joomla operations.
- Provide safe test mode and privacy-conscious logs.

## Current state

This repository is being initialized. No installable package is published yet. Do not install this repository on a production Joomla site.

See [Architecture](docs/ARCHITECTURE.md), [Roadmap](docs/ROADMAP.md), and [Security](SECURITY.md).

## Transport contract

The Joomla extension calls the existing host helper using an argument array (never shell-concatenated input):

```text
/usr/local/bin/huawei-sms +79991234567 "message text"
```

The helper is expected to be root-owned and executable by the configured service context. The extension must not replace, rewrite, chmod, or chown the helper. A successful helper exit means the modem accepted the request; it is not proof of handset delivery. Ambiguous failures must not trigger automatic retries.

## License and attribution

GPL-2.0-or-later. This project is derived from kwtSMS for Joomla; upstream notices and attribution remain with the original work. MOYSRV modifications are marked separately. See [NOTICE.md](NOTICE.md).
