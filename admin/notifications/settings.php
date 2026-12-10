<?php
require_once '../inc/bootstrap.php';
requireAdminAuth();

// Phase 3.8: Notification Settings moved into the System Settings page
// (its Notifications section). This stub keeps the old URL working.
// The retired page's gate is preserved (Phase 3.6): global notification
// settings are super_admin-only ('manage_settings').
if (!hasAdminPermission('manage_settings')) {
    header('Location: /403.php');
    exit();
}

header('Location: /settings/#notifications');
exit;
