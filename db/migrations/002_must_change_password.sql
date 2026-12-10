-- Migration 002: must_change_password flag on admin_users.
--
-- When set, the admin is redirected to the profile page (which hosts the
-- change-password form) at login and cannot use the rest of the panel
-- until the password has been changed. Used for provisioned temporary
-- passwords, but generic: any account can be flagged. The change-password
-- flow clears the flag when the password is changed.
--
-- Fresh installs get the column from schema.sql; this migration is for
-- existing installs upgrading from the previous release's schema.

ALTER TABLE `admin_users`
  ADD COLUMN `must_change_password` tinyint(1) NOT NULL DEFAULT 0 AFTER `is_active`;
