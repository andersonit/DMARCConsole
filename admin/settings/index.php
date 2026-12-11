<?php
require_once '../inc/bootstrap.php';

// Phase 3.5 security gate (Phase 3.4 audit, Critical 2): this page
// previously ran with no authentication, permission, or CSRF check at
// all, while its update_settings handler writes the instance config
// migrated in Phase 3.3 (IMAP/SMTP credentials, Turnstile keys,
// retention, reporting address). System settings are restricted to
// super_admin. Mechanism: requireAdminLogin() +
// hasAdminPermission('manage_settings'). Phase 3.6 unified the
// permission vocabulary: 'manage_settings' is simply absent from the
// admin/reporter role maps in admin_auth.php, so this gate is
// super_admin-only by construction.
requireAdminLogin();
if (!hasAdminPermission('manage_settings')) {
    header('Location: /403.php');
    exit();
}

$page_title = 'System Settings';
$page_actions = [
    [
        'label' => 'Admin Users',
        'url' => '/settings/admins.php',
        'icon' => 'bi-people',
        'class' => 'btn-outline-primary'
    ]
];

$message = '';
$message_type = '';

// Filing actions are stored as a single string (mark_seen, delete, or
// move_to:<folder>); the form edits them as a dropdown plus a folder
// field so nobody has to type the move_to: syntax.
function dmarc_parse_filing_action($value, $default_folder) {
    $value = trim((string)$value);
    if ($value === 'mark_seen' || $value === 'delete') {
        return ['action' => $value, 'folder' => $default_folder];
    }
    if (strpos($value, 'move_to:') === 0) {
        $folder = trim(substr($value, 8));
        return ['action' => 'move_to', 'folder' => $folder !== '' ? $folder : $default_folder];
    }
    return ['action' => 'move_to', 'folder' => $default_folder];
}

function dmarc_assemble_filing_action($action, $folder, $default_folder) {
    if ($action === 'mark_seen' || $action === 'delete') {
        return $action;
    }
    // One folder level: strip the action-string delimiter and any path
    // separators so the value stays a single Inbox subfolder name.
    $folder = str_replace([':', '/', '\\'], '', trim((string)$folder));
    return 'move_to:' . ($folder !== '' ? $folder : $default_folder);
}

// Hosted tier: settings whose values are provided by the environment
// (DMARC_<KEY>, e.g. by hosted provisioning) are authoritative — the
// resolver always prefers them over the database, so an editable field
// would accept an edit that silently never takes effect. Those fields
// render read-only with their resolved values, and the save handler
// skips them. Self-hosted installs set none of these variables and see
// no change. The ingestion source itself is never locked: the
// environment only supplies its default, and switching sources (and
// editing the chosen source's own fields) stays available.
function dmarc_settings_env_locked($key) {
    return dmarc_is_env_overridden($key);
}

function dmarc_settings_lock_attr($key, $for_select = false) {
    if (!dmarc_settings_env_locked($key)) {
        return '';
    }
    // <select> and checkbox inputs have no readonly state; disabled
    // fields are not submitted, which is safe because the save handler
    // skips locked keys anyway.
    return $for_select ? ' disabled' : ' readonly';
}

