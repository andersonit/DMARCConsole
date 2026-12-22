---
description: "DMARCConsole documentation: install, configure, and use the free, self-hosted DMARC reporting console for aggregate, forensic, and TLS-RPT reports."
---

# DMARCConsole Documentation

**DMARCConsole** is a free, self-hosted, single-admin reporting console for
DMARC. It collects the reports that receiving mail servers send about your
domains — **aggregate** (rua), **forensic** (ruf) and **SMTP TLS** (TLS-RPT)
reports — parses them from a mailbox you control, and turns them into
dashboards, analytics and plain-language answers about who is sending mail
as your domains and whether that mail authenticates.

Everything runs on your own server, in one PHP application with one
database: a web panel for you, and a small set of background scripts that
fetch reports from the mailbox, send summary emails, and keep the mailbox
tidy.

Highlights:

- All three report types in one interface — aggregate, forensic and TLS-RPT.
- Sender identification for every report: GeoIP country/city and ASN /
  organization for each sending IP, with a plain-language diagnosis of
  each authentication failure.
- Summary emails (daily and weekly) to recipients you configure, each
  recipient with its own selection of monitored domains.
- A DNS checker that validates each monitored domain's DMARC record
  against the reporting address you configured.
- Login security: TOTP multi-factor authentication with single-use backup
  codes, optional Cloudflare Turnstile on the login form, and password
  reset by emailed link or from the command line.
- A three-role admin model (super_admin / admin / reporter) for giving
  others anything from full control to read-only report access.
- Retention you control: report history in the database can be kept
  forever (the default), independently of how long processed report
  emails are kept in the mailbox.

DMARCConsole is free software, licensed under the **GNU Affero General
Public License v3.0** (AGPLv3).

## How these docs are organized

- **[Installation](installation.md)** — requirements and the complete
  install procedure, from a fresh checkout to your first report.
- **[Configuration](configuration.md)** — how configuration works (what
  lives in files, what lives in the database), the full System Settings
  reference, roles and permissions, MFA, and summary recipients.
- **[User Guide](user-guide.md)** — a tour of every screen in the panel.
- **[DNS Setup Guides](dns-guides.md)** — the recommended DNS records for each
  report type, and the monitoring → quarantine → reject policy journey.
- **[Interpreting Reports](interpreting-reports.md)** — what each report
  finding means and what to do about it, including
  [how to read an aggregate report](how-to-read-a-dmarc-aggregate-report.md)
  and [SPF/DKIM alignment troubleshooting](spf-dkim-alignment-troubleshooting.md).
- **[Password Reset and Account Recovery](password-reset.md)** — the
  emailed reset link, and the command-line emergency reset for when
  mail is not configured or you are locked out.
- **[Upgrading](upgrading.md)** — applying release-to-release database
  migrations.
- **[Docker Installation](docker.md)** — running DMARCConsole in a
  container against your existing database and mail servers.

The documentation is versioned with the code in the
[DMARCConsole repository](https://github.com/andersonit/DMARCConsole);
what you are reading corresponds to the state of the product in that
repository.
