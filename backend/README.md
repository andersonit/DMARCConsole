# Backend Scripts Documentation

This directory contains the backend scripts for the DMARCConsole DMARC monitoring system. These scripts are designed to be run via cron jobs for automated processing.

## Available Scripts

### 1. `fetch_reports.php` - DMARC Report Fetcher

Fetches DMARC reports from configured IMAP mailboxes and processes them into the database.

**Usage:**
```bash
php fetch_reports.php
```

**Options:**
- No command-line options available
- Debug mode can be enabled in `config/conf.php` by setting `$debug['fetch_reports'] = true`

**Purpose:**
- Connects to IMAP mailboxes configured in `config/conf.php`
- Downloads and processes XML DMARC reports
- Stores report data in the database
- Moves processed emails to appropriate folders

---

### 2. `summary_report.php` - Summary Report Generator

Generates and sends summary reports to configured recipients based on customer report frequency settings.

**Usage:**
```bash
php summary_report.php [OPTIONS]
```

**Options:**
- `--all` - Process all customers (required for automated cron jobs)
- `--customer=ID` - Process only a specific customer (by customer ID)
- `--period=PERIOD` - Override the report period
  - Valid periods: `last1day`, `last7days`, `last30days`
- `--frequency=FREQUENCY` - Filter customers by report frequency (only with `--all`)
  - Valid frequencies: `daily`, `weekly`, `monthly`

**Examples:**
```bash
# Process all customers with their configured frequency
php summary_report.php --all

# Process all customers with daily frequency only
php summary_report.php --all --frequency=daily

# Process specific customer
php summary_report.php --customer=123

# Process all customers with weekly frequency for last 7 days
php summary_report.php --all --frequency=weekly --period=last7days
```

**Purpose:**
- Generates HTML summary reports from DMARC data
- Sends reports via email to configured recipients
- Respects customer report frequency settings (daily/weekly/monthly)
- Tracks when reports were last sent to avoid duplicates

---

### 3. `cleanup_reports.php` - Report and Mailbox Cleanup

Removes old DMARC reports from the database and cleans up processed emails from mailboxes based on retention policies.

**Usage:**
```bash
php cleanup_reports.php [OPTIONS]
```

**Options:**
- `--reports-only` - Only clean database reports, skip mailbox cleanup
- `--mailbox-only` - Only clean mailboxes, skip database cleanup
- No options - Clean both database reports and mailboxes (default)

**Examples:**
```bash
# Clean both database and mailboxes (default)
php cleanup_reports.php

# Only clean old database reports
php cleanup_reports.php --reports-only

# Only clean mailbox folders
php cleanup_reports.php --mailbox-only
```

**Purpose:**
- Removes old DMARC reports based on customer package retention settings
- Cleans processed emails from IMAP mailbox folders
- Helps manage database size and mailbox storage
- Respects per-customer retention policies

---

## Configuration

All scripts use configuration from `config/conf.php`. Key configuration areas:

- **Database settings**: `$database` array
- **IMAP settings**: `$mailboxes` array  
- **Debug settings**: `$debug` array
- **Logging settings**: `$logging` array
- **Cleanup settings**: `$cleaner` array
- **Fetcher settings**: `$fetcher` array

## Logging

All scripts log their activities to files in the `logs/` directory:

- `fetch_reports.log` - Report fetching activities
- `summary_reports.log` - Summary report generation
- `cleanup_reports.log` - Cleanup activities
- `php_errors.log` - PHP errors and warnings

Debug output can be enabled per script in `config/conf.php`.

## Sample Cron Job Configuration

Add these lines to your crontab (`crontab -e`) for automated operation:

```bash
# Fetch DMARC reports every 30 minutes
*/30 * * * * cd /var/www/dmarcconsole && php backend/fetch_reports.php

# Daily summary reports at 8:00 AM
0 8 * * * cd /var/www/dmarcconsole && php backend/summary_report.php --all --frequency=daily

# Weekly summary reports at 8:00 AM on Mondays  
0 8 * * 1 cd /var/www/dmarcconsole && php backend/summary_report.php --all --frequency=weekly

# Monthly summary reports at 8:00 AM on the 1st of each month
0 8 1 * * cd /var/www/dmarcconsole && php backend/summary_report.php --all --frequency=monthly

# Clean up old reports daily at 2:00 AM
0 2 * * * cd /var/www/dmarcconsole && php backend/cleanup_reports.php

# Optional: Clean only database reports at 1:00 AM (if mailbox cleanup is handled separately)
# 0 1 * * * cd /var/www/dmarcconsole && php backend/cleanup_reports.php --reports-only
```

## Timezone Configuration

All scripts automatically detect and use the server's timezone for consistent logging. This ensures that:

- Log timestamps match server time
- Cron job execution times align with logged activities  
- Report processing times are accurately recorded

## Error Handling

- Database connection failures are logged and cause script termination
- IMAP connection issues are logged but allow script continuation
- Processing errors are logged with detailed context
- All errors are written to both log files and PHP's error log

## Security Notes

- Scripts should only be run from the command line (CLI)
- Database credentials are stored in `config/conf.php`
- IMAP credentials are stored in `config/conf.php`
- Log files may contain sensitive information - secure appropriately
- Ensure proper file permissions on the entire directory structure
