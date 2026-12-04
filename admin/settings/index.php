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
                'app_fqdn' => ['value' => trim($_POST['app_fqdn'] ?? ''), 'type' => 'string'],
                'app_name' => ['value' => trim($_POST['app_name'] ?? ''), 'type' => 'string'],
                'imap_name' => ['value' => trim($_POST['imap_name'] ?? ''), 'type' => 'string'],
                'imap_host' => ['value' => trim($_POST['imap_host'] ?? ''), 'type' => 'string'],
                'imap_encryption' => ['value' => trim($_POST['imap_encryption'] ?? 'ssl'), 'type' => 'string'],
                'imap_novalidate_cert' => ['value' => isset($_POST['imap_novalidate_cert']) ? 1 : 0, 'type' => 'boolean'],
                'imap_username' => ['value' => trim($_POST['imap_username'] ?? ''), 'type' => 'string'],
                'imap_mailbox' => ['value' => trim($_POST['imap_mailbox'] ?? 'INBOX'), 'type' => 'string'],
                'fetcher_when_done' => ['value' => trim($_POST['fetcher_when_done'] ?? ''), 'type' => 'string'],
                'fetcher_when_failed' => ['value' => trim($_POST['fetcher_when_failed'] ?? ''), 'type' => 'string'],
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
                'cleaner_mailbox_failed' => ['value' => trim($_POST['cleaner_mailbox_failed'] ?? 'none'), 'type' => 'string'],
                'geoip_download_base' => ['value' => rtrim(trim($_POST['geoip_download_base'] ?? ''), '/'), 'type' => 'string'],
                'turnstile_enabled' => ['value' => isset($_POST['turnstile_enabled']) ? 1 : 0, 'type' => 'boolean'],
                'turnstile_site_key' => ['value' => trim($_POST['turnstile_site_key'] ?? ''), 'type' => 'string'],
                'debug_fetch_reports' => ['value' => isset($_POST['debug_fetch_reports']) ? 1 : 0, 'type' => 'boolean'],
                'debug_summary_report' => ['value' => isset($_POST['debug_summary_report']) ? 1 : 0, 'type' => 'boolean'],
                'debug_cleanup_reports' => ['value' => isset($_POST['debug_cleanup_reports']) ? 1 : 0, 'type' => 'boolean']
            ];
            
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

            if (empty($settings_to_update['app_fqdn']['value']) || strpos($settings_to_update['app_fqdn']['value'], '://') !== false || strpos($settings_to_update['app_fqdn']['value'], ' ') !== false) {
                throw new Exception('Application FQDN must be a bare hostname (no scheme).');
            }

            if (!in_array($settings_to_update['imap_encryption']['value'], ['ssl', 'starttls', 'none'], true)) {
                throw new Exception('IMAP encryption must be ssl, starttls or none.');
            }

            if (empty($settings_to_update['imap_username']['value'])) {
                throw new Exception('IMAP username is required.');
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

            if (!in_array($settings_to_update['cleaner_mailbox_failed']['value'], ['none', 'seen', 'any'], true)) {
                throw new Exception('Failed-folder cleanup must be none, seen or any.');
            }

            if (empty($settings_to_update['geoip_download_base']['value']) || !filter_var($settings_to_update['geoip_download_base']['value'], FILTER_VALIDATE_URL)) {
                throw new Exception('Valid GeoIP download base URL is required.');
            }

            // Update each setting
            foreach ($settings_to_update as $key => $data) {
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
            foreach (['imap_password', 'smtp_password', 'turnstile_secret_key'] as $secret_key) {
                $secret_value = $_POST[$secret_key] ?? '';
                if (is_string($secret_value) && $secret_value !== '') {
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
            if (!empty($_POST['remove_site_logo'])) {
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
    'app_fqdn' => '',
    'app_name' => 'DMARC Reporting Service',
    'imap_name' => 'DMARC Reports Mailbox',
    'imap_host' => '',
    'imap_encryption' => 'ssl',
    'imap_novalidate_cert' => false,
    'imap_username' => '',
    'imap_mailbox' => 'INBOX',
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
    'cleaner_mailbox_failed' => 'none',
    'geoip_download_base' => 'https://github.com/P3TERX/GeoLite.mmdb/raw/download',
    'turnstile_enabled' => false,
    'turnstile_site_key' => '',
    'debug_fetch_reports' => false,
    'debug_summary_report' => false,
    'debug_cleanup_reports' => false
];

foreach ($defaults as $key => $default_value) {
    if (!isset($settings[$key])) {
        $settings[$key] = $default_value;
    }
}

// Secret settings are never echoed into the page: record only whether a
// value is currently stored, then drop the values themselves.
$secret_set = [];
foreach (['imap_password', 'smtp_password', 'turnstile_secret_key'] as $secret_key) {
    $secret_set[$secret_key] = !empty($settings[$secret_key]);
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
        <div class="col-lg-8">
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
                                    <input type="text" class="form-control" id="site_name" name="site_name" 
                                           value="<?php echo htmlspecialchars($settings['site_name']); ?>" required>
                                    <div class="form-text">Your brand name, shown in the panel, on the login page, and in outgoing emails.</div>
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
                                    <input type="url" class="form-control" id="site_logo_url" name="site_logo_url"
                                           value="<?php echo htmlspecialchars($settings['site_logo_url'] ?? ''); ?>" placeholder="https://example.com/logo.png">
                                    <div class="form-text">Full URL to your logo image, shown in the panel header, on the login page, and in emails. Leave empty for the built-in logo. The panel header is dark blue, so a light or white logo works best there.</div>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="site_logo_file" class="form-label">Logo Upload</label>
                                    <input type="file" class="form-control" id="site_logo_file" name="site_logo_file" accept="image/png,image/jpeg,image/gif,image/webp,image/svg+xml">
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
                                    <input type="email" class="form-control" id="dmarc_report_email" name="dmarc_report_email"
                                           value="<?php echo htmlspecialchars($settings['dmarc_report_email']); ?>" required>
                                    <div class="form-text">The address this instance's domains should send DMARC reports to &mdash; the <code>rua</code>/<code>ruf</code> target published in their DMARC records. The domain DNS checker validates each domain's DMARC record against this address.</div>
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
                                <input type="url" class="form-control" id="app_url" name="app_url"
                                       value="<?php echo htmlspecialchars($settings['app_url']); ?>" required>
                                <div class="form-text">Public URL of this admin panel. Used for links in notification and summary emails.</div>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="app_fqdn" class="form-label">Application FQDN</label>
                                <input type="text" class="form-control" id="app_fqdn" name="app_fqdn"
                                       value="<?php echo htmlspecialchars($settings['app_fqdn']); ?>" required>
                                <div class="form-text">This instance's primary domain name (no scheme, e.g. example.com).</div>
                            </div>
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="app_name" class="form-label">Application Name</label>
                                <input type="text" class="form-control" id="app_name" name="app_name"
                                       value="<?php echo htmlspecialchars($settings['app_name']); ?>" required>
                                <div class="form-text">Product name used where the panel identifies the application itself.</div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Report Fetching (IMAP) -->
            <div class="card mb-4">
                <div class="card-header">
                    <h5 class="card-title mb-0">
                        <i class="bi bi-envelope-arrow-down me-2"></i>Report Fetching (IMAP)
                    </h5>
                </div>
                <div class="card-body">
                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="imap_host" class="form-label">IMAP Host</label>
                                <input type="text" class="form-control" id="imap_host" name="imap_host"
                                       value="<?php echo htmlspecialchars($settings['imap_host']); ?>" required>
                                <div class="form-text">Mail server the report fetcher reads from.</div>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="imap_encryption" class="form-label">Encryption</label>
                                <select class="form-select" id="imap_encryption" name="imap_encryption">
                                    <option value="ssl" <?php echo $settings['imap_encryption'] === 'ssl' ? 'selected' : ''; ?>>SSL (port 993)</option>
                                    <option value="starttls" <?php echo $settings['imap_encryption'] === 'starttls' ? 'selected' : ''; ?>>STARTTLS (port 143)</option>
                                    <option value="none" <?php echo $settings['imap_encryption'] === 'none' ? 'selected' : ''; ?>>None (port 143)</option>
                                </select>
                            </div>
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="imap_username" class="form-label">IMAP Username</label>
                                <input type="text" class="form-control" id="imap_username" name="imap_username"
                                       value="<?php echo htmlspecialchars($settings['imap_username']); ?>" required>
                                <div class="form-text">Mailbox the DMARC reports are delivered to.</div>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="imap_password" class="form-label">IMAP Password</label>
                                <input type="password" class="form-control" id="imap_password" name="imap_password"
                                       value="" autocomplete="new-password" placeholder="Leave blank to keep current password">
                                <div class="form-text"><?php echo $secret_set['imap_password'] ? 'A password is currently set. ' : 'No password is currently set. '; ?>Enter a new one only to change it.</div>
                            </div>
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="imap_mailbox" class="form-label">Mailbox Folder</label>
                                <input type="text" class="form-control" id="imap_mailbox" name="imap_mailbox"
                                       value="<?php echo htmlspecialchars($settings['imap_mailbox']); ?>" required>
                                <div class="form-text">Folder scanned for new reports (usually INBOX).</div>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="imap_name" class="form-label">Mailbox Display Name</label>
                                <input type="text" class="form-control" id="imap_name" name="imap_name"
                                       value="<?php echo htmlspecialchars($settings['imap_name']); ?>">
                                <div class="form-text">Label used for this mailbox in fetcher logs.</div>
                            </div>
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="fetcher_when_done" class="form-label">After Successful Processing</label>
                                <input type="text" class="form-control" id="fetcher_when_done" name="fetcher_when_done"
                                       value="<?php echo htmlspecialchars($settings['fetcher_when_done']); ?>" required>
                                <div class="form-text">Action for processed messages: <code>move_to:&lt;folder&gt;</code>, <code>mark_seen</code> or <code>delete</code>.</div>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="fetcher_when_failed" class="form-label">After Failed Processing</label>
                                <input type="text" class="form-control" id="fetcher_when_failed" name="fetcher_when_failed"
                                       value="<?php echo htmlspecialchars($settings['fetcher_when_failed']); ?>" required>
                                <div class="form-text">Action for messages that fail to parse, in the same format.</div>
                            </div>
                        </div>
                    </div>
                    <div class="mb-3">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" id="imap_novalidate_cert"
                                   name="imap_novalidate_cert" <?php echo $settings['imap_novalidate_cert'] ? 'checked' : ''; ?>>
                            <label class="form-check-label" for="imap_novalidate_cert">
                                Skip IMAP Certificate Validation
                            </label>
                            <div class="form-text">Only for servers with self-signed certificates.</div>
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
                                <input type="text" class="form-control" id="smtp_host" name="smtp_host"
                                       value="<?php echo htmlspecialchars($settings['smtp_host']); ?>" required>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="mb-3">
                                <label for="smtp_port" class="form-label">SMTP Port</label>
                                <input type="number" class="form-control" id="smtp_port" name="smtp_port"
                                       value="<?php echo $settings['smtp_port']; ?>" min="1" max="65535" required>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="mb-3">
                                <label for="smtp_encryption" class="form-label">Encryption</label>
                                <select class="form-select" id="smtp_encryption" name="smtp_encryption">
                                    <option value="starttls" <?php echo $settings['smtp_encryption'] === 'starttls' ? 'selected' : ''; ?>>STARTTLS</option>
                                    <option value="ssl" <?php echo $settings['smtp_encryption'] === 'ssl' ? 'selected' : ''; ?>>SSL/TLS</option>
                                    <option value="none" <?php echo $settings['smtp_encryption'] === 'none' ? 'selected' : ''; ?>>None</option>
                                </select>
                            </div>
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="smtp_username" class="form-label">SMTP Username</label>
                                <input type="text" class="form-control" id="smtp_username" name="smtp_username"
                                       value="<?php echo htmlspecialchars($settings['smtp_username']); ?>">
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="smtp_password" class="form-label">SMTP Password</label>
                                <input type="password" class="form-control" id="smtp_password" name="smtp_password"
                                       value="" autocomplete="new-password" placeholder="Leave blank to keep current password">
                                <div class="form-text"><?php echo $secret_set['smtp_password'] ? 'A password is currently set. ' : 'No password is currently set. '; ?>Enter a new one only to change it.</div>
                            </div>
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="smtp_from_email" class="form-label">From Email</label>
                                <input type="email" class="form-control" id="smtp_from_email" name="smtp_from_email"
                                       value="<?php echo htmlspecialchars($settings['smtp_from_email']); ?>" required>
                                <div class="form-text">Sender address for summary and notification emails.</div>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="smtp_from_name" class="form-label">From Name</label>
                                <input type="text" class="form-control" id="smtp_from_name" name="smtp_from_name"
                                       value="<?php echo htmlspecialchars($settings['smtp_from_name']); ?>">
                            </div>
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="smtp_reply_to" class="form-label">Reply-To (summary emails)</label>
                                <input type="email" class="form-control" id="smtp_reply_to" name="smtp_reply_to"
                                       value="<?php echo htmlspecialchars($settings['smtp_reply_to']); ?>">
                                <div class="form-text">Reply-To address on summary emails. Empty replies to the From address.</div>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <div class="form-check form-switch mt-4">
                                    <input class="form-check-input" type="checkbox" id="smtp_novalidate_cert"
                                           name="smtp_novalidate_cert" <?php echo $settings['smtp_novalidate_cert'] ? 'checked' : ''; ?>>
                                    <label class="form-check-label" for="smtp_novalidate_cert">
                                        Skip SMTP Certificate Validation
                                    </label>
                                    <div class="form-text">Only for servers with self-signed certificates.</div>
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
                        <input type="text" class="form-control" id="summary_subject" name="summary_subject"
                               value="<?php echo htmlspecialchars($settings['summary_subject']); ?>" required>
                        <div class="form-text">Placeholders: <code>{period}</code>, <code>{start_date}</code>, <code>{end_date}</code>.</div>
                    </div>
                    <div class="mb-3">
                        <label for="summary_no_reports_subject" class="form-label">No-Reports Subject Template</label>
                        <input type="text" class="form-control" id="summary_no_reports_subject" name="summary_no_reports_subject"
                               value="<?php echo htmlspecialchars($settings['summary_no_reports_subject']); ?>" required>
                        <div class="form-text">Used when a summary run finds no reports in the window.</div>
                    </div>
                    <div class="mb-3">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" id="summary_send_no_reports_notification"
                                   name="summary_send_no_reports_notification" <?php echo $settings['summary_send_no_reports_notification'] ? 'checked' : ''; ?>>
                            <label class="form-check-label" for="summary_send_no_reports_notification">
                                Send "No Reports" Notifications
                            </label>
                            <div class="form-text">Email recipients even when a summary window contains no reports.</div>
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
                                <input type="number" class="form-control" id="report_retention_days" name="report_retention_days"
                                       value="<?php echo $settings['report_retention_days']; ?>" min="0" max="3650" required>
                                <div class="form-text">Days to keep aggregate, TLS-RPT and forensic reports in the database. 0 = keep all history forever.</div>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="mailbox_retention_days" class="form-label">Mailbox Cleanup (processed emails)</label>
                                <input type="number" class="form-control" id="mailbox_retention_days" name="mailbox_retention_days"
                                       value="<?php echo $settings['mailbox_retention_days']; ?>" min="0" max="3650" required>
                                <div class="form-text">Days to keep processed report emails in the mailbox; older ones are deleted by the cleanup job. Does not affect database history.</div>
                            </div>
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="cleaner_mailbox_failed" class="form-label">Failed-Folder Cleanup</label>
                                <select class="form-select" id="cleaner_mailbox_failed" name="cleaner_mailbox_failed">
                                    <option value="none" <?php echo $settings['cleaner_mailbox_failed'] === 'none' ? 'selected' : ''; ?>>Never delete</option>
                                    <option value="seen" <?php echo $settings['cleaner_mailbox_failed'] === 'seen' ? 'selected' : ''; ?>>Delete seen messages only</option>
                                    <option value="any" <?php echo $settings['cleaner_mailbox_failed'] === 'any' ? 'selected' : ''; ?>>Delete all old messages</option>
                                </select>
                                <div class="form-text">What the cleanup job does with the fetcher's failed folder.</div>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="geoip_download_base" class="form-label">GeoIP Download Base URL</label>
                                <input type="url" class="form-control" id="geoip_download_base" name="geoip_download_base"
                                       value="<?php echo htmlspecialchars($settings['geoip_download_base']); ?>" required>
                                <div class="form-text">Mirror the GeoLite2 .mmdb files are downloaded from; the file names are appended to this base.</div>
                            </div>
                        </div>
                    </div>
                    <h6 class="mb-3 text-secondary">Backend Debug Logging</h6>
                    <div class="mb-3">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" id="debug_fetch_reports"
                                   name="debug_fetch_reports" <?php echo $settings['debug_fetch_reports'] ? 'checked' : ''; ?>>
                            <label class="form-check-label" for="debug_fetch_reports">Fetcher Debug Logging</label>
                        </div>
                    </div>
                    <div class="mb-3">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" id="debug_summary_report"
                                   name="debug_summary_report" <?php echo $settings['debug_summary_report'] ? 'checked' : ''; ?>>
                            <label class="form-check-label" for="debug_summary_report">Summary Report Debug Logging</label>
                        </div>
                    </div>
                    <div class="mb-3">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" id="debug_cleanup_reports"
                                   name="debug_cleanup_reports" <?php echo $settings['debug_cleanup_reports'] ? 'checked' : ''; ?>>
                            <label class="form-check-label" for="debug_cleanup_reports">Cleanup Debug Logging</label>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Login Security (Turnstile) -->
            <div class="card mb-4">
                <div class="card-header">
                    <h5 class="card-title mb-0">
                        <i class="bi bi-shield-lock me-2"></i>Login Security (Cloudflare Turnstile)
                    </h5>
                </div>
                <div class="card-body">
                    <div class="mb-3">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" id="turnstile_enabled"
                                   name="turnstile_enabled" <?php echo $settings['turnstile_enabled'] ? 'checked' : ''; ?>>
                            <label class="form-check-label" for="turnstile_enabled">
                                Enable Turnstile on the Login Form
                            </label>
                            <div class="form-text">Enforced only when enabled AND both keys are set. Create a widget at dash.cloudflare.com &rarr; Turnstile for this panel's hostname.</div>
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="turnstile_site_key" class="form-label">Site Key</label>
                                <input type="text" class="form-control" id="turnstile_site_key" name="turnstile_site_key"
                                       value="<?php echo htmlspecialchars($settings['turnstile_site_key']); ?>">
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="turnstile_secret_key" class="form-label">Secret Key</label>
                                <input type="password" class="form-control" id="turnstile_secret_key" name="turnstile_secret_key"
                                       value="" autocomplete="new-password" placeholder="Leave blank to keep current secret key">
                                <div class="form-text"><?php echo $secret_set['turnstile_secret_key'] ? 'A secret key is currently set. ' : 'No secret key is currently set. '; ?>Enter a new one only to change it.</div>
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


            <div class="d-flex justify-content-end mb-4">
                <button type="submit" class="btn btn-primary btn-lg">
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

        <div class="col-lg-4">
            <!-- System Information -->
            <div class="card mb-4">
                <div class="card-header">
                    <h5 class="card-title mb-0">
                        <i class="bi bi-info-circle me-2"></i>System Information
                    </h5>
                </div>
                <div class="card-body">
                    <div class="mb-3">
                        <strong>PHP Version:</strong><br>
                        <span class="text-muted"><?php echo PHP_VERSION; ?></span>
                    </div>
                    
                    <div class="mb-3">
                        <strong>MySQL Version:</strong><br>
                        <span class="text-muted"><?php echo $conn->server_info; ?></span>
                    </div>
                    
                    <div class="mb-3">
                        <strong>Server Time:</strong><br>
                        <span class="text-muted"><?php echo date('Y-m-d H:i:s T'); ?></span>
                    </div>
                    
                    <div class="mb-3">
                        <strong>Admin Users:</strong><br>
                        <span class="text-muted">
                            <?php
                            $admin_count_result = $conn->query("SELECT COUNT(*) as count FROM admin_users WHERE is_active = 1 AND deleted_at IS NULL");
                            $admin_count = $admin_count_result->fetch_assoc()['count'];
                            echo $admin_count . ' active';
                            ?>
                        </span>
                    </div>
                    
                    <div class="mb-0">
                        <strong>Database Tables:</strong><br>
                        <span class="text-muted">
                            <?php
                            $table_count_result = $conn->query("SHOW TABLES");
                            echo $table_count_result->num_rows . ' tables';
                            ?>
                        </span>
                    </div>
                </div>
            </div>
            
            <!-- Quick Actions -->
            <div class="card">
                <div class="card-header">
                    <h5 class="card-title mb-0">
                        <i class="bi bi-lightning me-2"></i>Quick Actions
                    </h5>
                </div>
                <div class="card-body">
                    <div class="d-grid gap-2">
                        <a href="/settings/admins.php" class="btn btn-outline-primary">
                            <i class="bi bi-people me-2"></i>Manage Admin Users
                        </a>
                        
                        <a href="/settings/activity.php" class="btn btn-outline-success">
                            <i class="bi bi-list-ul me-2"></i>View Activity Log
                        </a>
                    </div>
                </div>
            </div>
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

<?php include '../inc/footer.php'; ?>
