# Upgrading

## Before you upgrade — back up

Two things are your whole installation:

1. **The database.** Everything — reports, settings, accounts —
   lives in it.

   ```sh
   mysqldump -u <user> -p <database> > dmarcconsole-backup.sql
   ```

   Docker installs: `docker compose exec db mysqldump -u root -p
   dmarcconsole > dmarcconsole-backup.sql`.

2. **The bootstrap configs** — `config/conf.php` and
   `admin/inc/config.php`. Small files; copy them aside. (Docker
   installs regenerate these from the environment and don't need
   this step.)

If an upgrade goes wrong, restoring the database backup and the
previous code tree returns you to exactly where you were.

## Regular installs

1. Update the code in place:

   ```sh
   cd /var/www/DMARCConsole
   git pull
   composer install --no-dev
   ```

2. Apply any database migrations the release ships, in number order.
   Migrations live in `db/migrations/` and are named `001_…sql`,
   `002_…sql`, … — a fresh install never needs them (its schema comes
   from `db/schema.sql`), but an existing database takes each one
   exactly once, in order:

   ```sh
   mysql -u <user> -p <database> < db/migrations/001_example.sql
   ```

   The release notes for a version say which migrations it includes;
   if it includes none, this step is a no-op.

3. Reload your PHP-FPM (or web server) if your setup caches code,
   then sign in and confirm the version shown in the dashboard's
   System Information matches the release.

## Docker installs

```sh
git pull
docker compose build
docker compose up -d
```

The entrypoint's install checks are idempotent — they skip the
schema, admin, and configuration that already exist — so an upgrade
start is safe. If the release ships migrations, apply them against
the running database before or right after the restart:

```sh
docker compose exec -T db mysql -u root -p dmarcconsole < db/migrations/001_example.sql
```

## How versioning works

Releases are dated versions (for example `1.261130` — 1.`YYMMDD`) so
a version number tells you how old an install is at a glance. The
schema convention is: `db/schema.sql` always describes a *fresh*
install of the current release, and the numbered migrations bridge
existing databases from one release to the next. The convention is
documented in `db/migrations/README.md` in the repository.
