# Backend Scripts Documentation

This directory contains the backend scripts for DMARCConsole. They are
designed to be run from the command line via cron. All schedule times below
are UTC, matching the reference crontab at the end of this document.

## Available Scripts

### 1. `fetch_reports.php` - Report Fetcher

Connects to the report mailbox over IMAP and processes new report emails
into the database.

```bash
php fetch_reports.php
```

- Processes **UNSEEN** messages only.
- Parses all three report types: DMARC aggregate (rua), DMARC forensic
  (ruf), and SMTP TLS reports (TLS-RPT).
- Successfully handled messages are moved to `INBOX.processed`; messages
  that cannot be processed are moved to `INBOX.failed`.
- During processing, each report's sending IPs are identified (GeoIP
  country/city and ASN/organization) and authentication failures get a
  plain-language diagnosis.
- Mailbox connection settings (`imap_host`, `imap_username`,
  `imap_password`, ...) live in the `admin_settings` table and are managed
  from the admin panel.

**File import mode:** instead of fetching, local aggregate report files
can be imported directly — e.g. historical reports exported from another
DMARC tool when migrating:

```bash
php fetch_reports.php --file report.xml
php fetch_reports.php --dir /path/to/exported-reports
```

Both options are repeatable and accept `.xml`, `.gz` and `.zip` files.
Imported files go through the same processing as mailbox attachments,
including duplicate detection, so re-importing an existing report is a
no-op. The command prints one result line per file plus a summary, and
exits non-zero only when nothing could be imported at all.

### 2. `summary_report.php` - Summary Report Generator

Generates and emails summary reports to the recipients configured in the
admin panel. Each recipient has their own frequency (daily or weekly) and
their own selection of monitored domains.

```bash
php summary_report.php --all [--period=PERIOD] [--frequency=FREQUENCY]
php summary_report.php --all --start-date=YYYY-MM-DD --end-date=YYYY-MM-DD
```

**Options:**
- `--all` - Send to all recipients (required for cron runs)
- `--period=PERIOD` - `last1day`, `last7days`, or `last30days`
- `--start-date` / `--end-date` - Custom range (both required together)
- `--frequency=FREQUENCY` - Only recipients with this frequency
  (`daily` or `weekly`); only valid with `--all`

**Daily watermark:** the scheduled daily run
(`--all --period=last1day --frequency=daily`) does not use a fixed 24-hour
window. It selects every report *loaded* since the previous daily run,
tracked by the `last_daily_summary_watermark` value in `admin_settings`,
so a report is never missed or double-sent no matter when its email
arrived. Manual runs and other invocations never read or move the
watermark.

### 3. `cleanup_reports.php` - Report and Mailbox Cleanup

Nightly housekeeping with **two independent retention policies**:

```bash
php cleanup_reports.php [--reports-only | --mailbox-only]
```

- **Database retention** - setting `report_retention_days`. When greater
  than 0, aggregate reports (with their records), TLS-RPT reports, and
  forensic reports older than that many days are deleted. **The default
  is 0, which disables database cleanup entirely: report history is kept
  forever.**
- **Mailbox retention** - setting `mailbox_retention_days` (default 14).
  SEEN messages in the report mailbox older than that many days are
  deleted (the `INBOX` and `INBOX.processed` folders). The
  `INBOX.failed` folder is **never** cleaned automatically, so failed
  report emails remain available for troubleshooting.

### 4. `update_geoip_databases.php` - GeoIP Database Updater

Refreshes the local GeoLite2 City and ASN databases used for sender
identification. Run nightly with `--quiet`.

## Configuration

The bootstrap config files (`config/conf.php`, `admin/inc/config.php`)
contain **only** the database credentials. Every other setting lives in
the `admin_settings` table and is resolved by `inc/config_resolver.php`
with the precedence: environment variable (`DMARC_<KEY>`) > database >
file default. Manage settings in the admin panel under **System
Settings** rather than editing files.

## Logging

Each script logs to the `logs/` directory:

- `fetch_reports.log`
- `summary_reports.log`
- `cleanup_reports.log`
- `geoip_update.log`

## Sample Cron Configuration

Adjust the path to your installation directory:

```bash
# Fetch reports every 30 minutes
*/30 * * * * cd /var/www/DMARCConsole/backend && php fetch_reports.php >> /var/www/DMARCConsole/logs/fetch_reports.log 2>&1

# Daily summary at 08:00 UTC (watermark-based)
0 8 * * * cd /var/www/DMARCConsole/backend && php summary_report.php --all --period=last1day --frequency=daily >> /var/www/DMARCConsole/logs/summary_reports.log 2>&1

# Weekly summary Mondays at 08:00 UTC
0 8 * * 1 cd /var/www/DMARCConsole/backend && php summary_report.php --all --period=last7days --frequency=weekly >> /var/www/DMARCConsole/logs/summary_reports.log 2>&1

# Cleanup nightly at 02:00 UTC
0 2 * * * cd /var/www/DMARCConsole/backend && php cleanup_reports.php >> /var/www/DMARCConsole/logs/cleanup_reports.log 2>&1

# GeoIP database update nightly at 03:00 UTC
0 3 * * * cd /var/www/DMARCConsole && php backend/update_geoip_databases.php --quiet >> /var/www/DMARCConsole/logs/geoip_update.log 2>&1
```

## Security Notes

- Scripts are CLI-only; they are not reachable through the web panel.
- Database credentials live in the gitignored bootstrap config files;
  all other credentials (IMAP, SMTP) live in `admin_settings`.
- Log files may contain report metadata - secure them appropriately.
