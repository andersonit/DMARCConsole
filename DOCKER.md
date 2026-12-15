# DMARCConsole with Docker

The fastest way to run DMARCConsole: one container for the app (web
panel + the scheduled backend jobs) and one for MariaDB, wired together
by the included Compose file. No host crontab, no PHP setup, no web
server configuration.

## Quick start

You do not need to clone the repository: the Compose file is
self-contained, so downloading just `docker-compose.yml` is enough —
`docker compose up -d` pulls the published image
(`ghcr.io/andersonit/dmarcconsole`) instead of building locally.

1. Edit `docker-compose.yml` and change every password in it (the
   database passwords must match in the `app` and `db` services).
2. Start the stack:

   ```sh
   docker compose up -d
   ```

3. Open <http://localhost:8080> and sign in with the
   `DMARC_ADMIN_USER` / `DMARC_ADMIN_PASSWORD` values from the Compose
   file. Change the password and enable MFA right away.
4. In the panel under **Settings**, configure the report mailbox (IMAP),
   outgoing mail (SMTP), and the domains to monitor — the same as any
   other install. The [Configuration guide](https://dmarcconsole.com/docs/configuration/)
   covers every setting.

On first start the entrypoint waits for the database, imports the
schema and seed data, creates the first administrator, and locks the
web setup wizard. Every later start is a no-op check.

## How it is put together

- **Image**: PHP 8.3 + Apache (the `admin/` folder is the web root),
  with `cron` running the five backend jobs inside the same container —
  report fetching every 30 minutes, daily and weekly summaries,
  cleanup, and the nightly GeoIP update. Container time is UTC, like
  the cron schedule in the Installation guide.
- **Configuration**: everything comes from the environment. The
  `DMARC_DB_*` variables carry the database credentials, and any panel
  setting can be overridden as `DMARC_<SETTING_KEY>` (for example
  `DMARC_APP_URL`), because the app's config resolver gives the
  environment precedence over the database. Settings changed in the
  panel are stored in the database as usual.
- **GeoIP databases** are downloaded on first start (they are not baked
  into the image) and refreshed nightly by the built-in job.
- **Volumes**: `db-data` holds the MariaDB data — that is your install.
  `app-logs` holds the backend logs. Back up `db-data` (or dump the
  database) and you have everything.

## Updating

```sh
docker compose pull
docker compose up -d
```

That fetches the newest published image and restarts the stack on it.
If you build from source instead (see the comments in
`docker-compose.yml`), update with `git pull`, then
`docker compose build app` and `docker compose up -d`.

Database upgrades between releases follow the numbered migrations in
`db/migrations/`, as described in the Upgrading guide.

## Notes

- Put a TLS reverse proxy (Caddy, nginx, Traefik, …) in front for a
  public deployment, and set `DMARC_APP_URL` to the public HTTPS URL.
- The web setup wizard at `/setup/` stays locked in this deployment —
  the environment-driven install replaces it. To use the wizard
  instead, remove `DMARC_ADMIN_PASSWORD` (and the other `DMARC_*`
  variables) and run the app container on its own; note the wizard's
  written config then lives in the container filesystem.
