---
description: "A screen-by-screen tour of the DMARCConsole panel: dashboards, report detail views, analytics, and settings, with screenshots from a running install."
---

# User Guide

A tour of the DMARCConsole panel, screen by screen. Every screenshot
below comes from a running installation loaded with sample data — the
domains are the reserved `example.com` family, so what you see is the
real interface with fictional reports.

## Dashboard

The home screen answers "is anything wrong?" at a glance.

![Dashboard](images/dashboard.png)

- The four tiles count your monitored domains, how many are protected
  (a DMARC policy stronger than monitoring), your summary recipients,
  and the reports received in the last 30 days.
- **Recent Reports** lists the newest reports across all domains,
  newest first, with the reporting organization, the period covered,
  the message count, and a verdict badge — *All passing* or the number
  failing. Click any row to open the full report.
- **Quick Actions** jumps to adding a domain, the reports list, or
  Settings. **Admin Activity** shows the latest sign-ins and changes
  on the instance.
- **System Health Status** and **System Information** at the bottom
  report database connectivity, the report fetcher's status, disk
  space, and version details — the first place to look if reports stop
  arriving.

## Domains

**Domains** is where monitored domains live. A domain must be listed
here — spelled exactly — before DMARCConsole will accept reports for
it: reports for subdomains are *not* covered by the parent domain's
entry, so add every subdomain that sends mail as its own entry.

![Domains list](images/domains.png)

Each row shows the live DNS status per record type — SPF, DKIM,
DMARC, TLS-RPT, MTA-STS — as Pass / Fail pills (grey *Not checked*
until the first check runs). The row actions open the domain's reports
or its full DNS check; the bulk actions above the table run a DNS
check across selected domains or delete them.

**Add Domain** asks only for the domain name. The DNS check runs
automatically the moment the domain is added, so its status pills are
real from the first page load.

![Add Domain](images/add-domain.png)

The **DNS Check** page (covered in depth in the
[DNS Setup Guides](dns-guides.md#verifying-with-the-built-in-checker))
compares every expected record against live DNS and shows the record
it recommends when one is missing or wrong, with a copy button.

## Reports

### DMARC Reports

The aggregate report list: one row per report received, filterable by
domain, date range, and read state, with a failures-only toggle that
hides clean reports when you're hunting problems.

![DMARC reports list](images/reports.png)

Opening a report shows who sent it, the period it covers, the policy
the receiver applied, and a record-by-record breakdown — see
[Interpreting Reports](interpreting-reports.md) for how to read it.

### Analytics

Trends over 7, 30, or 90 days: message volume, pass/failure rates,
policy distribution, the top sending sources, and the reporting
organizations. Analytics is where you confirm a change worked — a new
sender authorized on Monday should show as aligned by Wednesday.

![Analytics](images/analytics.png)

### Summary Reports

Summary emails go out on schedule (daily and weekly, configured in
[Configuration](configuration.md)), but you can also send one manually
for any period — to everyone, or to a chosen subset. Check the
recipients and domains you want; the frequency presets (All / Daily
only / Weekly only) set the recipient checkmarks in one click. A
recipient only ever receives domains they are subscribed to — the
domain checkmarks narrow that set further for this one send.

![Summary Reports](images/summary.png)

The rail on the right lists recent sends. If nobody received anything,
check the recipient is enabled and verified on the Recipients page.

The email itself carries the period's totals for each domain and a
per-sender breakdown, with the same plain-language diagnoses as the
panel:

![Daily summary email](images/summary-email.png)

### TLS Reports and Forensic Reports

**TLS Reports** lists the SMTP TLS reports (TLS-RPT) from receiving
servers — successful and failed TLS deliveries to your domains, with
the policy that applied and the failure detail. **Forensic Reports**
lists the per-message failure samples sent when you publish `ruf` in
your DMARC record: individual failing messages with their headers and
authentication results. Both are covered in
[Interpreting Reports](interpreting-reports.md).

## Recipients

Recipients are the people who receive summary emails. Each recipient
has an email address, a frequency (daily or weekly), and a
subscription: the set of domains their summaries cover.

![Recipients](images/recipients.png)

This per-recipient subscription is how one installation serves several
audiences — a consultant can monitor client domains and send each
client only their own domains' summaries, with no client logins
needed. A recipient must be **enabled** and **verified** before the
scheduler will send to them.

## Notifications

The bell in the top bar collects in-panel notifications — new failing
sources, report milestones, and system events — with a per-type
history under **System → Notifications**. Which events also send email
is configured in Settings; the notification *content* settings are
covered in [Configuration](configuration.md).

## System

### Settings

Every instance setting lives here, grouped by area: general (site
name, logo, public URL), the report mailbox (IMAP, Microsoft 365, or Gmail), outgoing mail
(SMTP), summary scheduling, retention, login security (Cloudflare
Turnstile), and white-label branding. The
[Configuration](configuration.md) reference documents each setting,
its default, and how environment variables override it. The
**API Tokens** card at the bottom (super administrators only) manages
access to the [API](api.md).

![Settings](images/settings.png)

### User Management

Panel accounts and their roles — **Super Admin** (everything,
including system pages), **Admin** (day-to-day management), and
**Reporter** (read-only report access). Accounts can be disabled, and
deleting one is a soft delete: the username and email are tombstoned
so they can't be re-registered by someone else, and the account can
be restored from the same page.

![User Management](images/users.png)

### Activity Log and Logs

**Activity Log** records who did what in the panel — sign-ins,
setting changes, sends — and is the audit trail for the instance.
**Logs** shows the backend jobs' log files (fetch, summary, cleanup,
GeoIP) from inside the panel, so you can confirm the fetcher is
running without shell access.

## Your profile and MFA

Click your name (top right) for **Profile**: change your password,
and set up **MFA** — TOTP authenticator enrolment with single-use
backup codes. Enable it on every Super Admin account; the login flow
is Turnstile → password → MFA code. A forgotten password can be
reset from the sign-in page's **Forgot your password?** link (or,
for the server operator, from the command line) — see
[Password Reset and Account Recovery](password-reset.md). A lost
second factor is a different problem: there is no in-panel MFA
reset, so guard the backup codes.
