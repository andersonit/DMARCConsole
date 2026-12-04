# Installation

DMARCConsole is a PHP application in two parts: a web panel (the `admin/`
folder is the web document root) and four background scripts in `backend/`
that run from cron. This guide installs it from the repository on a Linux
server. The production instance runs nginx + PHP-FPM on Ubuntu; any web
server that can serve PHP with the `admin/` folder as its document root
works.

## Requirements

| Component | Requirement |
| --- | --- |
| PHP | 8.3 in production. `composer.json` sets the floor at PHP ≥ 7.3. |
| PHP extensions | `imap`, `mbstring`, `mysqli`, `pdo_mysql`, `xml`, `zip`, `json` |
| Database | MariaDB 10.11 in production; any MySQL-family server that will load `db/schema.sql` |
| Web server | nginx + PHP-FPM in production |
| Composer | Installs the PHP dependencies (PHPMailer, RobThree TwoFactorAuth, MaxMind DB Reader) |
| Report mailbox | A dedicated IMAP mailbox that receives your domains' DMARC reports |
| Scheduler | cron, for the backend jobs in step 8 |
| Outbound network | SMTP for summary/notification mail; HTTPS for the GeoIP database downloads and — only if you enable it — Cloudflare Turnstile verification |

## 1. Get the code

```bash
git clone https://github.com/andersonit/DMARCConsole.git
cd DMARCConsole
```

The rest of this guide assumes you are working in this checkout, referred
to as the *install directory*.

## 2. Install the PHP dependencies

```bash
composer install
```

## 3. Create the database and a dedicated user

```sql
CREATE DATABASE dmarcconsole CHARACTER SET utf8mb4;
CREATE USER 'dmarcconsole'@'127.0.0.1' IDENTIFIED BY 'YOUR_DATABASE_PASSWORD';
GRANT ALL PRIVILEGES ON dmarcconsole.* TO 'dmarcconsole'@'127.0.0.1';
```

Adjust the host if your database server is not on the same machine. Use
this one user for everything — the panel, the backend scripts and your
own administration all share it.

## 4. Load the schema, then the seed

```bash
mysql -u dmarcconsole -p dmarcconsole < db/schema.sql
mysql -u dmarcconsole -p dmarcconsole < db/seed.sql
```

`schema.sql` creates all 13 tables. `seed.sql` inserts the 53 default
rows of the `admin_settings` table: instance-specific values are
`example.com` placeholders and every credential field is empty, to be
filled in from the panel in step 10. **No admin user is seeded** — the
first account is created in step 9.

## 5. Bootstrap configuration (database credentials only)

