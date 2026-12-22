---
description: "Run DMARCConsole in Docker: one container for the app and its scheduled background jobs, MariaDB alongside - no PHP or web server to configure on the host."
---

# Docker Installation

DMARCConsole ships with a Docker setup that runs the whole application
— the web panel and all of its scheduled background jobs — in one
container, with MariaDB in a second. There is no PHP, web server, or
crontab to configure on the host: if you can run Docker, you can run
DMARCConsole. This is the fastest way to install it, and the one most
self-hosters should pick.

## Requirements

| Component | Requirement |
| --- | --- |
| Docker | Docker Engine with the Compose v2 plugin (`docker compose`) |
| Host port | One free port for the panel (the examples use `8080`) |
| Report mailbox | A dedicated IMAP mailbox that receives your domains' DMARC reports |
| Outbound network | IMAP to your report mailbox (or HTTPS to the Microsoft Graph / Gmail APIs when those sources are selected); SMTP for summary/notification mail; HTTPS for the GeoIP database downloads and — only if you enable it — CAPTCHA verification (Cloudflare Turnstile or Google reCAPTCHA) |

Everything else — PHP 8.3, Apache, the PHP extensions, the Composer
dependencies, cron — is inside the image.

## 1. Get the code

```sh
git clone https://github.com/andersonit/DMARCConsole.git
cd DMARCConsole
```

The `Dockerfile` and `docker-compose.yml` are in the repository root.

**Or skip the clone.** The Compose file is self-contained — nothing
else from the repository is needed to run the published image — so
you can download just it:

```sh
curl -O https://raw.githubusercontent.com/andersonit/DMARCConsole/main/docker-compose.yml
```

`docker compose up -d` then pulls the prebuilt image
(`ghcr.io/andersonit/dmarcconsole`) rather than building from source.
Clone the repository only if you want to build the image yourself
(the comments in `docker-compose.yml` explain how to switch it to a
local build).

## 2. Configure the stack

Open `docker-compose.yml` and set the values for your install. Every
password in the file is a placeholder — change all of them.

| Variable | Where | Purpose |
| --- | --- | --- |
| `DMARC_DB_HOST` / `DMARC_DB_PORT` | app | Database connection. `db` (the bundled MariaDB) out of the box. |
| `DMARC_DB_NAME` / `DMARC_DB_USER` / `DMARC_DB_PASS` | app | Database and user the application connects as. Must match the `db` service below. |
| `MYSQL_DATABASE` / `MYSQL_USER` / `MYSQL_PASSWORD` / `MYSQL_ROOT_PASSWORD` | db | The bundled MariaDB's own initialization. The first three must match the `DMARC_DB_*` values above. |
| `DMARC_ADMIN_USER` / `DMARC_ADMIN_EMAIL` / `DMARC_ADMIN_PASSWORD` | app | The first administrator account, created on first start. |
| `DMARC_APP_URL` | app | The public URL of this install, used in emails and links. `http://localhost:8080` for a local trial; your HTTPS URL in production. |

## 3. Start it

```sh
docker compose up -d
```

On the first start, Compose pulls the published application image
and MariaDB; the application container then waits for the database
and installs itself:

- imports the database schema and seed data,
- creates the first administrator from the `DMARC_ADMIN_*` values,
- writes the bootstrap configuration and locks the web setup wizard
  (the environment-driven install replaces it),
- downloads the GeoIP databases used for sender identification.

Watch it happen with:

```sh
docker compose logs -f app
```

Lines beginning `install:` narrate the setup. Later starts re-check
each step and skip what already exists, so restarts and rebuilds are
safe.

## 4. First sign-in

