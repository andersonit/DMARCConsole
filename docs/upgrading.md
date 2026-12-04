# Upgrading

!!! note "Status: planned"
    This page is a placeholder. The upgrade guide has not been written
    yet; this stub records the intended scope so the navigation
    reflects the planned documentation set.

Planned coverage: how releases are versioned, and how to upgrade an
existing installation — fresh installs use `db/schema.sql` +
`db/seed.sql` (see [Installation](installation.md)), while upgrades
between releases apply the numbered migrations in `db/migrations/`
(`001_…`, `002_`, …) in order. The convention is documented in
`db/migrations/README.md` in the repository.
