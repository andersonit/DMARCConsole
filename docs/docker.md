# Docker Installation

!!! note "Status: planned"
    This page is a placeholder. The Docker installation guide has not
    been written yet — container packaging is planned work, and this
    stub records the intended scope so the navigation reflects the
    planned documentation set.

Planned coverage: running DMARCConsole as a container against your
existing MariaDB/MySQL and mail servers. The configuration model
already supports it: both bootstrap files accept the database
credentials from the `DMARC_DB_*` environment variables, and every
other setting can be injected as a `DMARC_<KEY>` environment variable
(see [Configuration](configuration.md#how-configuration-works)).
Until the image exists, use the regular
[Installation](installation.md) guide.
