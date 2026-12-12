# Security policy

## Supported versions

| Version | Supported |
|---|---|
| The latest beta (`0.x`) | Yes |
| `1.x`, once `v1.0.0` is released | Yes, the latest minor |
| Anything older | No |

During the betas, fixes ship as a patch release of the latest beta only. Upgrade to it to receive them.

## Reporting a vulnerability

Report it privately through GitHub's private vulnerability reporting: open the repository's
**Security** tab and choose **Report a vulnerability**. Do not open a public issue, pull request or
discussion for it.

Include what you can of:

- the affected version or commit;
- what an attacker, or a bug, can make the package do, such as recording money twice, losing a
  refusal, or posting an unbalanced entry;
- the smallest reproduction you have, ideally a failing test.

## What to expect

- An acknowledgement within **5 working days**.
- An assessment, and a plan or a reason for declining, within **14 days** of the acknowledgement.
- A fixed release as soon as the fix passes the full quality gate, with a GitHub security advisory
  that credits you unless you ask not to be named.

This is a single-maintainer project, so these are targets, not a contractual service level.

## Scope

The package makes money decisions but performs no I/O: no HTTP, database or queue. Issues in the
ports you implement (gateway adapters, event stores, saga state stores) belong to your code, though a
report that the core makes such an adapter easy to get wrong in a dangerous way is welcome.
