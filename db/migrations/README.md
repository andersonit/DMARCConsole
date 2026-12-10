# Database migrations

Fresh installs do not use this folder. Apply `../schema.sql` followed by
`../seed.sql` to create the complete database at the current release's
schema.

Upgrades between releases apply the numbered migration files in this
folder in order (`001_....sql`, `002_....sql`, ...). Each migration takes
the database from one release's schema to the next and is applied once.

This folder is empty at the first release: the development-era phase
migrations were retired when the schema was consolidated into
`../schema.sql` + `../seed.sql`.