Open the URL from `DMARC_APP_URL` (for example
<http://localhost:8080>) and sign in with `DMARC_ADMIN_USER` /
`DMARC_ADMIN_PASSWORD`. Then, right away:

1. Change the administrator password (top-right menu → **Profile**).
2. Enable MFA on the account.
3. Continue at [Configuration](configuration.md): set the report
   mailbox (IMAP, Microsoft 365, or Gmail), outgoing mail (SMTP), and the domains to monitor,
   then publish each domain's DMARC record as described in the
   [DNS Setup Guides](dns-guides.md).

## How it works

- **One application container.** Apache serves the panel (the `admin/`
  folder is the web root) and a cron daemon inside the same container
  runs the five backend jobs on the same schedule as a regular
  install: report fetching every 30 minutes, the daily summary at
  08:00 UTC, the weekly summary Mondays 08:00 UTC, cleanup at 02:00
  UTC, and the GeoIP update at 03:00 UTC. Container time is UTC.
- **Configuration precedence is unchanged.** Environment variables win
  over panel settings, which win over built-in defaults — see
  [How configuration works](configuration.md#how-configuration-works).
  Any panel setting can be pinned from the Compose file as
  `DMARC_<SETTING_KEY>`. Settings you change in the panel are stored
  in the database as usual.
- **Your data is the database.** The `db-data` volume holds MariaDB's
  data files — reports, settings, accounts, everything. The
  `app-logs` volume holds the backend logs (also visible through
  `docker compose logs`). Back up the database and you have backed up
  the install, for example:

  ```sh
  docker compose exec db mysqldump -u root -p dmarcconsole > backup.sql
  ```

- **GeoIP databases are downloaded, not shipped.** They are fetched on
  first start and refreshed nightly, so a rebuilt container always
  comes up with current data.

## Updating

```sh
docker compose pull
docker compose up -d
```

That pulls the newest published image and restarts the stack on it.
If you build the image from source instead, update with:

```sh
git pull
docker compose build
docker compose up -d
```

If a release ships database migrations, apply them as described in
[Upgrading](upgrading.md).

## Serving it over HTTPS (nginx + Certbot)

The container serves plain HTTP. For a real deployment, put nginx in
front of it on the host and let Certbot handle the certificate — the
standard recipe:

1. **Point a DNS name at the host** (for example
   `dmarc.example.com`), then restrict the container to local access:
   in `docker-compose.yml`, change the app port mapping to
   `"127.0.0.1:8080:80"` and set `DMARC_APP_URL` to the HTTPS URL
   (`https://dmarc.example.com`). Restart with `docker compose up -d`.
   The panel is now reachable only through the proxy.

2. **Install nginx and Certbot** (Debian/Ubuntu):

   ```sh
   sudo apt-get install nginx certbot python3-certbot-nginx
   ```

3. **Create the proxy site** — `/etc/nginx/sites-available/dmarcconsole`:

   ```nginx
   server {
       listen 80;
       server_name dmarc.example.com;

       location / {
           proxy_pass http://127.0.0.1:8080;
           proxy_set_header Host $host;
           proxy_set_header X-Real-IP $remote_addr;
           proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
           proxy_set_header X-Forwarded-Proto $scheme;
       }
   }
   ```

   Enable it and reload:

   ```sh
   sudo ln -s /etc/nginx/sites-available/dmarcconsole /etc/nginx/sites-enabled/
   sudo nginx -t && sudo systemctl reload nginx
   ```

4. **Get the certificate.** Certbot rewrites the site for HTTPS and
   adds the HTTP → HTTPS redirect itself:

   ```sh
   sudo certbot --nginx -d dmarc.example.com
   ```

   Renewal is automatic (Certbot installs a systemd timer); verify it
   with `sudo certbot renew --dry-run`.

The panel builds its links and email URLs from `DMARC_APP_URL`, so
once that is the HTTPS address everything points the right way.

## Variations

- **Your own database server.** Skip the bundled MariaDB: point
  `DMARC_DB_HOST` (and port/credentials) at your MariaDB/MySQL server
  and start only the app service (`docker compose up -d app`, with the
  `depends_on` on `db` removed), or run the image directly with
  `docker run` and the same environment variables.
- **HTTPS.** See [Serving it over HTTPS](#serving-it-over-https-nginx--certbot)
  above for the nginx + Certbot recipe; any TLS reverse proxy works
  the same way.

## Troubleshooting

- **The panel never comes up.** `docker compose logs app` — the
  entrypoint narrates its install steps, and a database that never
  becomes reachable shows up there as a connection failure. Check the
  `DMARC_DB_*` values match the `db` service's `MYSQL_*` values.
- **`/setup/` says the application is already installed.** By design:
  the environment-driven install ran and locked the wizard. Sign in
  and use the panel.
- **No GeoIP data.** The first-start download needs outbound HTTPS.
  If it failed, the nightly job retries, and you can run it now with
  `docker compose exec app php backend/update_geoip_databases.php`.
- **Locked out / forgot the admin password.** If outbound mail is
  configured, use **Forgot your password?** on the sign-in page.
  Otherwise reset it inside the app container:
  `docker compose exec app php backend/reset_admin_password.php <username>`
  — see [Password Reset and Account Recovery](password-reset.md).
