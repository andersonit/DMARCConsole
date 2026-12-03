-- Phase 3.6: 3-role model (super_admin / admin / reporter).
--
-- The 'support' role is abolished and 'readonly' is renamed to
-- 'reporter'. Order matters: first widen the ENUM to admit 'reporter'
-- alongside the old values, then remap the stored values, then tighten
-- the ENUM to the final three values.
-- The role map itself lives in admin/inc/admin_auth.php
-- (adminRolePermissions()); this file only migrates the data.

ALTER TABLE admin_users
    MODIFY role ENUM('super_admin', 'admin', 'support', 'readonly', 'reporter') DEFAULT 'admin';

UPDATE admin_users SET role = 'reporter' WHERE role IN ('support', 'readonly');

ALTER TABLE admin_users
    MODIFY role ENUM('super_admin', 'admin', 'reporter') DEFAULT 'admin';

-- Refresh the stored permissions JSON so it is a truthful snapshot
-- derived from the Phase 3.6 role map. Authorization never reads this
-- column (hasAdminPermission() evaluates the role live); user
-- create/update in admin/settings/admins.php writes the same derived
-- values, and this brings the pre-existing accounts in line.
UPDATE admin_users SET permissions = '{"*":true}' WHERE role = 'super_admin';
UPDATE admin_users SET permissions = '{"view_reports":true,"manage_reports":true,"manage_domains":true,"create_domains":true,"edit_domains":true,"delete_domains":true,"manage_recipients":true,"create_recipients":true,"edit_recipients":true,"delete_recipients":true}' WHERE role = 'admin';
UPDATE admin_users SET permissions = '{"view_reports":true}' WHERE role = 'reporter';
