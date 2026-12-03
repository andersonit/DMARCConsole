-- Phase 3.7b: soft delete for admin accounts.
--
-- Admin accounts are never hard-deleted from the panel: the
-- admin_activity_log.admin_id foreign key references admin_users(id)
-- ON DELETE CASCADE, so a hard delete would erase the account's audit
-- history with it. Instead, deletion is a state:
--
--   * deleted_at is set (NULL = live account),
--   * is_active is forced to 0,
--   * username/email are tombstoned in place to
--     '<original>#deleted-<id>', which frees the originals under the
--     UNIQUE indexes for immediate reuse while keeping the row (and
--     every activity-log reference to it) intact and identifiable.
--
-- Restore clears deleted_at and, when the original username/email are
-- not now taken by another account, strips the tombstone suffix.
-- All enforcement lives in admin/settings/admins.php (delete/restore
-- actions), admin/inc/admin_auth.php (login + per-request session
-- revalidation reject deleted accounts), and admin/api/get_admin.php
-- (deleted accounts report as not found).

ALTER TABLE admin_users
    ADD COLUMN deleted_at DATETIME NULL DEFAULT NULL AFTER is_active,
    ADD KEY idx_deleted_at (deleted_at);