Exactly two files hold configuration outside the database, and both hold
*nothing but* the database credentials (plus code-level policy constants
in the panel's file). Both are gitignored — they never belong in version
control — and both can instead take the credentials from the environment
variables `DMARC_DB_HOST`, `DMARC_DB_PORT`, `DMARC_DB_NAME`,
`DMARC_DB_USER` and `DMARC_DB_PASS`.

**Backend scripts** — copy the shipped sample and set your values:

```bash
cp config/conf.sample.php config/conf.php
```

Edit the `$database` array in `config/conf.php` with the host, database
name, user and password from step 3. (The sample's placeholder defaults
still carry a legacy database/user name — replace all of them.)

**Admin panel** — create `admin/inc/config.php` with this content,
setting the same credentials:

```php
<?php
// DMARCConsole - Admin Panel Bootstrap Configuration (instance-specific)

define('DB_HOST', getenv('DMARC_DB_HOST') ?: '127.0.0.1');
define('DB_NAME', getenv('DMARC_DB_NAME') ?: 'dmarcconsole');
define('DB_USER', getenv('DMARC_DB_USER') ?: 'dmarcconsole');
define('DB_PASS', getenv('DMARC_DB_PASS') ?: 'YOUR_DATABASE_PASSWORD');
define('DB_PORT', intval(getenv('DMARC_DB_PORT') ?: 3306));

// MFA protocol parameters (issuer is baked into enrolment URLs)
define('MFA_ISSUER', 'DMARCConsole');
define('MFA_DIGITS', 6);
define('MFA_PERIOD', 30);

// Sessions and token lifetimes (seconds)
define('SESSION_LIFETIME', 7200);
define('SESSION_NAME', 'DMARC_SESSION');
define('CSRF_TOKEN_LIFETIME', 3600);
define('PASSWORD_RESET_LIFETIME', 3600);
define('EMAIL_VERIFICATION_LIFETIME', 86400);

define('DEBUG_MODE', true);
define('LOG_ERRORS', true);
define('MAX_UPLOAD_SIZE', 5242880); // 5 MB
define('ALLOWED_UPLOAD_TYPES', ['jpg', 'jpeg', 'png', 'gif', 'pdf']);
```

!!! note
    There is currently no shipped sample for `admin/inc/config.php` —
    the block above is the complete set of definitions the panel needs.
    Everything else the panel uses is resolved from `admin_settings`
    (see [Configuration](configuration.md)).

## 6. Download the GeoIP databases

Sender identification reads local MaxMind GeoLite2 databases. Fetch them
once now (the nightly cron in step 8 keeps them current):

```bash
php backend/update_geoip_databases.php
```

This downloads `GeoLite2-City.mmdb`, `GeoLite2-Country.mmdb` and
`GeoLite2-ASN.mmdb` into `backend/` from the mirror configured in the
`geoip_download_base` setting (by default the P3TERX GitHub mirror — no
MaxMind account or license key is needed).

## 7. Point the web server at the panel

Set your virtual host's document root to the **`admin/`** folder of the
install directory, with PHP handled by PHP-FPM. Everything sensitive —
`backend/`, `config/`, `inc/`, `db/`, `logs/` — sits outside the document
root by design and is never web-accessible.

Serve the panel over **HTTPS**: it handles admin passwords and TOTP
secrets.

!!! warning
    The `config/nginx.sample.conf` shipped in the repository predates
    the current single-admin layout (it points at a `public/` folder
    that no longer exists). Do not copy it verbatim — set the root to
    the `admin/` folder as described above.

The PHP user (web server and cron) also needs write access to the
`logs/` directory in the install directory.

## 8. Install the cron jobs

Five entries run the four backend scripts (the summary script runs twice,
on a daily and a weekly schedule). Times are UTC; substitute your install
path:

```cron
*/30 * * * * cd /path/to/DMARCConsole/backend && php fetch_reports.php >> /path/to/DMARCConsole/logs/fetch_reports.log 2>&1
0 8 * * * cd /path/to/DMARCConsole/backend && php summary_report.php --all --period=last1day --frequency=daily >> /path/to/DMARCConsole/logs/summary_reports.log 2>&1
0 8 * * 1 cd /path/to/DMARCConsole/backend && php summary_report.php --all --period=last7days --frequency=weekly >> /path/to/DMARCConsole/logs/summary_reports.log 2>&1
0 2 * * * cd /path/to/DMARCConsole/backend && php cleanup_reports.php >> /path/to/DMARCConsole/logs/cleanup_reports.log 2>&1
0 3 * * * cd /path/to/DMARCConsole && php backend/update_geoip_databases.php --quiet >> /path/to/DMARCConsole/logs/geoip_update.log 2>&1
```

## 9. Create the first super_admin account

There is **no installer and no setup wizard** — the first account is
created directly in the database. Generate a password hash:

```bash
php -r "echo password_hash('YOUR_PASSWORD', PASSWORD_DEFAULT), PHP_EOL;"
```

Then insert the account (the `admin_users` columns are from
`db/schema.sql`; every other column has a usable default):

```sql
INSERT INTO admin_users (username, email, password_hash, role, is_active)
VALUES ('admin', 'you@example.com', 'PASTE_THE_HASH_HERE', 'super_admin', 1);
```

## 10. First sign-in and configuration

Sign in at the panel URL with the account from step 9, then open
**System → System Settings** (visible to super_admin only) and set, at
minimum:

- **General / Application** — `admin_email`, and `app_url` / `app_fqdn`
  for your panel's real URL and name.
- **Report Fetching (IMAP)** — the report mailbox from Requirements:
  `imap_host`, `imap_username`, `imap_password`. This is the mailbox the
  fetcher logs into every 30 minutes.
- **Outgoing Mail (SMTP)** — your sending server and the
  `smtp_from_email` / `smtp_from_name` / `smtp_reply_to` identity for
  summary and notification emails.
- **`dmarc_report_email`** — the address your domains will send reports
  to (normally the same mailbox as the IMAP account). The DNS checker
  validates every domain's DMARC record against this address.

Two recommendations before you go further:

- **Enable MFA on the super_admin account** — Profile → enable MFA,
  scan the TOTP code with your authenticator, and store the 10 backup
  codes somewhere safe. See [Configuration](configuration.md#mfa).
- **Turnstile is optional.** The login form only enforces Cloudflare
  Turnstile when the *Login Security* setting is enabled **and** both a
  real site key and secret key are saved — the seeded placeholder keys
  leave it inactive, so a private install can ignore it entirely. For an
  internet-facing panel, create a Turnstile widget in your own
  Cloudflare account and save its keys. See
  [Configuration](configuration.md#login-security-cloudflare-turnstile).

## 11. Add your first domain and publish its DMARC record

In the panel, go to **Domains** and add the domain. Then publish a DMARC
record for it, pointing both report streams at your report address:

```dns
_dmarc.example.com.  TXT  "v=DMARC1; p=none; rua=mailto:dmarc@example.com; ruf=mailto:dmarc@example.com; fo=1"
```

Run **Domains → DNS Check** for the domain: it validates the published
record against your configured `dmarc_report_email` and flags anything
that doesn't match.

!!! warning "Monitored-domain matching is exact"
    The fetcher files each report under the exact domain named in the
    report, and moves reports for domains that are **not** in the
    monitored list to the mailbox's `failed` folder. A subdomain that
    sends mail — `lists.example.com` is the classic case — is *not*
    covered by its parent domain's entry: add it as its own monitored
    domain and give it its own `_dmarc` record pointing at the report
    address. (This was learned in production, the day a mailing list
    launched.)

## 12. Verification checklist

- [ ] `php backend/fetch_reports.php` runs clean and its log shows a
      successful mailbox login ("Processing mailbox: …").
- [ ] You can sign in to the panel, and MFA is enabled on the
      super_admin account.
- [ ] The DNS checker passes for your first domain.
- [ ] A summary recipient exists under **Recipients** (add yourself) so
      the daily summary has somewhere to go.
- [ ] The first aggregate report appears under **Reports** — receivers
      typically start sending within a day or two of the DMARC record
      being published.

Next: the [Configuration](configuration.md) reference explains every
setting, the role model, and how summary recipients and the daily
summary watermark behave.
