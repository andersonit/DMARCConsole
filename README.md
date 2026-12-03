# DMARCConsole

Free, self-hosted, single-admin DMARC reporting: aggregate (rua), forensic (ruf), and TLS-RPT report collection, parsing, and analysis for your own domains, running entirely on your own server.

DMARCConsole polls a report mailbox over IMAP, parses the XML and JSON reports receivers send, and presents them in a web panel built for one administrator — no multi-tenant accounts, no cloud service, no data leaving your infrastructure.

## Features

- **All three report types** — DMARC aggregate reports, DMARC forensic (failure) reports, and SMTP TLS-RPT reports, each with list and detail views.
- **Dashboard and analytics** — report trends, policy distribution, top domains and reporting organizations, failure-rate highlighting.
- **Sender identification** — per-sender rollups with GeoIP (GeoLite2) location and ASN data, plus a plain-language diagnosis of why each failing stream failed (SPF/DKIM alignment, forwarding, mailing lists, and so on).
- **Summary emails** — daily and weekly digests on a watermark schedule (everything since the previous summary, regardless of when reports arrived), with per-recipient domain selection so each recipient only gets the domains they care about.
- **DMARC DNS checker** — validates a domain's DMARC record (rua/ruf membership, policy, alignment tags) and recommends a corrected record that preserves existing tags.
- **Login security** — TOTP MFA with single-use backup codes, and Cloudflare Turnstile on the login form.
- **Three-role admin model** — Super Admin, Admin, and Reporter (read-only), with sessions revalidated against the database on every request.
- **Configurable retention** — 365 days by default, set in the panel's Settings, where nearly all instance configuration now lives (environment variables can override).

## License

DMARCConsole is free software, licensed under the **GNU Affero General Public License v3.0** (AGPLv3) — see the [LICENSE](LICENSE) file. You can run, study, modify, and share it; if you run a modified version as a network service, you must offer its source to its users.

## Installation

Installation documentation will be published with the first release. The codebase expects PHP 8.x with MariaDB/MySQL, an IMAP mailbox that receives your domains' DMARC reports, and cron entries for the report fetcher, summary sender, cleanup, and GeoIP updater (see `backend/cron_examples.txt`).

## Credits

Created and maintained by Colin Anderson (Neowyze Technologies).
