---
description: "Install DMARCConsole from the repository on a Linux server: the PHP web panel, background cron scripts, and nginx with PHP-FPM, step by step."
---

# Installation

DMARCConsole is a PHP application in two parts: a web panel (the `admin/`
folder is the web document root) and four background scripts in `backend/`
that run from cron. This guide installs it from the repository on a Linux
server. The production instance runs nginx + PHP-FPM on Ubuntu; any web
server that can serve PHP with the `admin/` folder as its document root
works. Most of the setup is done by a browser-based installer
(step 6); the manual equivalent of everything it does is kept in an
appendix at the end of the guide.

!!! tip "Prefer containers?"
    The [Docker Installation](docker.md) runs the same application —
    panel and background jobs — in a container with its own database,
    with no PHP, web server, or cron setup on the host. It is the
    fastest way to get DMARCConsole running; this guide is for
    installing it directly on a server.

!!! note "Assumed install path"
    This guide installs DMARCConsole into **`/var/www/DMARCConsole`** —
    the name is the repository's own: `git clone` creates a
    `DMARCConsole/` folder by default, so the assumed path is simply
    that default placed in `/var/www`. The application tree lives
    there, and the web server's document root is its `admin/`
    subfolder. Every path in the guide uses that root; if your server's
    layout differs, substitute your own path wherever
    `/var/www/DMARCConsole` appears. Commands are written for
    Debian/Ubuntu, where the web-server user is `www-data`; on other
    distributions substitute your own (often `apache` or `nginx`).
## Requirements

| Component | Requirement |
| --- | --- |
| PHP | 8.3 in production. `composer.json` sets the floor at PHP ≥ 7.3. |
| PHP extensions | `imap`, `mbstring`, `mysqli`, `pdo_mysql`, `xml`, `zip`, `json` |
| Database | MariaDB 10.11 in production; any MySQL-family server that will load `db/schema.sql` |
| Web server | nginx + PHP-FPM in production |
| Composer | Installs the PHP dependencies (PHPMailer, RobThree TwoFactorAuth, MaxMind DB Reader) |
| Report mailbox | A dedicated IMAP mailbox that receives your domains' DMARC reports |
| Scheduler | cron, for the backend jobs in step 7 |
| Outbound network | SMTP for summary/notification mail; HTTPS for the GeoIP database downloads and — only if you enable it — Cloudflare Turnstile verification |

### Installing the requirements on a fresh server

On a new Debian/Ubuntu server, one `apt-get` command installs everything
in the table above — nginx is the web server this guide configures:

```bash
sudo apt-get update
sudo apt-get install -y nginx mariadb-server php-fpm php-mysql php-imap \
    php-mbstring php-xml php-zip composer git unzip
```

The package names map onto the extension list: `php-mysql` provides
`mysqli` and `pdo_mysql`, and `json` needs no package — it is built into
PHP itself. On Debian/Ubuntu the installs also enable and start the
MariaDB, PHP-FPM, and nginx services; the PHP-FPM service is named after
its version (for example `php8.3-fpm`).

On a RHEL-family server (Rocky, AlmaLinux, RHEL) the equivalent is:

```bash
sudo dnf install -y nginx mariadb-server php php-fpm php-mysqlnd \
    php-imap php-mbstring php-xml php-zip composer git unzip
sudo systemctl enable --now nginx mariadb php-fpm
```

(`yum` works in place of `dnf` on older releases. If `php-imap` is not
found, enable the EPEL repository first: `sudo dnf install epel-release`.)

Nothing here has to be taken on faith: the web installer in step 6 checks
the PHP version and every extension before it does anything else, and
stops with an explanation if one is missing.
## 1. Get the code

The source is on GitHub:
<https://github.com/andersonit/DMARCConsole>. Clone it into the install
directory — or download a release archive from the same page and unpack
it there instead; the resulting layout is identical.

On a stock server `/var/www` is owned by root, so create the install
directory as root and hand it to your own user first. Everything after
this runs as your normal user, with `sudo` only where a command says so —
there is no need to work as root:

```bash
sudo mkdir -p /var/www/DMARCConsole
sudo chown $USER:www-data /var/www/DMARCConsole
git clone https://github.com/andersonit/DMARCConsole.git /var/www/DMARCConsole
cd /var/www/DMARCConsole
```

Then set the baseline ownership and permissions for the tree — owned by
you, readable by the web server:

```bash
sudo chown -R $USER:www-data /var/www/DMARCConsole
find /var/www/DMARCConsole -type d -exec chmod 755 {} +
find /var/www/DMARCConsole -type f -exec chmod 644 {} +
```

