# Security Policy

## Supported versions

noerd/framework is in its `0.x` series. Security fixes are made on the latest minor release only;
update to it before reporting.

| Version | Supported |
|---------|-----------|
| latest `0.x` | yes |
| older | no |

## Reporting a vulnerability

Please do **not** open a public issue for a security problem. Report it privately through
GitHub: open the repository's **Security** tab and choose **Report a vulnerability**. The report
stays visible to the maintainers only.

Include what you can of:

- the affected version (the `composer show noerd/framework` line),
- the channel it concerns (a screen, the REST API, MCP) and the steps to reproduce it,
- what an attacker gains (another tenant's data, a permission they lack, a session of another
  person, …).

You get an answer within a week. Once a fix is released, the advisory is published with credit
to the reporter, unless you ask not to be named.

## Scope

In scope: this package — the resource gateway and its channels, tenancy, authentication,
permissions, frames and the install/update commands. A problem in a module or in the frontend
package belongs to that package's repository; when you are unsure, report it here.
