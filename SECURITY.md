# Security policy

This project is under active development. Do not deploy it on a production site until a tested release is published.

## Reporting

Please report suspected vulnerabilities privately to the MOYSRV project maintainer rather than posting exploit details in public issues. Include the affected version/commit, impact and reproducible steps where safe.

## Security requirements

- Never invoke the SMS helper through a shell-concatenated command.
- Never store plaintext OTPs.
- Never treat an unverified profile phone field as verified ownership.
- Enforce rate limits and account phone-count limits server-side and transactionally.
- Do not log OTPs or full phone numbers.
- Do not automatically retry ambiguous SMS delivery outcomes.
- Preserve Joomla's existing password login and native MFA behavior.