(The `find` pass matters most if you unpacked an archive, which can
carry whatever permissions it was packed with.) Two directories need
more than this baseline — `logs/` and `backend/` must be writable at
runtime. Their commands are in step 5, where the reason for each is
explained.

The rest of this guide assumes you are working in this checkout, the
*install directory*.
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

You do not need to create any tables: the web installer (step 6)
imports the schema and the seed data itself, after checking that this
account has the privileges to do it. If you would rather load them by
hand, the commands are in appendix A.
## 4. Point the web server at the panel

Set your virtual host's document root to **`/var/www/DMARCConsole/admin`**,
with PHP handled by PHP-FPM. Everything sensitive — `backend/`,
`config/`, `inc/`, `db/`, `logs/` — sits outside the document root by
design and is never web-accessible.

Serve the panel over **HTTPS**: it handles admin passwords and TOTP
secrets. If you don't already have a certificate, the official
[Certbot instructions](https://certbot.eff.org/instructions) walk
through creating a virtual host and securing it with a free Let's
Encrypt certificate for both nginx and Apache — pick your web server
and distribution there and follow them alongside the sample
configuration below.

Sample virtual hosts ship in the repository — start from the one for
your server, and replace the `admin.example.com` placeholder, the
install path and the certificate paths with your own:

- **nginx:** [`config/nginx.sample.conf`](https://github.com/andersonit/DMARCConsole/blob/main/config/nginx.sample.conf)
- **Apache:** [`config/apache.sample.conf`](https://github.com/andersonit/DMARCConsole/blob/main/config/apache.sample.conf)

Both set the document root to the `admin/` folder, redirect HTTP to
HTTPS, and deny web access to configuration files, `inc/` and logs.

## 5. Runtime write access

Only two directories are written to at runtime; everything else can
stay read-only to the web server:

| Directory | Who writes there | What |
| --- | --- | --- |
| `logs/` | the panel (as the web-server user) and the backend scripts (as the cron user) | the PHP error log (`php_errors.log`) and the backend scripts' own log files |
| `backend/` | the GeoIP updater (as the cron user) | replaces the three `.mmdb` databases in place |

```bash
# logs/ — owned by you, group-writable by the web-server group, with
# the setgid bit so log files created by either side keep the group:
sudo mkdir -p /var/www/DMARCConsole/logs
sudo chown $USER:www-data /var/www/DMARCConsole/logs
sudo chmod 2775 /var/www/DMARCConsole/logs
```

`backend/` needs nothing extra while the cron jobs run as you (the
directory's owner) or as root. If they run as the web-server user
instead, hand that user the directory as well:

```bash
# Only if the cron jobs run as the web-server user:
sudo chown -R www-data:www-data /var/www/DMARCConsole/backend
```
## 6. Run the web installer

Everything so far was preparation; this step is where the application
is actually set up. With the panel being served over HTTPS (step 4),
open the installer in your browser at your panel's address plus
`/setup/` — for example `https://admin.example.com/setup/`.

The installer is a six-stage wizard:

1. **Requirements.** It re-checks the PHP version and extensions, and
   that the web-server user can write to `config/`, `admin/inc/`,
   `logs/` and `backend/`. Anything that fails is listed with an
   explanation and blocks the wizard until it is fixed — the usual
   cause is directory permissions (step 5).
2. **Database.** Enter the host, port, database name and the user from
   step 3. The installer creates the database if it does not exist,
   verifies the account can create and alter tables, and imports
   `db/schema.sql` and `db/seed.sql`, stopping with the failing
   statement if anything goes wrong. Only after a successful import
   does it write the two bootstrap configuration files (appendix B)
   from the shipped samples — if this stage fails, no configuration is
   written and nothing is left half-installed.
3. **Administrator.** Choose the username, email address and password
   for the first account. It is created as an active **super_admin** —
   this replaces the manual SQL in appendix D — and the email address
   is also recorded as the administrative/notification address.
4. **Settings.** Optional, and every field can be skipped and filled in
   later (step 8): the site name and panel FQDN, the DMARC report
   address, the IMAP settings of the report mailbox, the first summary
   recipient, and Cloudflare Turnstile keys. Leave the Turnstile fields
   empty and Turnstile stays off.
5. **GeoIP databases.** Download the three sender-identification
   databases now (the same updater the nightly cron runs), or skip it
   and let the cron job fetch them. A failed download warns but never
   blocks the install.
6. **Finish.** A summary of what was configured, and a link to the
   sign-in page. The finish page also lists the five cron entries from
   step 7 with your real install path filled in, under a warning that
   they must be pasted into a crontab by hand — the installer cannot
   schedule jobs itself, and nothing is fetched or sent until they are
   in place. Sign in and enable MFA on the new account before doing
   anything else (step 8).

!!! note "The installer locks itself"
    When the wizard completes it writes an install lock
    (`config/.installed`). From then on — and on any instance that is
    already installed — `/setup/` answers with an "already installed"
    refusal and shows no form. You may also delete the `admin/setup/`
    directory afterwards; the lock alone is sufficient, the deletion
    is belt-and-braces.

!!! warning "If the wizard is abandoned mid-run"
    If the browser is closed after the database stage, the
    configuration files exist but no administrator does, and the gate
    will refuse to run the wizard again. Either finish manually — the
    schema and configuration are already done, so continue with
    appendix D to create the first account — or remove
    `config/conf.php` and `admin/inc/config.php`, drop and recreate
    the database, and run the wizard again from the top.
## 7. Install the cron jobs

Five entries run the four backend scripts (the summary script runs twice,
on a daily and a weekly schedule). The paths use the install directory
from step 1.

**Which crontab?** The entries belong in the personal crontab of the user
who owns the install tree — the jobs write to `logs/`, and the GeoIP job
replaces files in `backend/`, so they must run as a user who can write
both. Log in as that user and run:

```bash
crontab -e
```

- The first time, `crontab -e` may ask which editor to use — nano is the
  straightforward choice.
- Paste the five lines below, save, and exit. Run `crontab -l` afterwards
  to print the installed entries back and confirm they took.
- Careful: `sudo crontab -e` edits **root's** crontab, not yours. Running
  the jobs as root also works, but the logs and GeoIP databases they
  create are then root-owned, which can stop the panel (running as the
  web-server user) writing its own error log into `logs/`. The
  permissions in step 5 assume one owning user — keep the jobs in that
  user's crontab.

**Alternative: a file in /etc/cron.d.** If you prefer system-style cron
files, create `/etc/cron.d/dmarcconsole` instead (owned by root, mode
644). The format differs in one important way: every line carries an
extra field naming the user to run as, like this:

```cron
*/30 * * * * youruser cd /var/www/DMARCConsole/backend && php fetch_reports.php >> /var/www/DMARCConsole/logs/fetch_reports.log 2>&1
```

The other four entries follow the same pattern. Don't install the jobs
in both places, or everything runs twice.

**Times.** Cron uses the server's local clock. The times below assume
the server runs on UTC (recommended). If yours doesn't, shift the
summary and cleanup hours to whatever suits you — the daily summary
collects everything since the previous summary, so its exact hour is
not critical.

```cron
*/30 * * * * cd /var/www/DMARCConsole/backend && php fetch_reports.php >> /var/www/DMARCConsole/logs/fetch_reports.log 2>&1
0 8 * * * cd /var/www/DMARCConsole/backend && php summary_report.php --all --period=last1day --frequency=daily >> /var/www/DMARCConsole/logs/summary_reports.log 2>&1
0 8 * * 1 cd /var/www/DMARCConsole/backend && php summary_report.php --all --period=last7days --frequency=weekly >> /var/www/DMARCConsole/logs/summary_reports.log 2>&1
0 2 * * * cd /var/www/DMARCConsole/backend && php cleanup_reports.php >> /var/www/DMARCConsole/logs/cleanup_reports.log 2>&1
0 3 * * * cd /var/www/DMARCConsole && php backend/update_geoip_databases.php --quiet >> /var/www/DMARCConsole/logs/geoip_update.log 2>&1
```

**Check it worked.** `crontab -l` shows the five entries. The fetcher
runs within 30 minutes; after that, `logs/fetch_reports.log` should
exist and show the run. To see it work immediately, run the first
entry's command by hand once — on a new install it should exit quietly
or report that there is nothing to fetch yet.
## 8. First sign-in and configuration

Sign in at the panel URL with the administrator account created in
step 6, then open **System → System Settings** (visible to
super_admin only) and review the settings below. The installer's
settings stage already prompted for most of them — treat this as the
review pass, and fill in anything you skipped there. At minimum:

- **General / Application** — `admin_email`, and `app_url` / `app_fqdn`
  for your panel's real URL and name.
- **Report Mailbox** — the report mailbox from Requirements: for an
  IMAP mailbox, `imap_host`, `imap_username`, `imap_password`. This is
  the mailbox the fetcher reads every 30 minutes. A Microsoft 365 or
  Gmail mailbox connects instead through its own section of the same
  card — see [Report Mailbox Sources](mailbox-sources.md).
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
- **Turnstile is optional** — if you saved keys in the installer,
  this is already done. The login form only enforces Cloudflare
  Turnstile when the *Login Security* setting is enabled **and** both a
  real site key and secret key are saved — the seeded placeholder keys
  leave it inactive, so a private install can ignore it entirely. For an
  internet-facing panel, create a Turnstile widget in your own
  Cloudflare account and save its keys. See
  [Configuration](configuration.md#login-security-cloudflare-turnstile).
## 9. Add your first domain and publish its DMARC record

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
## 10. Verification checklist

- [ ] `php backend/fetch_reports.php` runs clean and its log shows a
      successful mailbox login ("Processing mailbox: …").
- [ ] You can sign in to the panel, and MFA is enabled on the
      super_admin account.
- [ ] The DNS checker passes for your first domain.
- [ ] A summary recipient exists under **Recipients** (the installer
      can create the first one — check it is there) so the daily
      summary has somewhere to go.
- [ ] The first aggregate report appears under **Reports** — receivers
      typically start sending within a day or two of the DMARC record
      being published.
## Appendix: manual installation

The web installer (step 6) performs the schema import, the bootstrap
configuration, the GeoIP download and the first-account creation for
you. This appendix keeps the manual equivalent of each — as the
fallback for anyone who prefers it, and as the recovery path if the
installer is ever locked out mid-run. Work through the parts in the
order given.

### A. Load the schema, then the seed

```bash
mysql -u dmarcconsole -p dmarcconsole < db/schema.sql
mysql -u dmarcconsole -p dmarcconsole < db/seed.sql
```

`schema.sql` creates all 17 tables. `seed.sql` inserts the 53 default
rows of the `admin_settings` table: instance-specific values are
`example.com` placeholders and every credential field is empty, to be
filled in from the panel after sign-in (step 8). **No admin user is
seeded** — the first account is created by the installer, or by hand
in appendix D.
### B. Bootstrap configuration (database credentials only)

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
name, user and password from step 3.

**Admin panel** — copy the shipped sample and set the same
credentials:

```bash
cp admin/inc/config.sample.php admin/inc/config.php
```

The sample holds the same database defines (with the same
`DMARC_DB_*` environment overrides) plus the panel's code-level
policy constants: MFA protocol parameters, session and token
lifetimes, login rate limits and upload limits. Everything else the
panel uses is resolved from `admin_settings` (see
[Configuration](configuration.md)).
### C. Download the GeoIP databases by hand

Sender identification reads local MaxMind GeoLite2 databases. Fetch them
once now (the nightly cron in step 7 keeps them current):

```bash
php backend/update_geoip_databases.php
```

This downloads `GeoLite2-City.mmdb`, `GeoLite2-Country.mmdb` and
`GeoLite2-ASN.mmdb` into `backend/` from the mirror configured in the
`geoip_download_base` setting (by default the P3TERX GitHub mirror — no
MaxMind account or license key is needed).

This product includes GeoLite Data created by MaxMind, available from https://www.maxmind.com. The GeoLite2 databases are licensed by MaxMind under
CC BY-SA 4.0; DMARCConsole does not bundle or redistribute them — each
installation downloads its own copy with this updater.

The databases land in `backend/` itself, and the nightly updater
replaces them in place — so whoever runs the cron job needs write
access to the `backend/` directory. That is covered in step 5.
### D. Create the first super_admin account by hand

If the web installer was not used — or was locked out before the
administrator stage (see the recovery note in step 6) — the first
account can be created directly in the database. Generate a password
hash:

```bash
php -r "echo password_hash('YOUR_PASSWORD', PASSWORD_DEFAULT), PHP_EOL;"
```

Then insert the account (the `admin_users` columns are from
`db/schema.sql`; every other column has a usable default):

```sql
INSERT INTO admin_users (username, email, password_hash, role, is_active)
VALUES ('admin', 'you@example.com', 'PASTE_THE_HASH_HERE', 'super_admin', 1);
```
For an existing account whose password is simply lost, do not edit
the database by hand — use the emailed reset link or the
command-line emergency reset described in
[Password Reset and Account Recovery](password-reset.md).

Next: the [Configuration](configuration.md) reference explains every
setting, the role model, and how summary recipients and the daily
summary watermark behave.
