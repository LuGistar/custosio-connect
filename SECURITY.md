# Security Policy

This policy covers **Custosio Connect**, the extension installed on your Joomla site. The central application Custosio has its
own policy in its repository.

This is an independent open-source fork, maintained by volunteers. It is not affiliated with, endorsed by or supported
by Akeeba Ltd. **Do not report problems in this fork to Akeeba Ltd or to the original authors.**

## Supported versions

From the first public release on:

| Version | Security fixes |
|---|---|
| Latest release of this fork | yes |
| Latest beta or release candidate, while no newer stable release exists | yes |
| Older releases of this fork | no, please update |
| Akeeba Panopticon Connector 1.2.2 and earlier (original project) | no. Upgrade to this fork. The original project is discontinued |

A fix is delivered as a new release. We do not patch older releases. Only the combinations named as tested in the
release notes are supported.

## Reporting a vulnerability

**Do not open a public issue, pull request or discussion for a security problem.**

1. Preferred: GitHub Security Advisories (private vulnerability reporting): <https://github.com/LuGistar/custosio-connect/security/advisories/new>
2. Also possible: send an email to security@luluksa.de

Please include:

* the affected component and version
* what an attacker can do, and which access they need for it
* steps to reproduce, or a proof of concept
* whether and how you would like to be credited

Use only test systems that are your own. Do not include real passwords, API tokens or data of other people.

## What happens next

The times are targets of a small volunteer project. They are not guarantees.

| Step | Target (calendar days) |
|---|---|
| We confirm that we received the report | 7 |
| First assessment and severity | 14 |
| Fix, critical and high severity | 30 |
| Fix, medium and low severity | 90 |

If you hear nothing within 14 days, please send the report again and use the other channel.

## Confidentiality and disclosure

* A report is visible only to the maintainers and the people they ask for help with the fix.
* We publish details after a corrected release is available, normally in a GitHub security advisory.
* Please keep the details private until the fix is released, and give users 14 more days to update. If we cannot fix a
  problem within 90 days, we will agree on a date with you.
* We credit reporters who want to be credited.

There is no bug bounty.