function dmarc_settings_lock_note($key) {
    if (!dmarc_settings_env_locked($key)) {
        return '';
    }
    return '<div class="form-text"><i class="bi bi-lock-fill"></i> Managed by your hosting plan — set by the hosting environment and cannot be changed here.</div>';
}

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    try {
        // Validate CSRF token (panel idiom, cf. domains/index.php)
        if (!isset($_POST['csrf_token']) || $_POST['csrf_token'] !== $_SESSION['admin_csrf_token']) {
            throw new Exception('Invalid security token. Please try again.');
        }

        if ($_POST['action'] === 'create_api_token') {
            if (!hasAdminPermission('manage_admin_users')) {
                throw new Exception('Only super administrators can manage API tokens.');
            }
            $token_name = trim($_POST['token_name'] ?? '');
            if ($token_name === '' || strlen($token_name) > 100) {
                throw new Exception('Give the token a name (up to 100 characters).');
            }
            $plain_token = 'dmc_' . bin2hex(random_bytes(20));
            $stmt = $conn->prepare('INSERT INTO api_tokens (name, token_hash, created_at) VALUES (?, ?, NOW())');
            $hash = hash('sha256', $plain_token);
            $stmt->bind_param('ss', $token_name, $hash);
            $stmt->execute();
            $stmt->close();
            $_SESSION['new_api_token'] = $plain_token;
            $message = 'API token created. Copy it now — it will not be shown again.';
            $message_type = 'success';
        }

        if ($_POST['action'] === 'revoke_api_token') {
            if (!hasAdminPermission('manage_admin_users')) {
                throw new Exception('Only super administrators can manage API tokens.');
            }
            $stmt = $conn->prepare('UPDATE api_tokens SET is_active = 0 WHERE id = ?');
            $token_id = intval($_POST['token_id'] ?? 0);
            $stmt->bind_param('i', $token_id);
            $stmt->execute();
            $stmt->close();
            $message = 'API token revoked.';
            $message_type = 'success';
        }

        if ($_POST['action'] === 'update_settings') {
            $settings_to_update = [
                'site_name' => ['value' => trim($_POST['site_name'] ?? ''), 'type' => 'string'],
                'site_logo_url' => ['value' => trim($_POST['site_logo_url'] ?? ''), 'type' => 'string'],
                'admin_email' => ['value' => trim($_POST['admin_email'] ?? ''), 'type' => 'string'],
                'dmarc_report_email' => ['value' => trim($_POST['dmarc_report_email'] ?? ''), 'type' => 'string'],
                'session_timeout' => ['value' => intval($_POST['session_timeout'] ?? 14400), 'type' => 'integer'],
                'items_per_page' => ['value' => intval($_POST['items_per_page'] ?? 25), 'type' => 'integer'],
                'enable_email_notifications' => ['value' => isset($_POST['enable_email_notifications']) ? 1 : 0, 'type' => 'boolean'],
                'global_notification_email' => ['value' => trim($_POST['global_notification_email'] ?? ''), 'type' => 'string'],
                'notifications_system_errors' => ['value' => isset($_POST['notifications_system_errors']) ? 1 : 0, 'type' => 'boolean'],
                'notifications_security_events' => ['value' => isset($_POST['notifications_security_events']) ? 1 : 0, 'type' => 'boolean'],
                'notifications_daily_summaries' => ['value' => isset($_POST['notifications_daily_summaries']) ? 1 : 0, 'type' => 'boolean'],
                'enable_activity_logging' => ['value' => isset($_POST['enable_activity_logging']) ? 1 : 0, 'type' => 'boolean'],
                // Phase 3.3: instance configuration migrated from the PHP
                // config files (see inc/config_resolver.php). Secret
                // values are handled separately below — an empty field
                // keeps the stored value.
                'app_url' => ['value' => rtrim(trim($_POST['app_url'] ?? ''), '/'), 'type' => 'string'],
                'app_name' => ['value' => trim($_POST['app_name'] ?? ''), 'type' => 'string'],
                'imap_name' => ['value' => trim($_POST['imap_name'] ?? ''), 'type' => 'string'],
                'imap_host' => ['value' => trim($_POST['imap_host'] ?? ''), 'type' => 'string'],
                'imap_encryption' => ['value' => trim($_POST['imap_encryption'] ?? 'ssl'), 'type' => 'string'],
                'imap_novalidate_cert' => ['value' => isset($_POST['imap_novalidate_cert']) ? 1 : 0, 'type' => 'boolean'],
                'imap_username' => ['value' => trim($_POST['imap_username'] ?? ''), 'type' => 'string'],
                'imap_mailbox' => ['value' => trim($_POST['imap_mailbox'] ?? 'INBOX'), 'type' => 'string'],
                // Phase 3.37: ingestion source + Microsoft 365 (Graph)
                'ingestion_source' => ['value' => trim($_POST['ingestion_source'] ?? 'imap'), 'type' => 'string'],
                'ms_tenant_id' => ['value' => trim($_POST['ms_tenant_id'] ?? ''), 'type' => 'string'],
                'ms_client_id' => ['value' => trim($_POST['ms_client_id'] ?? ''), 'type' => 'string'],
                'google_client_id' => ['value' => trim($_POST['google_client_id'] ?? ''), 'type' => 'string'],
                'ms_mailbox_address' => ['value' => trim($_POST['ms_mailbox_address'] ?? ''), 'type' => 'string'],
                'fetcher_when_done' => ['value' => dmarc_assemble_filing_action($_POST['fetcher_when_done_action'] ?? 'move_to', $_POST['fetcher_when_done_folder'] ?? '', 'processed'), 'type' => 'string'],
                'fetcher_when_failed' => ['value' => dmarc_assemble_filing_action($_POST['fetcher_when_failed_action'] ?? 'move_to', $_POST['fetcher_when_failed_folder'] ?? '', 'failed'), 'type' => 'string'],
                'smtp_host' => ['value' => trim($_POST['smtp_host'] ?? ''), 'type' => 'string'],
                'smtp_port' => ['value' => intval($_POST['smtp_port'] ?? 587), 'type' => 'integer'],
                'smtp_encryption' => ['value' => trim($_POST['smtp_encryption'] ?? 'starttls'), 'type' => 'string'],
                'smtp_novalidate_cert' => ['value' => isset($_POST['smtp_novalidate_cert']) ? 1 : 0, 'type' => 'boolean'],
                'smtp_username' => ['value' => trim($_POST['smtp_username'] ?? ''), 'type' => 'string'],
                'smtp_from_email' => ['value' => trim($_POST['smtp_from_email'] ?? ''), 'type' => 'string'],
                'smtp_from_name' => ['value' => trim($_POST['smtp_from_name'] ?? ''), 'type' => 'string'],
                'smtp_reply_to' => ['value' => trim($_POST['smtp_reply_to'] ?? ''), 'type' => 'string'],
                'summary_subject' => ['value' => trim($_POST['summary_subject'] ?? ''), 'type' => 'string'],
                'summary_no_reports_subject' => ['value' => trim($_POST['summary_no_reports_subject'] ?? ''), 'type' => 'string'],
                'summary_send_no_reports_notification' => ['value' => isset($_POST['summary_send_no_reports_notification']) ? 1 : 0, 'type' => 'boolean'],
                'report_retention_days' => ['value' => intval($_POST['report_retention_days'] ?? 0), 'type' => 'integer'],
                'mailbox_retention_days' => ['value' => intval($_POST['mailbox_retention_days'] ?? 14), 'type' => 'integer'],
                'mailbox_failed_retention_days' => ['value' => intval($_POST['mailbox_failed_retention_days'] ?? 0), 'type' => 'integer'],
                'cleaner_mailbox_failed' => ['value' => trim($_POST['cleaner_mailbox_failed'] ?? 'none'), 'type' => 'string'],
                'geoip_download_base' => ['value' => rtrim(trim($_POST['geoip_download_base'] ?? ''), '/'), 'type' => 'string'],
                'turnstile_enabled' => ['value' => isset($_POST['turnstile_enabled']) ? 1 : 0, 'type' => 'boolean'],
                'turnstile_site_key' => ['value' => trim($_POST['turnstile_site_key'] ?? ''), 'type' => 'string'],
                'captcha_provider' => ['value' => in_array(($_POST['captcha_provider'] ?? 'turnstile'), ['turnstile', 'recaptcha'], true) ? $_POST['captcha_provider'] : 'turnstile', 'type' => 'string'],
                'recaptcha_site_key' => ['value' => trim($_POST['recaptcha_site_key'] ?? ''), 'type' => 'string'],
                'debug_fetch_reports' => ['value' => isset($_POST['debug_fetch_reports']) ? 1 : 0, 'type' => 'boolean'],
                'debug_summary_report' => ['value' => isset($_POST['debug_summary_report']) ? 1 : 0, 'type' => 'boolean'],
                'debug_cleanup_reports' => ['value' => isset($_POST['debug_cleanup_reports']) ? 1 : 0, 'type' => 'boolean']
            ];
            
            // Environment-locked fields render readonly/disabled, so a
            // disabled control submits nothing and a readonly one may
            // submit a stale copy. Validate (and skip saving) the
            // resolved environment value, never the posted one.
            $db_settings_post = dmarc_load_db_settings($conn);
            foreach (array_keys($settings_to_update) as $locked_key) {
                if ($locked_key !== 'ingestion_source' && dmarc_settings_env_locked($locked_key)) {
                    $settings_to_update[$locked_key]['value'] = dmarc_resolve_key($locked_key, $db_settings_post);
                }
            }

            // Validate settings
            if (empty($settings_to_update['site_name']['value'])) {
                throw new Exception('Site name is required.');
            }
            
            if (empty($settings_to_update['admin_email']['value']) || !filter_var($settings_to_update['admin_email']['value'], FILTER_VALIDATE_EMAIL)) {
                throw new Exception('Valid admin email is required.');
            }

            if (empty($settings_to_update['dmarc_report_email']['value']) || !filter_var($settings_to_update['dmarc_report_email']['value'], FILTER_VALIDATE_EMAIL)) {
                throw new Exception('Valid DMARC reporting email is required.');
            }

            if (empty($settings_to_update['global_notification_email']['value']) || !filter_var($settings_to_update['global_notification_email']['value'], FILTER_VALIDATE_EMAIL)) {
                throw new Exception('Valid global notification email is required.');
            }
            
            if ($settings_to_update['session_timeout']['value'] < 1800 || $settings_to_update['session_timeout']['value'] > 86400) {
                throw new Exception('Session timeout must be between 30 minutes and 24 hours.');
            }
            
            if ($settings_to_update['items_per_page']['value'] < 10 || $settings_to_update['items_per_page']['value'] > 100) {
                throw new Exception('Items per page must be between 10 and 100.');
            }

            // Phase 3.3 instance-configuration validation
            if (empty($settings_to_update['app_url']['value']) || !filter_var($settings_to_update['app_url']['value'], FILTER_VALIDATE_URL)) {
                throw new Exception('Valid application URL is required.');
            }

            if (empty($settings_to_update['app_name']['value'])) {
                throw new Exception('Application name is required.');
            }

            if (!in_array($settings_to_update['imap_encryption']['value'], ['ssl', 'starttls', 'none'], true)) {
                throw new Exception('IMAP encryption must be ssl, starttls or none.');
            }

            if (!in_array($settings_to_update['ingestion_source']['value'], ['imap', 'microsoft', 'gmail'], true)) {
                throw new Exception('Ingestion source must be IMAP, Microsoft 365 or Gmail.');
            }

            if ($settings_to_update['ingestion_source']['value'] === 'imap' && empty($settings_to_update['imap_username']['value'])) {
                throw new Exception('IMAP username is required.');
            }

            if ($settings_to_update['ingestion_source']['value'] === 'microsoft'
                && (empty($settings_to_update['ms_tenant_id']['value']) || empty($settings_to_update['ms_client_id']['value']))) {
                throw new Exception('Microsoft 365 ingestion needs the app registration tenant ID and client ID (see the instructions in the Report Mailbox card).');
            }

            if ($settings_to_update['ingestion_source']['value'] === 'gmail'
                && empty($settings_to_update['google_client_id']['value'])) {
                throw new Exception('Gmail ingestion needs the Google Cloud OAuth client ID (see the instructions in the Report Mailbox card).');
            }

            if (empty($settings_to_update['fetcher_when_done']['value']) || empty($settings_to_update['fetcher_when_failed']['value'])) {
                throw new Exception('Fetcher message actions are required (e.g. move_to:processed, mark_seen or delete).');
            }

            if ($settings_to_update['smtp_port']['value'] < 1 || $settings_to_update['smtp_port']['value'] > 65535) {
                throw new Exception('SMTP port must be between 1 and 65535.');
            }

            if (!in_array($settings_to_update['smtp_encryption']['value'], ['starttls', 'ssl', 'none'], true)) {
                throw new Exception('SMTP encryption must be starttls, ssl or none.');
            }

            if (empty($settings_to_update['smtp_from_email']['value']) || !filter_var($settings_to_update['smtp_from_email']['value'], FILTER_VALIDATE_EMAIL)) {
                throw new Exception('Valid SMTP from email is required.');
            }

            if (!empty($settings_to_update['smtp_reply_to']['value']) && !filter_var($settings_to_update['smtp_reply_to']['value'], FILTER_VALIDATE_EMAIL)) {
                throw new Exception('SMTP reply-to must be a valid email address or empty.');
            }

            if (empty($settings_to_update['summary_subject']['value']) || empty($settings_to_update['summary_no_reports_subject']['value'])) {
                throw new Exception('Summary email subjects are required.');
            }

            if ($settings_to_update['report_retention_days']['value'] < 0 || $settings_to_update['report_retention_days']['value'] > 3650) {
                throw new Exception('Report retention must be 0 (keep all history forever) or between 1 and 3650 days.');
            }

            if ($settings_to_update['mailbox_retention_days']['value'] < 0 || $settings_to_update['mailbox_retention_days']['value'] > 3650) {
                throw new Exception('Mailbox cleanup age must be between 0 and 3650 days.');
            }

            if ($settings_to_update['mailbox_failed_retention_days']['value'] < 0 || $settings_to_update['mailbox_failed_retention_days']['value'] > 3650) {
                throw new Exception('Failed-folder retention must be 0 (same as processed-email cleanup) or between 1 and 3650 days.');
            }
            if (!in_array($settings_to_update['cleaner_mailbox_failed']['value'], ['none', 'seen', 'any'], true)) {
                throw new Exception('Failed-folder cleanup must be none, seen or any.');
            }

            if (empty($settings_to_update['geoip_download_base']['value']) || !filter_var($settings_to_update['geoip_download_base']['value'], FILTER_VALIDATE_URL)) {
                throw new Exception('Valid GeoIP download base URL is required.');
            }

            // Update each setting (environment-managed keys are skipped:
            // the environment is authoritative for them, and persisting
            // a posted value would desync the stored copy.
            // ingestion_source is exempt: the environment only supplies
            // its default, and the source switch must stay effective)
            foreach ($settings_to_update as $key => $data) {
                if ($key !== 'ingestion_source' && dmarc_settings_env_locked($key)) {
                    continue;
                }
                $stmt = $conn->prepare("
                    INSERT INTO admin_settings (setting_key, setting_value, setting_type, updated_at) 
                    VALUES (?, ?, ?, NOW())
                    ON DUPLICATE KEY UPDATE 
                    setting_value = VALUES(setting_value), 
                    setting_type = VALUES(setting_type),
                    updated_at = NOW()
                ");
                $stmt->bind_param('sss', $key, $data['value'], $data['type']);
                $stmt->execute();
            }

            // Secret settings (Phase 3.3): the form never echoes stored
            // secrets, so an empty field means "keep the current value";
            // only a non-empty submission replaces it.
            foreach (['imap_password', 'smtp_password', 'turnstile_secret_key', 'recaptcha_secret_key', 'ms_client_secret', 'ms_refresh_token', 'ms_access_token', 'google_client_secret', 'google_refresh_token', 'google_access_token'] as $secret_key) {
                $secret_value = $_POST[$secret_key] ?? '';
                if (is_string($secret_value) && $secret_value !== '' && !dmarc_settings_env_locked($secret_key)) {
                    $secret_type = 'string';
                    $stmt = $conn->prepare("
                        INSERT INTO admin_settings (setting_key, setting_value, setting_type, updated_at)
                        VALUES (?, ?, ?, NOW())
                        ON DUPLICATE KEY UPDATE
                        setting_value = VALUES(setting_value),
                        setting_type = VALUES(setting_type),
                        updated_at = NOW()
                    ");
                    $stmt->bind_param('sss', $secret_key, $secret_value, $secret_type);
                    $stmt->execute();
                }
            }

            // Logo upload (stored in the database, served by /logo.php).
            // An uploaded logo takes precedence over the Logo URL setting.
            if (dmarc_settings_env_locked('site_logo_url')) {
                // Logo is environment-managed; ignore upload/removal.
            } elseif (!empty($_POST['remove_site_logo'])) {
                $conn->query("DELETE FROM site_assets WHERE asset_key = 'logo'");
            } elseif (isset($_FILES['site_logo_file']) && $_FILES['site_logo_file']['error'] !== UPLOAD_ERR_NO_FILE) {
                if ($_FILES['site_logo_file']['error'] !== UPLOAD_ERR_OK) {
                    throw new Exception('Logo upload failed (error ' . $_FILES['site_logo_file']['error'] . ').');
                }
                if ($_FILES['site_logo_file']['size'] > 524288) {
                    throw new Exception('Logo image is too large (maximum 512 KB).');
                }
                $logo_mime = (new finfo(FILEINFO_MIME_TYPE))->file($_FILES['site_logo_file']['tmp_name']);
                $logo_exts = ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/svg+xml'];
                if (!in_array($logo_mime, $logo_exts, true)) {
                    throw new Exception('Logo must be a PNG, JPG, GIF, WebP, or SVG image.');
                }
                $logo_data = file_get_contents($_FILES['site_logo_file']['tmp_name']);
                $stmt = $conn->prepare("INSERT INTO site_assets (asset_key, mime_type, data) VALUES ('logo', ?, ?) ON DUPLICATE KEY UPDATE mime_type = VALUES(mime_type), data = VALUES(data)");
                $null = null;
                $stmt->bind_param('sb', $logo_mime, $null);
                $stmt->send_long_data(1, $logo_data);
                $stmt->execute();
            }

            // Log the activity
            logAdminActivity($_SESSION['admin_id'], 'settings_updated', 'system', null, 'Updated system settings');
            
            $message = 'Settings updated successfully.';
            $message_type = 'success';
        }
    } catch (Exception $e) {
        $message = $e->getMessage();
        $message_type = 'danger';
    }
}

// Flash message from the Microsoft connect flow (Phase 3.37): the OAuth
// callback redirects back here with the outcome in the session.
if (!empty($_SESSION['ms_flash']) && $message === '') {
    $message = $_SESSION['ms_flash']['text'];
    $message_type = $_SESSION['ms_flash']['type'];
    unset($_SESSION['ms_flash']);
}
if (!empty($_SESSION['google_flash']) && $message === '') {
    $message = $_SESSION['google_flash']['text'];
    $message_type = $_SESSION['google_flash']['type'];
    unset($_SESSION['google_flash']);
}

// Get current settings
// API tokens (super_admin only — the same gate as user management)
$api_tokens = [];
$can_manage_tokens = hasAdminPermission('manage_admin_users');
if ($can_manage_tokens) {
    $api_tokens = $conn->query('SELECT id, name, created_at, last_used_at, is_active FROM api_tokens ORDER BY created_at DESC')->fetch_all(MYSQLI_ASSOC);
}

$settings = [];
$settings_query = "SELECT setting_key, setting_value, setting_type FROM admin_settings";
$settings_result = $conn->query($settings_query);

if ($settings_result) {
    while ($row = $settings_result->fetch_assoc()) {
        $value = $row['setting_value'];
        
        // Convert based on type
        switch ($row['setting_type']) {
            case 'integer':
                $value = intval($value);
                break;
            case 'boolean':
                $value = (bool)$value;
                break;
        }
        
        $settings[$row['setting_key']] = $value;
    }
}

// Whether a logo image has been uploaded (it takes precedence over the URL)
$logo_uploaded = false;
try {
    $logo_check = $conn->query("SELECT 1 FROM site_assets WHERE asset_key = 'logo' LIMIT 1");
    $logo_uploaded = $logo_check && $logo_check->num_rows > 0;
} catch (Exception $e) {
    $logo_uploaded = false;
}

// Default values if settings don't exist
$defaults = [
    'site_name' => 'DMARCConsole',
    'site_logo_url' => '',
    'admin_email' => 'admin@spoofmon.com',
    'dmarc_report_email' => '',
    'session_timeout' => 14400, // 4 hours
    'items_per_page' => 25,
    'enable_email_notifications' => true,
    'global_notification_email' => 'admin@spoofmon.com',
    'notifications_system_errors' => true,
    'notifications_security_events' => true,
    'notifications_daily_summaries' => false,
    'enable_activity_logging' => true,
    // Phase 3.3 instance configuration (mirrors inc/config_resolver.php)
    'app_url' => '',
    'app_name' => 'DMARC Reporting Service',
    'imap_name' => 'DMARC Reports Mailbox',
    'imap_host' => '',
    'imap_encryption' => 'ssl',
    'imap_novalidate_cert' => false,
    'imap_username' => '',
    'imap_mailbox' => 'INBOX',
    // Phase 3.37 ingestion source + Microsoft 365 (Graph)
    'ingestion_source' => 'imap',
    'ms_tenant_id' => '',
    'ms_client_id' => '',
    'ms_account' => '',
    'google_client_id' => '',
    'google_account' => '',
    'ms_mailbox_address' => '',
    'fetcher_when_done' => 'move_to:processed',
    'fetcher_when_failed' => 'move_to:failed',
    'smtp_host' => 'localhost',
    'smtp_port' => 587,
    'smtp_encryption' => 'starttls',
    'smtp_novalidate_cert' => false,
    'smtp_username' => '',
    'smtp_from_email' => '',
    'smtp_from_name' => 'DMARCConsole',
    'smtp_reply_to' => '',
    'summary_subject' => 'DMARCConsole Report - {period} ({start_date} to {end_date})',
    'summary_no_reports_subject' => 'DMARC Report - No Data Available for {period} ({start_date} to {end_date})',
    'summary_send_no_reports_notification' => true,
    'report_retention_days' => 0,
    'mailbox_retention_days' => 14,
    'mailbox_failed_retention_days' => 0,
    'cleaner_mailbox_failed' => 'none',
    'geoip_download_base' => 'https://github.com/P3TERX/GeoLite.mmdb/raw/download',
    'turnstile_enabled' => false,
    'turnstile_site_key' => '',
    'captcha_provider' => 'turnstile',
    'recaptcha_site_key' => '',
    'debug_fetch_reports' => false,
    'debug_summary_report' => false,
    'debug_cleanup_reports' => false
];

foreach ($defaults as $key => $default_value) {
    if (!isset($settings[$key])) {
        $settings[$key] = $default_value;
    }
}

// Environment-provided values win over the database everywhere else in
// the app (inc/config_resolver.php); render the resolved values here
// too, so the form shows the configuration the instance actually uses
// instead of stored seed values the environment overrides.
$db_settings_for_resolve = dmarc_load_db_settings($conn);
foreach (dmarc_config_map() as $resolved_key => $resolved_meta) {
    if (!empty($resolved_meta['secret'])) {
        continue; // secrets are never rendered (see $secret_set below)
    }
    if (dmarc_is_env_overridden($resolved_key)) {
        $settings[$resolved_key] = dmarc_resolve_key($resolved_key, $db_settings_for_resolve);
    }
}

// Secret settings are never echoed into the page: record only whether a
// value is currently stored, then drop the values themselves.
$secret_set = [];
foreach (['imap_password', 'smtp_password', 'turnstile_secret_key', 'recaptcha_secret_key', 'ms_client_secret', 'ms_refresh_token', 'ms_access_token', 'google_client_secret', 'google_refresh_token', 'google_access_token'] as $secret_key) {
    $secret_set[$secret_key] = !empty($settings[$secret_key]) || dmarc_is_env_overridden($secret_key);
    unset($settings[$secret_key]);
}

include '../inc/header.php';
?>

<!-- Alert Container -->
<div id="alert-container">
<?php if (!empty($message)): ?>
    <div class="alert alert-<?php echo htmlspecialchars($message_type); ?> alert-dismissible fade show alert-auto-dismiss" role="alert">
        <?php echo htmlspecialchars($message); ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
<?php endif; ?>
</div>

<?php if (!empty($_SESSION['new_api_token'])): ?>
    <div class="alert alert-warning" role="alert">
        <strong>Your new API token:</strong>
        <code class="user-select-all"><?php echo htmlspecialchars($_SESSION['new_api_token']); ?></code><br>
        <small>Store it somewhere safe — this is the only time it is shown. Anyone with this token can read report data and add domains and recipients.</small>
    </div>
    <?php unset($_SESSION['new_api_token']); ?>
<?php endif; ?>

<div class="container-fluid">
    <div class="row">
        <div class="col-12">
            <form method="POST" id="settingsForm" enctype="multipart/form-data">
            <!-- General Settings -->
            <div class="card mb-4">
                <div class="card-header">
                    <h5 class="card-title mb-0">
                        <i class="bi bi-gear me-2"></i>General Settings
                    </h5>
                </div>
                <div class="card-body">
                        <input type="hidden" name="action" value="update_settings">
                        <?php echo csrfTokenField(); ?>
                        
                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="site_name" class="form-label">Site Name</label>
                                    <input type="text" class="form-control" id="site_name" name="site_name"<?php echo dmarc_settings_lock_attr('site_name'); ?> 
                                           value="<?php echo htmlspecialchars($settings['site_name']); ?>" required>
                                    <div class="form-text">Your brand name, shown in the panel, on the login page, and in outgoing emails.</div>
                                    <?php echo dmarc_settings_lock_note('site_name'); ?>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="admin_email" class="form-label">Admin Email</label>
                                    <input type="email" class="form-control" id="admin_email" name="admin_email" 
                                           value="<?php echo htmlspecialchars($settings['admin_email']); ?>" required>
                                    <div class="form-text">Email for system notifications and alerts.</div>
                                </div>
                            </div>
                        </div>
                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="site_logo_url" class="form-label">Logo URL</label>
                                    <input type="url" class="form-control" id="site_logo_url" name="site_logo_url"<?php echo dmarc_settings_lock_attr('site_logo_url'); ?>
                                           value="<?php echo htmlspecialchars($settings['site_logo_url'] ?? ''); ?>" placeholder="https://example.com/logo.png">
                                    <div class="form-text">Full URL to your logo image, shown in the panel header, on the login page, and in emails. Leave empty for the built-in logo. The panel header is dark blue, so a light or white logo works best there.</div>
                                    <?php echo dmarc_settings_lock_note('site_logo_url'); ?>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="site_logo_file" class="form-label">Logo Upload</label>
                                    <input type="file" class="form-control" id="site_logo_file" name="site_logo_file" accept="image/png,image/jpeg,image/gif,image/webp,image/svg+xml"<?php echo dmarc_settings_lock_attr('site_logo_url', true); ?>>
                                    <div class="form-text">Or upload an image instead (PNG, JPG, GIF, WebP, or SVG, max 512 KB). It is stored in the database — no external hosting needed — and takes precedence over the URL above.</div>
                                    <?php if ($logo_uploaded): ?>
                                    <div class="mt-2 d-flex align-items-center gap-3">
                                        <span class="d-inline-block p-2 rounded" style="background:#446e9b;"><img src="/logo.php" alt="Uploaded logo" style="max-height:32px;"></span>
                                        <label class="form-check-label"><input type="checkbox" class="form-check-input me-1" name="remove_site_logo" value="1"> Remove uploaded logo</label>
                                    </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                        
                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="dmarc_report_email" class="form-label">DMARC Reporting Email</label>
                                    <input type="email" class="form-control" id="dmarc_report_email" name="dmarc_report_email"<?php echo dmarc_settings_lock_attr('dmarc_report_email'); ?>
                                           value="<?php echo htmlspecialchars($settings['dmarc_report_email']); ?>" required>
                                    <div class="form-text">The address this instance's domains should send DMARC reports to &mdash; the <code>rua</code>/<code>ruf</code> target published in their DMARC records. The domain DNS checker validates each domain's DMARC record against this address.</div>
                                    <?php echo dmarc_settings_lock_note('dmarc_report_email'); ?>
                                </div>
                            </div>
                        </div>

                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="session_timeout" class="form-label">Session Timeout (seconds)</label>
                                    <input type="number" class="form-control" id="session_timeout" name="session_timeout" 
                                           value="<?php echo $settings['session_timeout']; ?>" min="1800" max="86400" required>
                                    <div class="form-text">Admin session timeout (30 minutes to 24 hours).</div>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="items_per_page" class="form-label">Items Per Page</label>
                                    <input type="number" class="form-control" id="items_per_page" name="items_per_page" 
                                           value="<?php echo $settings['items_per_page']; ?>" min="10" max="100" required>
                                    <div class="form-text">Default number of items shown in lists (10-100).</div>
                                </div>
                            </div>
                        </div>
                        
                        <h6 class="mb-3 text-secondary">System Options</h6>
                        
                        <div class="mb-3">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" id="enable_activity_logging" 
                                       name="enable_activity_logging" <?php echo $settings['enable_activity_logging'] ? 'checked' : ''; ?>>
                                <label class="form-check-label" for="enable_activity_logging">
                                    Enable Activity Logging
                                </label>
                                <div class="form-text">Log all admin actions for audit trail.</div>
                            </div>
                        </div>
                        
                        
                        
                </div>
            </div>

            <!-- Application (Phase 3.3: formerly admin/inc/config.php constants) -->
            <div class="card mb-4">
                <div class="card-header">
                    <h5 class="card-title mb-0">
                        <i class="bi bi-window me-2"></i>Application
                    </h5>
                </div>
                <div class="card-body">
                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="app_url" class="form-label">Application URL</label>
                                <input type="url" class="form-control" id="app_url" name="app_url"<?php echo dmarc_settings_lock_attr('app_url'); ?>
                                       value="<?php echo htmlspecialchars($settings['app_url']); ?>" required>
                                <div class="form-text">Public URL of this admin panel. Used for links in notification and summary emails.</div>
                                    <?php echo dmarc_settings_lock_note('app_url'); ?>
                            </div>
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="app_name" class="form-label">Application Name</label>
                                <input type="text" class="form-control" id="app_name" name="app_name"<?php echo dmarc_settings_lock_attr('app_name'); ?>
                                       value="<?php echo htmlspecialchars($settings['app_name']); ?>" required>
                                <div class="form-text">Product name used where the panel identifies the application itself.</div>
                                    <?php echo dmarc_settings_lock_note('app_name'); ?>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Report Mailbox — Ingestion Source (Phase 3.37) -->
            <div class="card mb-4">
                <div class="card-header">
                    <h5 class="card-title mb-0">
                        <i class="bi bi-cloud-arrow-down me-2"></i>Report Mailbox — Ingestion Source
                    </h5>
                </div>
                <div class="card-body">
                    <div class="mb-3">
                        <label for="ingestion_source" class="form-label">Ingestion Source</label>
                        <select class="form-select" id="ingestion_source" name="ingestion_source">
                            <option value="imap" <?php echo $settings['ingestion_source'] === 'imap' ? 'selected' : ''; ?>>IMAP mailbox</option>
                            <option value="microsoft" <?php echo $settings['ingestion_source'] === 'microsoft' ? 'selected' : ''; ?>>Microsoft 365 mailbox (Graph API)</option>
                            <option value="gmail" <?php echo $settings['ingestion_source'] === 'gmail' ? 'selected' : ''; ?>>Gmail mailbox (Gmail API)</option>
                        </select>
                        <div class="form-text">The report fetcher reads <strong>only</strong> the selected source on each run. Whichever source you use, the mailbox it reads must be the address your domains' DMARC <code>rua</code> (and TLS-RPT) records point at.</div>
                    </div>

                    <h6 class="mt-2 mb-2">Filing actions (all sources)</h6>
                    <?php
                    $done_filing = dmarc_parse_filing_action($settings['fetcher_when_done'], 'processed');
                    $failed_filing = dmarc_parse_filing_action($settings['fetcher_when_failed'], 'failed');
                    ?>
                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="fetcher_when_done_action" class="form-label">After Successful Processing</label>
                                <select class="form-select" id="fetcher_when_done_action" name="fetcher_when_done_action"<?php echo dmarc_settings_lock_attr('fetcher_when_done', true); ?>>
                                    <option value="mark_seen"<?php echo $done_filing['action'] === 'mark_seen' ? ' selected' : ''; ?>>Mark as seen</option>
                                    <option value="delete"<?php echo $done_filing['action'] === 'delete' ? ' selected' : ''; ?>>Move to Trash</option>
                                    <option value="move_to"<?php echo $done_filing['action'] === 'move_to' ? ' selected' : ''; ?>>Move to folder</option>
                                </select>
                            </div>
                            <div class="mb-3" id="fetcher_when_done_folder_wrap">
                                <label for="fetcher_when_done_folder" class="form-label">Folder Name</label>
                                <input type="text" class="form-control" id="fetcher_when_done_folder" name="fetcher_when_done_folder"<?php echo dmarc_settings_lock_attr('fetcher_when_done'); ?>
                                       value="<?php echo htmlspecialchars($done_filing['folder']); ?>">
                                <div class="form-text">A subfolder of the report mailbox's Inbox — created automatically the first time it's needed.</div>
                                    <?php echo dmarc_settings_lock_note('fetcher_when_done'); ?>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="fetcher_when_failed_action" class="form-label">After Failed Processing</label>
                                <select class="form-select" id="fetcher_when_failed_action" name="fetcher_when_failed_action"<?php echo dmarc_settings_lock_attr('fetcher_when_failed', true); ?>>
                                    <option value="mark_seen"<?php echo $failed_filing['action'] === 'mark_seen' ? ' selected' : ''; ?>>Mark as seen</option>
                                    <option value="delete"<?php echo $failed_filing['action'] === 'delete' ? ' selected' : ''; ?>>Move to Trash</option>
                                    <option value="move_to"<?php echo $failed_filing['action'] === 'move_to' ? ' selected' : ''; ?>>Move to folder</option>
                                </select>
                            </div>
                            <div class="mb-3" id="fetcher_when_failed_folder_wrap">
                                <label for="fetcher_when_failed_folder" class="form-label">Folder Name</label>
                                <input type="text" class="form-control" id="fetcher_when_failed_folder" name="fetcher_when_failed_folder"<?php echo dmarc_settings_lock_attr('fetcher_when_failed'); ?>
                                       value="<?php echo htmlspecialchars($failed_filing['folder']); ?>">
                                <div class="form-text">A subfolder of the report mailbox's Inbox — created automatically the first time it's needed.</div>
                                <?php echo dmarc_settings_lock_note('fetcher_when_failed'); ?>
                            </div>
                        </div>
                    </div>
                    <script>
                    document.addEventListener('DOMContentLoaded', function () {
                        function wireFiling(actionId, wrapId) {
                            var sel = document.getElementById(actionId);
                            var wrap = document.getElementById(wrapId);
                            if (!sel || !wrap) return;
                            function apply() { wrap.style.display = sel.value === 'move_to' ? '' : 'none'; }
                            sel.addEventListener('change', apply);
                            apply();
                        }
                        wireFiling('fetcher_when_done_action', 'fetcher_when_done_folder_wrap');
                        wireFiling('fetcher_when_failed_action', 'fetcher_when_failed_folder_wrap');
                    });
                    </script>

                    <div id="ms-config">
                    <hr>
                    <h6 class="mb-2"><i class="bi bi-microsoft me-2"></i>Microsoft 365 (Graph API)</h6>
                    <p class="mb-2">DMARCConsole reads the report mailbox through Microsoft Graph, so the mailbox needs no IMAP and no password stored here — you register an app in your own Microsoft tenant once, then sign in. Setup, in order:</p>
                    <ol class="mb-3">
                        <li>In the <strong>Microsoft Entra admin center</strong> (entra.microsoft.com), open <strong>Identity → Applications → App registrations → New registration</strong>. Name it <code>DMARCConsole</code> and choose <strong>Accounts in this organizational directory only (single tenant)</strong>.</li>
                        <li>For the redirect URI, choose platform <strong>Web</strong> and enter exactly:<br>
                            <code><?php echo htmlspecialchars(rtrim($settings['app_url'], '/')); ?>/oauth/microsoft_callback.php</code></li>
                        <li>Open <strong>API permissions → Add a permission → Microsoft Graph → Delegated permissions</strong> and add <code>Mail.ReadWrite</code>, <code>Mail.ReadWrite.Shared</code> and <code>offline_access</code>. Then choose <strong>Grant admin consent</strong> for your tenant. (<code>Mail.ReadWrite.Shared</code> is what allows reading <em>and filing</em> in a shared mailbox — see the Report Mailbox Address field below; the read-only <code>Mail.Read.Shared</code> variant is not enough.)</li>
                        <li>Open <strong>Certificates &amp; secrets → New client secret</strong> (24 months) and copy the secret <strong>Value</strong> — it is shown only once.</li>
                        <li>From the app's <strong>Overview</strong> page, copy the <strong>Application (client) ID</strong> and <strong>Directory (tenant) ID</strong> into the fields below, click the floating <strong>Save Settings</strong> button (bottom right of the page), then click <strong>Connect</strong> to sign in as the report mailbox. Connect uses the <em>saved</em> values, so save first whenever you change the fields above.</li>
                    </ol>
                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="ms_tenant_id" class="form-label">Directory (Tenant) ID</label>
                                <input type="text" class="form-control" id="ms_tenant_id" name="ms_tenant_id"<?php echo dmarc_settings_lock_attr('ms_tenant_id'); ?>
                                       value="<?php echo htmlspecialchars($settings['ms_tenant_id']); ?>" placeholder="00000000-0000-0000-0000-000000000000">
                            </div>
                                    <?php echo dmarc_settings_lock_note('ms_tenant_id'); ?>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="ms_client_id" class="form-label">Application (Client) ID</label>
                                <input type="text" class="form-control" id="ms_client_id" name="ms_client_id"<?php echo dmarc_settings_lock_attr('ms_client_id'); ?>
                                       value="<?php echo htmlspecialchars($settings['ms_client_id']); ?>" placeholder="00000000-0000-0000-0000-000000000000">
                            </div>
                                    <?php echo dmarc_settings_lock_note('ms_client_id'); ?>
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="ms_client_secret" class="form-label">Client Secret Value</label>
                                <input type="password" class="form-control" id="ms_client_secret" name="ms_client_secret"<?php echo dmarc_settings_lock_attr('ms_client_secret'); ?>
                                       value="" autocomplete="new-password" placeholder="Leave blank to keep current secret">
                                <div class="form-text"><?php echo $secret_set['ms_client_secret'] ? 'A client secret is currently set. ' : 'No client secret is currently set. '; ?>Enter a new one only to change it.</div>
                                    <?php echo dmarc_settings_lock_note('ms_client_secret'); ?>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label class="form-label">Connection</label>
                                <div>
                                <?php if (!empty($secret_set['ms_refresh_token'])): ?>
                                    <span class="badge bg-success">Connected</span>
                                    <?php if (!empty($settings['ms_account'])): ?>
                                        <span class="ms-1">as <?php echo htmlspecialchars($settings['ms_account']); ?></span>
                                    <?php endif; ?>
                                    <a class="btn btn-outline-danger btn-sm ms-2" href="/oauth/microsoft_callback.php?action=disconnect&amp;token=<?php echo htmlspecialchars($_SESSION['admin_csrf_token']); ?>" onclick="return confirm('Disconnect the Microsoft 365 mailbox? Stored tokens will be removed.');">Disconnect</a>
                                <?php else: ?>
                                    <span class="badge bg-secondary">Not connected</span>
                                    <a class="btn btn-primary btn-sm ms-2" href="/oauth/microsoft_callback.php?action=start">Connect Microsoft 365 Mailbox</a>
                                    <div class="form-text mt-1">Connect uses the saved tenant ID, client ID and secret — if you just typed them, Save Settings first.</div>
                                <?php endif; ?>
                                </div>
                                <div class="form-text">Sign in with a licensed user. Leave the Report Mailbox Address blank to use that user's own mailbox, or fill it in to read a shared mailbox the user has access to.</div>
                            </div>
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="ms_mailbox_address" class="form-label">Report Mailbox Address (optional)</label>
                                <input type="text" class="form-control" id="ms_mailbox_address" name="ms_mailbox_address"<?php echo dmarc_settings_lock_attr('ms_mailbox_address'); ?>
                                       value="<?php echo htmlspecialchars($settings['ms_mailbox_address']); ?>" placeholder="dmarc@yourcompany.com">
                                <div class="form-text">Leave blank to read the signed-in user's own mailbox. To read a <strong>shared mailbox</strong> instead, enter its address here and sign in as a user who has access to it (for example Full Access, granted in the Exchange admin center). The shared mailbox itself never signs in.</div>
                                    <?php echo dmarc_settings_lock_note('ms_mailbox_address'); ?>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label class="form-label">How filing works</label>
                                <div class="form-text">Unread messages in the mailbox's Inbox are processed on each fetcher run, then filed using the Filing actions at the top of this card (by default, moved into subfolders named <code>processed</code> and <code>failed</code> under the Inbox).</div>
                            </div>
                        </div>
                    </div>
                    </div>
                    <div id="gg-config">
                    <hr>
                    <h6 class="mb-2"><i class="bi bi-google me-2"></i>Gmail (Gmail API)</h6>
                    <p class="mb-2">DMARCConsole reads the report mailbox through the Gmail API, so the mailbox needs no IMAP and no password stored here — you create a free Google Cloud project and OAuth client in your own Google account once, then sign in. Setup, in order:</p>
                    <ol class="mb-3">
                        <li>In the <strong>Google Cloud Console</strong> (console.cloud.google.com), sign in as the Gmail account that will receive the reports. Create a project — the project picker at the top, then <strong>New Project</strong> — and name it <code>DMARCConsole</code>.</li>
                        <li>With that project selected, open <strong>APIs &amp; Services → Library</strong>, search for <strong>Gmail API</strong>, and click <strong>Enable</strong>.</li>
                        <li>Configure the consent screen in the <strong>Google Auth Platform</strong> (the pages in its left-hand menu): on <strong>Branding</strong>, set the app name to <code>DMARCConsole</code> and your Gmail address as both the support email and the developer contact email; on <strong>Audience</strong>, the user type is <strong>External</strong>.</li>
                        <li>On the <strong>Data Access</strong> page, choose <strong>Add or remove scopes</strong> and add <code>https://www.googleapis.com/auth/gmail.modify</code> (the manual-add field at the bottom of the panel) — that covers reading reports, filing them under labels, and moving them to the trash. DMARCConsole never asks for permanent-delete access to your mail. <strong>Save this page before continuing</strong> — if the scope is not saved here, Google quietly grants only basic sign-in access when you connect, and the fetcher then fails with "insufficient authentication scopes". The rest of that page is Google's <em>verification</em> application — a justification, a demo video — which is optional and unnecessary for a self-hosted install: leave it blank and just Save.</li>
                        <li>On the <strong>Clients</strong> page, choose <strong>Create client</strong>: type <strong>Web application</strong>, name it <code>DMARCConsole</code>, and under <strong>Authorized redirect URIs</strong> enter exactly:<br>
                            <code><?php echo htmlspecialchars(rtrim($settings['app_url'], '/')); ?>/oauth/google_callback.php</code></li>
                        <li>Copy the <strong>Client ID</strong> and <strong>Client secret</strong> into the fields below, click the floating <strong>Save Settings</strong> button (bottom right of the page), then click <strong>Connect</strong> and sign in as the report Gmail account. Connect uses the <em>saved</em> values, so save first whenever you change the fields above.</li>
                        <li>One Google quirk: while the app is in <strong>Testing</strong> status, Google expires the connection every 7 days. On the <strong>Audience</strong> page, choose <strong>Publish app</strong> — Google first requires an <strong>Application home page</strong> and a <strong>privacy policy link</strong> on the Branding page (your product website's home and privacy pages are fine). Since you're the only user, you just click through Google's "unverified app" warning when connecting, and the connection then lasts.</li>
                    </ol>
                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="google_client_id" class="form-label">Client ID</label>
                                <input type="text" class="form-control" id="google_client_id" name="google_client_id"<?php echo dmarc_settings_lock_attr('google_client_id'); ?>
                                       value="<?php echo htmlspecialchars($settings['google_client_id']); ?>" placeholder="1234567890-abc123.apps.googleusercontent.com">
                            </div>
                                    <?php echo dmarc_settings_lock_note('google_client_id'); ?>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="google_client_secret" class="form-label">Client Secret</label>
                                <input type="password" class="form-control" id="google_client_secret" name="google_client_secret"<?php echo dmarc_settings_lock_attr('google_client_secret'); ?>
                                       value="" autocomplete="new-password" placeholder="Leave blank to keep current secret">
                                <div class="form-text"><?php echo $secret_set['google_client_secret'] ? 'A client secret is currently set. ' : 'No client secret is currently set. '; ?>Enter a new one only to change it.</div>
                                    <?php echo dmarc_settings_lock_note('google_client_secret'); ?>
                            </div>
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label class="form-label">Connection</label>
                                <div>
                                <?php if (!empty($secret_set['google_refresh_token'])): ?>
                                    <span class="badge bg-success">Connected</span>
                                    <?php if (!empty($settings['google_account'])): ?>
                                        <span class="ms-1">as <?php echo htmlspecialchars($settings['google_account']); ?></span>
                                    <?php endif; ?>
                                    <a class="btn btn-outline-danger btn-sm ms-2" href="/oauth/google_callback.php?action=disconnect&amp;token=<?php echo htmlspecialchars($_SESSION['admin_csrf_token']); ?>" onclick="return confirm('Disconnect the Gmail mailbox? Stored tokens will be removed.');">Disconnect</a>
                                <?php else: ?>
                                    <span class="badge bg-secondary">Not connected</span>
                                    <a class="btn btn-primary btn-sm ms-2" href="/oauth/google_callback.php?action=start">Connect Gmail Mailbox</a>
                                    <div class="form-text mt-1">Connect uses the saved client ID and secret — if you just typed them, Save Settings first.</div>
                                <?php endif; ?>
                                </div>
                                <div class="form-text">Sign in as the Gmail account that receives the reports.</div>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label class="form-label">How filing works</label>
                                <div class="form-text">Unread messages in the Inbox are processed on each fetcher run, then filed using the Filing actions at the top of this card. Gmail files with labels instead of folders: by default, processed reports get the label <code>DMARCConsole/processed</code> and leave the Inbox, and failures get <code>DMARCConsole/failed</code>. Move to Trash uses Gmail's trash, which Google empties automatically after 30 days.</div>
                            </div>
                        </div>
                    </div>
                    </div>
                    <div id="imap-config">
                    <hr>
                    <h6 class="mb-2"><i class="bi bi-envelope-arrow-down me-2"></i>IMAP Mailbox</h6>
                    <p class="mb-2">DMARCConsole reads the report mailbox over IMAP — enter the mail server and the mailbox login below.</p>
                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="imap_host" class="form-label">IMAP Host</label>
                                <input type="text" class="form-control" id="imap_host" name="imap_host"<?php echo dmarc_settings_lock_attr('imap_host'); ?>
                                       value="<?php echo htmlspecialchars($settings['imap_host']); ?>">
                                <div class="form-text">Mail server the report fetcher reads from.</div>
                                <?php echo dmarc_settings_lock_note('imap_host'); ?>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="imap_encryption" class="form-label">Encryption</label>
                                <select class="form-select" id="imap_encryption" name="imap_encryption"<?php echo dmarc_settings_lock_attr('imap_encryption', true); ?>>
                                    <option value="ssl" <?php echo $settings['imap_encryption'] === 'ssl' ? 'selected' : ''; ?>>SSL (port 993)</option>
                                    <option value="starttls" <?php echo $settings['imap_encryption'] === 'starttls' ? 'selected' : ''; ?>>STARTTLS (port 143)</option>
                                    <option value="none" <?php echo $settings['imap_encryption'] === 'none' ? 'selected' : ''; ?>>None (port 143)</option>
                                </select>
                                <?php echo dmarc_settings_lock_note('imap_encryption'); ?>
                            </div>
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="imap_username" class="form-label">IMAP Username</label>
                                <input type="text" class="form-control" id="imap_username" name="imap_username"<?php echo dmarc_settings_lock_attr('imap_username'); ?>
                                       value="<?php echo htmlspecialchars($settings['imap_username']); ?>">
                                <div class="form-text">Mailbox the DMARC reports are delivered to.</div>
                                <?php echo dmarc_settings_lock_note('imap_username'); ?>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="imap_password" class="form-label">IMAP Password</label>
                                <input type="password" class="form-control" id="imap_password" name="imap_password"<?php echo dmarc_settings_lock_attr('imap_password'); ?>
                                       value="" autocomplete="new-password" placeholder="Leave blank to keep current password">
                                <div class="form-text"><?php echo $secret_set['imap_password'] ? 'A password is currently set. ' : 'No password is currently set. '; ?>Enter a new one only to change it.</div>
                                <?php echo dmarc_settings_lock_note('imap_password'); ?>
                            </div>
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="imap_mailbox" class="form-label">Mailbox Folder</label>
                                <input type="text" class="form-control" id="imap_mailbox" name="imap_mailbox"<?php echo dmarc_settings_lock_attr('imap_mailbox'); ?>
                                       value="<?php echo htmlspecialchars($settings['imap_mailbox']); ?>">
                                <div class="form-text">Folder scanned for new reports (usually INBOX).</div>
                                <?php echo dmarc_settings_lock_note('imap_mailbox'); ?>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="imap_name" class="form-label">Mailbox Display Name</label>
                                <input type="text" class="form-control" id="imap_name" name="imap_name"<?php echo dmarc_settings_lock_attr('imap_name'); ?>
                                       value="<?php echo htmlspecialchars($settings['imap_name']); ?>">
                                <div class="form-text">Label used for this mailbox in fetcher logs.</div>
                                <?php echo dmarc_settings_lock_note('imap_name'); ?>
                            </div>
                        </div>
                    </div>
                    <div class="mb-3">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" id="imap_novalidate_cert"
                                   name="imap_novalidate_cert"<?php echo dmarc_settings_lock_attr('imap_novalidate_cert', true); ?> <?php echo $settings['imap_novalidate_cert'] ? 'checked' : ''; ?>>
                            <label class="form-check-label" for="imap_novalidate_cert">
                                Skip IMAP Certificate Validation
                            </label>
                            <div class="form-text">Only for servers with self-signed certificates.</div>
                            <?php echo dmarc_settings_lock_note('imap_novalidate_cert'); ?>
                        </div>
                    </div>
                    </div>
                </div>
            </div>


            <!-- Outgoing Mail (SMTP) -->
            <div class="card mb-4">
                <div class="card-header">
                    <h5 class="card-title mb-0">
                        <i class="bi bi-envelope-arrow-up me-2"></i>Outgoing Mail (SMTP)
                    </h5>
                </div>
                <div class="card-body">
                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="smtp_host" class="form-label">SMTP Host</label>
                                <input type="text" class="form-control" id="smtp_host" name="smtp_host"<?php echo dmarc_settings_lock_attr('smtp_host'); ?>
                                       value="<?php echo htmlspecialchars($settings['smtp_host']); ?>" required>
                                <?php echo dmarc_settings_lock_note('smtp_host'); ?>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="mb-3">
                                <label for="smtp_port" class="form-label">SMTP Port</label>
                                <input type="number" class="form-control" id="smtp_port" name="smtp_port"<?php echo dmarc_settings_lock_attr('smtp_port'); ?>
                                       value="<?php echo $settings['smtp_port']; ?>" min="1" max="65535" required>
                                <?php echo dmarc_settings_lock_note('smtp_port'); ?>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="mb-3">
                                <label for="smtp_encryption" class="form-label">Encryption</label>
                                <select class="form-select" id="smtp_encryption" name="smtp_encryption"<?php echo dmarc_settings_lock_attr('smtp_encryption', true); ?>>
                                    <option value="starttls" <?php echo $settings['smtp_encryption'] === 'starttls' ? 'selected' : ''; ?>>STARTTLS</option>
                                    <option value="ssl" <?php echo $settings['smtp_encryption'] === 'ssl' ? 'selected' : ''; ?>>SSL/TLS</option>
                                    <option value="none" <?php echo $settings['smtp_encryption'] === 'none' ? 'selected' : ''; ?>>None</option>
                                </select>
                                <?php echo dmarc_settings_lock_note('smtp_encryption'); ?>
                            </div>
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="smtp_username" class="form-label">SMTP Username</label>
                                <input type="text" class="form-control" id="smtp_username" name="smtp_username"<?php echo dmarc_settings_lock_attr('smtp_username'); ?>
                                       value="<?php echo htmlspecialchars($settings['smtp_username']); ?>">
                                <?php echo dmarc_settings_lock_note('smtp_username'); ?>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="smtp_password" class="form-label">SMTP Password</label>
                                <input type="password" class="form-control" id="smtp_password" name="smtp_password"<?php echo dmarc_settings_lock_attr('smtp_password'); ?>
                                       value="" autocomplete="new-password" placeholder="Leave blank to keep current password">
                                <div class="form-text"><?php echo $secret_set['smtp_password'] ? 'A password is currently set. ' : 'No password is currently set. '; ?>Enter a new one only to change it.</div>
                                <?php echo dmarc_settings_lock_note('smtp_password'); ?>
                            </div>
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="smtp_from_email" class="form-label">From Email</label>
                                <input type="email" class="form-control" id="smtp_from_email" name="smtp_from_email"<?php echo dmarc_settings_lock_attr('smtp_from_email'); ?>
                                       value="<?php echo htmlspecialchars($settings['smtp_from_email']); ?>" required>
                                <div class="form-text">Sender address for summary and notification emails.</div>
                                <?php echo dmarc_settings_lock_note('smtp_from_email'); ?>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="smtp_from_name" class="form-label">From Name</label>
                                <input type="text" class="form-control" id="smtp_from_name" name="smtp_from_name"<?php echo dmarc_settings_lock_attr('smtp_from_name'); ?>
                                       value="<?php echo htmlspecialchars($settings['smtp_from_name']); ?>">
                                <?php echo dmarc_settings_lock_note('smtp_from_name'); ?>
                            </div>
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="smtp_reply_to" class="form-label">Reply-To (summary emails)</label>
                                <input type="email" class="form-control" id="smtp_reply_to" name="smtp_reply_to"<?php echo dmarc_settings_lock_attr('smtp_reply_to'); ?>
                                       value="<?php echo htmlspecialchars($settings['smtp_reply_to']); ?>">
                                <div class="form-text">Reply-To address on summary emails. Empty replies to the From address.</div>
                                <?php echo dmarc_settings_lock_note('smtp_reply_to'); ?>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <div class="form-check form-switch mt-4">
                                    <input class="form-check-input" type="checkbox" id="smtp_novalidate_cert"
                                           name="smtp_novalidate_cert"<?php echo dmarc_settings_lock_attr('smtp_novalidate_cert', true); ?> <?php echo $settings['smtp_novalidate_cert'] ? 'checked' : ''; ?>>
                                    <label class="form-check-label" for="smtp_novalidate_cert">
                                        Skip SMTP Certificate Validation
                                    </label>
                                    <div class="form-text">Only for servers with self-signed certificates.</div>
                                    <?php echo dmarc_settings_lock_note('smtp_novalidate_cert'); ?>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Summary Emails -->
            <div class="card mb-4">
                <div class="card-header">
                    <h5 class="card-title mb-0">
                        <i class="bi bi-mailbox me-2"></i>Summary Emails
                    </h5>
                </div>
                <div class="card-body">
                    <div class="mb-3">
                        <label for="summary_subject" class="form-label">Subject Template</label>
                        <input type="text" class="form-control" id="summary_subject" name="summary_subject"<?php echo dmarc_settings_lock_attr('summary_subject'); ?>
                               value="<?php echo htmlspecialchars($settings['summary_subject']); ?>" required>
                        <div class="form-text">Placeholders: <code>{period}</code>, <code>{start_date}</code>, <code>{end_date}</code>.</div>
                                    <?php echo dmarc_settings_lock_note('summary_subject'); ?>
                    </div>
                    <div class="mb-3">
                        <label for="summary_no_reports_subject" class="form-label">No-Reports Subject Template</label>
                        <input type="text" class="form-control" id="summary_no_reports_subject" name="summary_no_reports_subject"<?php echo dmarc_settings_lock_attr('summary_no_reports_subject'); ?>
                               value="<?php echo htmlspecialchars($settings['summary_no_reports_subject']); ?>" required>
                        <div class="form-text">Used when a summary run finds no reports in the window.</div>
                                    <?php echo dmarc_settings_lock_note('summary_no_reports_subject'); ?>
                    </div>
                    <div class="mb-3">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" id="summary_send_no_reports_notification"
                                   name="summary_send_no_reports_notification"<?php echo dmarc_settings_lock_attr('summary_send_no_reports_notification', true); ?> <?php echo $settings['summary_send_no_reports_notification'] ? 'checked' : ''; ?>>
                            <label class="form-check-label" for="summary_send_no_reports_notification">
                                Send "No Reports" Notifications
                            </label>
                            <div class="form-text">Email recipients even when a summary window contains no reports.</div>
                                    <?php echo dmarc_settings_lock_note('summary_send_no_reports_notification'); ?>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Retention, GeoIP & Debug -->
            <div class="card mb-4">
                <div class="card-header">
                    <h5 class="card-title mb-0">
                        <i class="bi bi-database-gear me-2"></i>Retention, GeoIP &amp; Debug
                    </h5>
                </div>
                <div class="card-body">
                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="report_retention_days" class="form-label">Report Retention (database)</label>
                                <input type="number" class="form-control" id="report_retention_days" name="report_retention_days"<?php echo dmarc_settings_lock_attr('report_retention_days'); ?>
                                       value="<?php echo $settings['report_retention_days']; ?>" min="0" max="3650" required>
                                <div class="form-text">Days to keep aggregate, TLS-RPT and forensic reports in the database. 0 = keep all history forever.</div>
                                <?php echo dmarc_settings_lock_note('report_retention_days'); ?>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="mailbox_retention_days" class="form-label">Mailbox Cleanup (processed emails)</label>
                                <input type="number" class="form-control" id="mailbox_retention_days" name="mailbox_retention_days"<?php echo dmarc_settings_lock_attr('mailbox_retention_days'); ?>
                                       value="<?php echo $settings['mailbox_retention_days']; ?>" min="0" max="3650" required>
                                <div class="form-text">Days to keep processed report emails in the mailbox; older ones are deleted by the cleanup job. Does not affect database history.</div>
                                <?php echo dmarc_settings_lock_note('mailbox_retention_days'); ?>
                            </div>
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="mailbox_failed_retention_days" class="form-label">Mailbox Cleanup (failed emails)</label>
                                <input type="number" class="form-control" id="mailbox_failed_retention_days" name="mailbox_failed_retention_days"<?php echo dmarc_settings_lock_attr('mailbox_failed_retention_days'); ?>
                                       value="<?php echo $settings['mailbox_failed_retention_days']; ?>" min="0" max="3650" required>
                                <div class="form-text">Days to keep failed report emails in the mailbox. 0 = same as processed-email cleanup above. Only applies when Failed-Folder Cleanup below is enabled.</div>
                                <?php echo dmarc_settings_lock_note('mailbox_failed_retention_days'); ?>
                            </div>
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="cleaner_mailbox_failed" class="form-label">Failed-Folder Cleanup</label>
                                <select class="form-select" id="cleaner_mailbox_failed" name="cleaner_mailbox_failed"<?php echo dmarc_settings_lock_attr('cleaner_mailbox_failed', true); ?>>
                                    <option value="none" <?php echo $settings['cleaner_mailbox_failed'] === 'none' ? 'selected' : ''; ?>>Never delete</option>
                                    <option value="seen" <?php echo $settings['cleaner_mailbox_failed'] === 'seen' ? 'selected' : ''; ?>>Delete seen messages only</option>
                                    <option value="any" <?php echo $settings['cleaner_mailbox_failed'] === 'any' ? 'selected' : ''; ?>>Delete all old messages</option>
                                </select>
                                <div class="form-text">What the cleanup job does with the fetcher's failed folder.</div>
                                <?php echo dmarc_settings_lock_note('cleaner_mailbox_failed'); ?>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="geoip_download_base" class="form-label">GeoIP Download Base URL</label>
                                <input type="url" class="form-control" id="geoip_download_base" name="geoip_download_base"<?php echo dmarc_settings_lock_attr('geoip_download_base'); ?>
                                       value="<?php echo htmlspecialchars($settings['geoip_download_base']); ?>" required>
                                <div class="form-text">Mirror the GeoLite2 .mmdb files are downloaded from; the file names are appended to this base.</div>
                                    <?php echo dmarc_settings_lock_note('geoip_download_base'); ?>
                            </div>
                        </div>
                    </div>
                    <?php if (dmarc_is_env_overridden('hosted_domain_limit')): ?>
                    <div class="mb-3">
                        <label class="form-label">Monitored Domain Limit</label>
                        <input type="number" class="form-control" value="<?php echo (int)dmarc_resolve_key('hosted_domain_limit', $db_settings_for_resolve); ?>" readonly>
                        <?php echo dmarc_settings_lock_note('hosted_domain_limit'); ?>
                        <div class="form-text">Maximum number of monitored domains on this instance, set by the plan tier.</div>
                    </div>
                    <?php endif; ?>
                    <h6 class="mb-3 text-secondary">Backend Debug Logging</h6>
                    <div class="mb-3">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" id="debug_fetch_reports"
                                   name="debug_fetch_reports"<?php echo dmarc_settings_lock_attr('debug_fetch_reports', true); ?> <?php echo $settings['debug_fetch_reports'] ? 'checked' : ''; ?>>
                            <label class="form-check-label" for="debug_fetch_reports">Fetcher Debug Logging</label>
                        </div>
                        <?php echo dmarc_settings_lock_note('debug_fetch_reports'); ?>
                    </div>
                    <div class="mb-3">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" id="debug_summary_report"
                                   name="debug_summary_report"<?php echo dmarc_settings_lock_attr('debug_summary_report', true); ?> <?php echo $settings['debug_summary_report'] ? 'checked' : ''; ?>>
                            <label class="form-check-label" for="debug_summary_report">Summary Report Debug Logging</label>
                        </div>
                        <?php echo dmarc_settings_lock_note('debug_summary_report'); ?>
                    </div>
                    <div class="mb-3">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" id="debug_cleanup_reports"
                                   name="debug_cleanup_reports"<?php echo dmarc_settings_lock_attr('debug_cleanup_reports', true); ?> <?php echo $settings['debug_cleanup_reports'] ? 'checked' : ''; ?>>
                            <label class="form-check-label" for="debug_cleanup_reports">Cleanup Debug Logging</label>
                        </div>
                        <?php echo dmarc_settings_lock_note('debug_cleanup_reports'); ?>
                    </div>
                </div>
            </div>

            <!-- Login Security (CAPTCHA) -->
            <div class="card mb-4">
                <div class="card-header">
                    <h5 class="card-title mb-0">
                        <i class="bi bi-shield-lock me-2"></i>Login Security (CAPTCHA)
                    </h5>
                </div>
                <div class="card-body">
                    <div class="mb-3">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" id="turnstile_enabled"
                                   name="turnstile_enabled"<?php echo dmarc_settings_lock_attr('turnstile_enabled', true); ?> <?php echo $settings['turnstile_enabled'] ? 'checked' : ''; ?>>
                            <label class="form-check-label" for="turnstile_enabled">
                                Enable CAPTCHA on the Login Form
                            </label>
                            <div class="form-text">Enforced only when enabled AND the selected provider's keys are both set.</div>
                                    <?php echo dmarc_settings_lock_note('turnstile_enabled'); ?>
                        </div>
                    </div>
                    <div class="mb-3">
                        <label for="captcha_provider" class="form-label">CAPTCHA Provider</label>
                        <select class="form-select" id="captcha_provider" name="captcha_provider"<?php echo dmarc_settings_lock_attr('captcha_provider', true); ?>>
                            <option value="turnstile" <?php echo $settings['captcha_provider'] === 'turnstile' ? 'selected' : ''; ?>>Cloudflare Turnstile</option>
                            <option value="recaptcha" <?php echo $settings['captcha_provider'] === 'recaptcha' ? 'selected' : ''; ?>>Google reCAPTCHA</option>
                        </select>
                    </div>
                                    <?php echo dmarc_settings_lock_note('captcha_provider'); ?>
                    <div id="captcha-turnstile-keys">
                        <div class="form-text mb-2">Create a widget at dash.cloudflare.com &rarr; Turnstile for this panel's hostname.</div>
                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="turnstile_site_key" class="form-label">Site Key</label>
                                    <input type="text" class="form-control" id="turnstile_site_key" name="turnstile_site_key"<?php echo dmarc_settings_lock_attr('turnstile_site_key'); ?>
                                           value="<?php echo htmlspecialchars($settings['turnstile_site_key']); ?>">
                                </div>
                                    <?php echo dmarc_settings_lock_note('turnstile_site_key'); ?>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="turnstile_secret_key" class="form-label">Secret Key</label>
                                    <input type="password" class="form-control" id="turnstile_secret_key" name="turnstile_secret_key"<?php echo dmarc_settings_lock_attr('turnstile_secret_key'); ?>
                                           value="" autocomplete="new-password" placeholder="Leave blank to keep current secret key">
                                    <div class="form-text"><?php echo $secret_set['turnstile_secret_key'] ? 'A secret key is currently set. ' : 'No secret key is currently set. '; ?>Enter a new one only to change it.</div>
                                    <?php echo dmarc_settings_lock_note('turnstile_secret_key'); ?>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div id="captcha-recaptcha-keys">
                        <div class="form-text mb-2">Create a reCAPTCHA v2 (&ldquo;I'm not a robot&rdquo;) key pair at google.com/recaptcha/admin for this panel's hostname.</div>
                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="recaptcha_site_key" class="form-label">Site Key</label>
                                    <input type="text" class="form-control" id="recaptcha_site_key" name="recaptcha_site_key"<?php echo dmarc_settings_lock_attr('recaptcha_site_key'); ?>
                                           value="<?php echo htmlspecialchars($settings['recaptcha_site_key']); ?>">
                                </div>
                                    <?php echo dmarc_settings_lock_note('recaptcha_site_key'); ?>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="recaptcha_secret_key" class="form-label">Secret Key</label>
                                    <input type="password" class="form-control" id="recaptcha_secret_key" name="recaptcha_secret_key"<?php echo dmarc_settings_lock_attr('recaptcha_secret_key'); ?>
                                           value="" autocomplete="new-password" placeholder="Leave blank to keep current secret key">
                                    <div class="form-text"><?php echo $secret_set['recaptcha_secret_key'] ? 'A secret key is currently set. ' : 'No secret key is currently set. '; ?>Enter a new one only to change it.</div>
                                    <?php echo dmarc_settings_lock_note('recaptcha_secret_key'); ?>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Notifications (Phase 3.8: formerly the standalone Notification Settings page) -->
            <div class="card mb-4" id="notifications">
                <div class="card-header">
                    <h5 class="card-title mb-0">
                        <i class="bi bi-bell me-2"></i>Notifications
                    </h5>
                </div>
                <div class="card-body">
                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="global_notification_email" class="form-label">Global Notification Email</label>
                                    <input type="email" class="form-control" id="global_notification_email" name="global_notification_email"
                                           value="<?php echo htmlspecialchars($settings['global_notification_email']); ?>" required>
                                    <div class="form-text">Primary email address for system notifications.</div>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <div class="form-check form-switch">
                                        <input class="form-check-input" type="checkbox" id="enable_email_notifications"
                                               name="enable_email_notifications" <?php echo $settings['enable_email_notifications'] ? 'checked' : ''; ?>>
                                        <label class="form-check-label" for="enable_email_notifications">
                                            Enable Email Notifications
                                        </label>
                                    </div>
                                    <div class="form-text">Master switch for all email notifications.</div>
                                </div>
                            </div>
                        </div>

                        <h6 class="mb-3 text-secondary">System Events</h6>

                        <div class="row">
                            <div class="col-md-6">
                                <div class="form-check form-switch mb-3">
                                    <input class="form-check-input" type="checkbox" id="notifications_system_errors" name="notifications_system_errors"
                                           <?php echo $settings['notifications_system_errors'] ? 'checked' : ''; ?>>
                                    <label class="form-check-label" for="notifications_system_errors">
                                        System Errors
                                    </label>
                                </div>
                                <div class="form-check form-switch mb-3">
                                    <input class="form-check-input" type="checkbox" id="notifications_security_events" name="notifications_security_events"
                                           <?php echo $settings['notifications_security_events'] ? 'checked' : ''; ?>>
                                    <label class="form-check-label" for="notifications_security_events">
                                        Security Events
                                    </label>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="form-check form-switch mb-3">
                                    <input class="form-check-input" type="checkbox" id="notifications_daily_summaries" name="notifications_daily_summaries"
                                           <?php echo $settings['notifications_daily_summaries'] ? 'checked' : ''; ?>>
                                    <label class="form-check-label" for="notifications_daily_summaries">
                                        Daily System Summaries
                                    </label>
                                </div>
                            </div>
                        </div>

                        <div class="mt-2">
                            <a href="/notifications/test.php" class="btn btn-outline-primary btn-sm">
                                <i class="bi bi-send me-2"></i>Send Test Notification
                            </a>
                        </div>
                </div>
            </div>


            <div style="position: fixed; right: 1.25rem; bottom: 1.25rem; z-index: 1030;">
                <button type="submit" class="btn btn-primary btn-lg shadow">
                    <i class="bi bi-check-lg me-2"></i>Save Settings
                </button>
            </div>
            </form>

            <?php if ($can_manage_tokens): ?>
            <div class="card mb-4">
                <div class="card-header">
                    <h5 class="card-title mb-0">
                        <i class="bi bi-key me-2"></i>API Tokens
                    </h5>
                </div>
                <div class="card-body">
                    <p class="text-muted">
                        Tokens authenticate scripts against the
                        <a href="https://dmarcconsole.com/docs/api/" target="_blank" rel="noopener">public API</a>
                        (report data, statistics, adding domains and recipients). Treat a token like a
                        password: it is stored only as a hash and shown once, at creation.
                    </p>
                    <?php if ($api_tokens): ?>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle">
                            <thead>
                                <tr><th>Name</th><th>Created</th><th>Last used</th><th>Status</th><th></th></tr>
                            </thead>
                            <tbody>
                                <?php foreach ($api_tokens as $t): ?>
                                <tr>
                                    <td><?php echo htmlspecialchars($t['name']); ?></td>
                                    <td><?php echo htmlspecialchars($t['created_at']); ?></td>
                                    <td><?php echo htmlspecialchars($t['last_used_at'] ?? 'Never'); ?></td>
                                    <td><?php echo $t['is_active'] ? '<span class="badge bg-success">Active</span>' : '<span class="badge bg-secondary">Revoked</span>'; ?></td>
                                    <td class="text-end">
                                        <?php if ($t['is_active']): ?>
                                        <form method="POST" class="d-inline" onsubmit="return confirm('Revoke this token? Scripts using it stop working immediately.');">
                                            <input type="hidden" name="action" value="revoke_api_token">
                                            <input type="hidden" name="token_id" value="<?php echo intval($t['id']); ?>">
                                            <?php echo csrfTokenField(); ?>
                                            <button type="submit" class="btn btn-outline-danger btn-sm">Revoke</button>
                                        </form>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php else: ?>
                    <p class="text-muted">No API tokens yet.</p>
                    <?php endif; ?>
                    <form method="POST" class="row g-2 align-items-end">
                        <input type="hidden" name="action" value="create_api_token">
                        <?php echo csrfTokenField(); ?>
                        <div class="col-md-8">
                            <label for="token_name" class="form-label">New token name</label>
                            <input type="text" class="form-control" id="token_name" name="token_name" maxlength="100" placeholder="e.g. Grafana dashboard" required>
                        </div>
                        <div class="col-md-4">
                            <button type="submit" class="btn btn-primary w-100">
                                <i class="bi bi-plus-lg me-1"></i>Create token
                            </button>
                        </div>
                    </form>
                </div>
            </div>
            <?php endif; ?>
        </div>

    </div>
</div>

<script>


// Convert seconds to human readable format
document.addEventListener('DOMContentLoaded', function() {
    const sessionTimeoutInput = document.getElementById('session_timeout');
    const helpText = sessionTimeoutInput.nextElementSibling;
    
    function updateTimeoutDisplay() {
        const seconds = parseInt(sessionTimeoutInput.value);
        const hours = Math.floor(seconds / 3600);
        const minutes = Math.floor((seconds % 3600) / 60);
        
        let display = 'Admin session timeout (';
        if (hours > 0) {
            display += hours + ' hour' + (hours !== 1 ? 's' : '');
            if (minutes > 0) display += ' ' + minutes + ' minute' + (minutes !== 1 ? 's' : '');
        } else {
            display += minutes + ' minute' + (minutes !== 1 ? 's' : '');
        }
        display += ').';
        
        helpText.textContent = display;
    }
    
    }
    
    sessionTimeoutInput.addEventListener('input', updateTimeoutDisplay);
    
    updateTimeoutDisplay(); // Initial display
});
</script>

<script>
// Phase 3.37: show only the selected ingestion source's configuration.
// Hidden fields still submit (display:none inputs are included), so
// switching sources never discards the other source's saved values;
// the server validates per selected source.
document.addEventListener('DOMContentLoaded', function() {
    const sourceSelect = document.getElementById('ingestion_source');
    const imapCard = document.getElementById('imap-config');
    const msConfig = document.getElementById('ms-config');
    const ggConfig = document.getElementById('gg-config');
    function applySourceVisibility() {
        const source = sourceSelect.value;
        if (imapCard) imapCard.style.display = source === 'imap' ? '' : 'none';
        if (msConfig) msConfig.style.display = source === 'microsoft' ? '' : 'none';
        if (ggConfig) ggConfig.style.display = source === 'gmail' ? '' : 'none';
    }
    if (sourceSelect) {
        sourceSelect.addEventListener('change', applySourceVisibility);
        applySourceVisibility();
    }
});
</script>

<script>
// Phase 3.39: show only the selected CAPTCHA provider's keys.
document.addEventListener('DOMContentLoaded', function() {
    const providerSelect = document.getElementById('captcha_provider');
    const turnstileKeys = document.getElementById('captcha-turnstile-keys');
    const recaptchaKeys = document.getElementById('captcha-recaptcha-keys');
    function applyCaptchaVisibility() {
        const provider = providerSelect.value;
        if (turnstileKeys) turnstileKeys.style.display = provider === 'turnstile' ? '' : 'none';
        if (recaptchaKeys) recaptchaKeys.style.display = provider === 'recaptcha' ? '' : 'none';
    }
    if (providerSelect) {
        providerSelect.addEventListener('change', applyCaptchaVisibility);
        applyCaptchaVisibility();
    }
});
</script>

<?php include '../inc/footer.php'; ?>
