---
description: "How DMARCConsole configuration works: the three configuration layers, where each value lives, and how to change settings safely."
---

# Configuration

## How configuration works

DMARCConsole has exactly three layers of configuration, and knowing which
layer a value lives in tells you where to change it:

1. **Bootstrap files hold only the database credentials.** The panel
   (`admin/inc/config.php`) and the backend scripts (`config/conf.php`)
   each need the database connection before anything else can be read.
   Both files are gitignored, and both accept the credentials from the
   environment instead (`DMARC_DB_HOST`, `DMARC_DB_PORT`, `DMARC_DB_NAME`,
   `DMARC_DB_USER`, `DMARC_DB_PASS`). See
   [Installation, appendix B](installation.md#b-bootstrap-configuration-database-credentials-only).

2. **Everything else lives in the database**, in the `admin_settings`
   table (53 keys, seeded by `db/seed.sql`), and is edited in the panel
   under **System → System Settings** — a page only the super_admin role
   can open.

3. **Resolution order is environment → database → built-in default.**
   `inc/config_resolver.php` resolves every setting by looking first for
   an environment variable named `DMARC_<KEY>` (the setting key,
   uppercased — e.g. `report_retention_days` becomes
   `DMARC_REPORT_RETENTION_DAYS`), then the `admin_settings` value, then
   a built-in default. This is how a container deployment can inject
   values without touching files or the database.

Settings the resolver marks as **secret** (`smtp_password`,
`imap_password`, `turnstile_secret_key`, `recaptcha_secret_key`) are write-only in the Settings
page: the page never echoes their stored values back.

## Settings reference

Grouped exactly as the System Settings page groups them. "Seeded
default" is the value a fresh install starts with, from `db/seed.sql` —
instance-specific defaults are `example.com` placeholders you are
expected to replace.

### General Settings

| Setting | Seeded default | What it does |
| --- | --- | --- |
| `site_name` | `DMARCConsole Admin Panel` | The name of the admin panel. |
| `admin_email` | `admin@example.com` | The instance administrator's email address. |
| `dmarc_report_email` | `dmarc@example.com` | The address monitored domains send aggregate (rua) and forensic (ruf) reports to. The DNS checker validates each domain's DMARC record against this address — see [The DNS checker](#the-dns-checker). |
| `session_timeout` | `7200` | Admin session timeout, in seconds. |
| `items_per_page` | `25` | Default page size for panel lists. |
| `enable_activity_logging` | `1` | Records admin actions in the activity log. |

### Application

| Setting | Seeded default | What it does |
| --- | --- | --- |
| `app_url` | `https://example.com` | Public URL of the admin panel; used for links in emails. |
| `app_fqdn` | `example.com` | Primary domain name of this instance. |
| `app_name` | `DMARC Reporting Service` | Application name shown where the panel identifies itself. |

### Report Fetching

These settings describe the one mailbox the fetcher reads. The fetcher
runs every 30 minutes, processes **UNSEEN** messages only, and identifies
each report's domain exactly (see the exact-matching warning in
[Installation, step 9](installation.md#9-add-your-first-domain-and-publish-its-dmarc-record)).

The fields below are the IMAP source's. For the Microsoft 365 and
Gmail sources, see [Report Mailbox Sources](mailbox-sources.md).

| Setting | Seeded default | What it does |
| --- | --- | --- |
| `imap_host` | `mail.example.com` | IMAP server the report fetcher reads from. |
| `imap_encryption` | `ssl` | IMAP encryption: `ssl`, `starttls` or `none`. |
| `imap_username` | `dmarc@example.com` | Mailbox username receiving DMARC reports. |
| `imap_password` | *(empty, secret)* | Mailbox password. |
| `imap_mailbox` | `INBOX` | IMAP folder scanned for new reports. |
| `imap_name` | `dmarc@example.com` | Display label for the report mailbox in fetcher logs. |
| `imap_novalidate_cert` | `0` | Skip IMAP server certificate validation (for self-signed certs). |
| `fetcher_when_done` | `move_to:processed` | What happens to a message after successful processing: `move_to:<folder>`, `mark_seen`, or `delete` (move to the mailbox's Trash / Deleted Items folder — recoverable, never an immediate permanent delete). |
| `fetcher_when_failed` | `move_to:failed` | Same, after failed processing. This is how unprocessable reports — including reports for unmonitored domains — land in the `failed` folder instead of being lost. |

### Outgoing Mail (SMTP)

All summary and notification email is sent through this one SMTP
identity (PHPMailer).

| Setting | Seeded default | What it does |
| --- | --- | --- |
| `smtp_host` | `mail.example.com` | Outgoing SMTP server hostname. |
| `smtp_port` | `587` | Outgoing SMTP server port. |
| `smtp_encryption` | `starttls` | `starttls`, `ssl` or `none`. |
| `smtp_username` | *(empty)* | SMTP authentication username. |
| `smtp_password` | *(empty, secret)* | SMTP authentication password. |
| `smtp_from_email` | `noreply@example.com` | From address for summary and notification emails. |
| `smtp_from_name` | `DMARCConsole` | From display name for outgoing emails. |
| `smtp_reply_to` | `admin@example.com` | Reply-To address for summary emails; empty means the From address is used. Point it at a mailbox a human reads — the From address is normally a no-reply identity. |
| `smtp_novalidate_cert` | `0` | Skip SMTP server certificate validation. |

### Summary Emails

| Setting | Seeded default | What it does |
| --- | --- | --- |
| `summary_subject` | `DMARCConsole Report - {period} ({start_date} to {end_date})` | Subject template for summary emails; `{period}`, `{start_date}` and `{end_date}` are substituted per run. |
| `summary_no_reports_subject` | `DMARC Report - No Data Available for {period} ({start_date} to {end_date})` | Subject template used when a summary window contains no reports. |
| `summary_send_no_reports_notification` | `1` | Send a notification email even when a summary window has no reports. |

Who receives summaries, and for which domains, is configured separately
— see [Summary recipients and the daily watermark](#summary-recipients-and-the-daily-watermark).

### Retention, GeoIP & Debug

Database retention and mailbox retention are **two independent
policies**. Confusing them is the one configuration mistake that can
cost you history, so they are deliberately separate settings:

| Setting | Seeded default | What it does |
| --- | --- | --- |
| `report_retention_days` | `0` | Days to keep aggregate, TLS-RPT and forensic reports **in the database**. **`0` keeps all report history forever** — the default, and the recommended setting unless you have a specific reason to prune. Any positive value makes the nightly cleanup delete older reports permanently. |
| `mailbox_retention_days` | `14` | Age in days after which **processed report emails** are deleted from the report mailbox by the nightly cleanup. This only affects the mailbox copies — the parsed reports in the database are governed by `report_retention_days`, not by this. |
| `mailbox_failed_retention_days` | `0` | Age in days after which **failed report emails** are deleted from the report mailbox, when failed-folder cleanup is enabled. **`0` means "same as `mailbox_retention_days`"** — the default, preserving the single-retention behavior. Set a larger value (hosted instances use `30`) to keep failed mail longer for troubleshooting. |
| `cleaner_mailbox_failed` | `none` | Failed-folder cleanup mode: `none`, `seen` or `any`. The default `none` means the `failed` folder is **never** cleaned automatically, so failed report emails stay available for troubleshooting. |
| `geoip_download_base` | `https://github.com/P3TERX/GeoLite.mmdb/raw/download` | Base URL the GeoLite2 databases are downloaded from by `backend/update_geoip_databases.php`. |
| `debug_fetch_reports` | `1` | Verbose logging for the report fetcher. |
| `debug_summary_report` | `1` | Verbose logging for the summary generator. |
| `debug_cleanup_reports` | `1` | Verbose logging for the cleanup job. |

### Login Security (CAPTCHA)

The login form can be protected by either **Cloudflare Turnstile** or
**Google reCAPTCHA** (v2, "I'm not a robot"). Pick the provider with
`captcha_provider`; `turnstile_enabled` is the master switch for
whichever provider is selected.

| Setting | Seeded default | What it does |
| --- | --- | --- |
| `turnstile_enabled` | `1` | Require the selected CAPTCHA on the admin login form. |
| `captcha_provider` | `turnstile` | Which CAPTCHA to use: `turnstile` or `recaptcha`. |
| `turnstile_site_key` | `YOUR_TURNSTILE_SITE_KEY` | Your Turnstile widget's site key (public). |
| `turnstile_secret_key` | *(empty, secret)* | Your Turnstile widget's secret key. |
| `recaptcha_site_key` | *(empty)* | Your reCAPTCHA v2 site key (public). |
| `recaptcha_secret_key` | *(empty, secret)* | Your reCAPTCHA v2 secret key. |

The login form enforces the CAPTCHA only when **all three** conditions
hold: the setting is enabled, and the selected provider's keys are both
non-empty. Because the seed ships a placeholder Turnstile site key and
an *empty* secret, a fresh install has the CAPTCHA **inactive** until
you save real keys from your own widget — it never locks you out with
placeholder credentials. A private install can leave it off entirely;
an internet-facing panel should enable it.

Separately, the login flow locks an account after **5 failed attempts**
(the threshold is enforced in code, in `admin/inc/admin_auth.php`).

### Notifications

| Setting | Seeded default | What it does |
| --- | --- | --- |
| `global_notification_email` | `admin@example.com` | Default destination for admin notification emails. |
| `enable_email_notifications` | `1` | Master switch for email notifications of admin actions. |
| `notifications_system_errors` | `1` | Notify on system errors. |
| `notifications_security_events` | `1` | Notify on security events. |
| `notifications_daily_summaries` | `1` | Notify for daily summaries. |

### Additional seeded settings

These keys are seeded but do not appear on the System Settings form:

| Setting | Seeded default | Note |
| --- | --- | --- |
| `activity_log_retention` | `90` | Days to keep activity logs (seed description). The activity log itself is under **System → Activity Log** (super_admin only). |
| `last_daily_summary_watermark` | *(empty)* | Internal bookkeeping for the daily summary — not editable. See below. |
| `max_login_attempts`, `lockout_duration`, `auto_logout_warning`, `default_customer_status`, `require_email_verification` | various | Carried in the seed from earlier versions of the product. They have no role in the current single-admin panel — the login lockout actually enforced is the code-level threshold described under Login Security. |

## Summary recipients and the daily watermark

Summary emails are configured under **Recipients**, not in System
Settings. Each recipient has a name, an email address, a **frequency**
(daily or weekly), an enabled flag, and its **own selection of monitored
domains** — a recipient can receive summaries for every domain or only
for the subset they care about.

The two scheduled runs behave differently:

- **Daily (08:00 UTC)** is *watermark-based*. It includes every report
  **loaded since the previous daily run**, tracked by the internal
  `last_daily_summary_watermark` setting — not a fixed "last 24 hours"
  window. A report whose email arrived late, or that was reprocessed
  from the failed folder, is picked up by the next daily run exactly
  once: never skipped, never sent twice. The watermark advances only on
  a successful scheduled daily run; manual runs and other invocations
  never read or move it.
- **Weekly (Mondays, 08:00 UTC)** covers the last 7 days for recipients
  whose frequency is weekly.

## Roles and permissions

DMARCConsole has three roles. Accounts are managed by a super_admin
under **System → User Management** (create, edit, reset password, soft
delete with restore).

| Capability | super_admin | admin | reporter |
| --- | --- | --- | --- |
| Everything, including System Settings, User Management, notification settings, activity log and log files | ✔ | — | — |
| View reports, analytics, TLS-RPT and forensic viewers, CSV export | ✔ | ✔ | ✔ |
| Manage reports (mark read/unread, manual summary sends) | ✔ | ✔ | — |
| Manage domains (create / edit / delete, DNS checks) | ✔ | ✔ | — |
| Manage summary recipients | ✔ | ✔ | — |
| Dashboard | ✔ | ✔ | ✔ (login only — no other pages) |

In permission terms (from `adminRolePermissions()` in
`admin/inc/admin_auth.php`): super_admin holds `*`; admin holds
`view_reports`, `manage_reports`, `manage_domains`, `create_domains`,
`edit_domains`, `delete_domains`, `manage_recipients`,
`create_recipients`, `edit_recipients`, `delete_recipients`; reporter
holds `view_reports` only. The system-tier pages hang off permissions
no role below super_admin holds, which is why an admin never sees the
System menu.

Sessions are revalidated against the account on every request, so role
changes, deactivation and soft deletion take effect immediately — there
is no "wait for the session to expire".

## MFA

Multi-factor authentication is TOTP (via RobThree TwoFactorAuth), with
the issuer label `DMARCConsole` and standard 6-digit / 30-second codes
— any authenticator app works.

- **Enrolment** is self-service under **Profile**: scan the QR code
  (rendered in the browser, never sent to a third-party QR service),
  confirm a code, and MFA is on. Enrolment generates **10 single-use
  backup codes**; store them somewhere safe — each one can replace the
  TOTP prompt exactly once.
- **Signing in** is CAPTCHA (if active) → password → TOTP, with a
  "use a backup code instead" alternative at the TOTP step.
- **Disabling** MFA is also done from Profile, and requires being
  signed in.

!!! warning "Recovery reality"
    User Management lets a super_admin reset another account's
    **password**, but there is **no in-panel MFA reset**. If an admin
    loses their authenticator *and* all backup codes, the only recovery
    is direct database access: clear `mfa_secret`, set `mfa_enabled = 0`
    and clear `mfa_backup_codes` on their `admin_users` row, after which
    they can sign in with their password and re-enrol. Guard the
    super_admin account's backup codes accordingly.

## Password reset and account recovery

The sign-in page's **Forgot your password?** link emails a
single-use reset link (one-hour expiry) to the address on file,
provided outbound mail and `app_url` are configured with real values
— see [Password Reset and Account Recovery](password-reset.md) for
the requirements and the security properties (enumeration-safe
responses, rate limiting, other sessions signed out on reset). When
mail is not configured, that page says so and points at the
command-line emergency reset, `backend/reset_admin_password.php`,
which sets a named account's password from the host/container shell
and forces a change at next sign-in. A password reset never changes
MFA enrolment.

## The DNS checker

**Domains → DNS Check** validates a monitored domain's published DMARC
record against your configured `dmarc_report_email`: the record's `rua`
(and `ruf`, if present) must point at that address, or the reports will
go somewhere the fetcher isn't reading. It is the fastest way to confirm
a new domain is wired up correctly — and remember that matching is by
exact domain: a subdomain needs its own monitored-domain entry and its
own passing check.
