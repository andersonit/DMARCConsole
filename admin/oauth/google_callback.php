<?php
/**
 * DMARCConsole Gmail connect flow (Phase 3.38).
 *
 * Handles the OAuth 2.0 delegated sign-in that connects a Gmail
 * mailbox as the report-ingestion source:
 *
 *   GET  ?action=start       (signed-in super admin) -> redirect to Google
 *   GET  ?code=...&state=... (the registered redirect URI) -> exchange + store
 *   GET  ?action=disconnect  (CSRF-checked) -> forget the stored tokens
 *
 * The redirect URI registered in the Google Cloud OAuth client must be
 * exactly:  <panel URL>/oauth/google_callback.php
 *
 * Tokens live in admin_settings (google_refresh_token /
 * google_access_token / google_token_expires / google_account) and are
 * never echoed back to the page.
 */

require_once '../inc/bootstrap.php';
require_once __DIR__ . '/../../inc/gmail_client.php';

requireAdminLogin();
if (!hasAdminPermission('manage_settings')) {
    header('Location: /403.php');
    exit();
}

function gg_oauth_redirect_uri() {
    $base = defined('APP_URL') ? (string)APP_URL : '';
    if ($base === '') {
        global $conn;
        $base = (string)(dmarc_resolve_key('app_url', dmarc_load_db_settings($conn)) ?? '');
    }
    return rtrim($base, '/') . '/oauth/google_callback.php';
}

function gg_oauth_flash($type, $text) {
    $_SESSION['google_flash'] = ['type' => $type, 'text' => $text];
    header('Location: /settings/index.php');
    exit();
}

function gg_oauth_client() {
    global $conn;
    $db_settings = dmarc_load_db_settings($conn);
    $client_id = (string)(dmarc_resolve_key('google_client_id', $db_settings) ?? '');
    $secret = (string)(dmarc_resolve_key('google_client_secret', $db_settings) ?? '');
    if ($client_id === '' || $secret === '') {
        gg_oauth_flash('danger', 'Gmail is not configured yet: save the client ID and client secret in Settings first.');
    }
    return new DmarcGmailClient($client_id, $secret, dmarc_google_token_store_mysqli($conn));
}

function gg_oauth_save_setting($key, $value) {
    global $conn;
    $stmt = $conn->prepare("
        INSERT INTO admin_settings (setting_key, setting_value, setting_type, updated_at)
        VALUES (?, ?, 'string', NOW())
        ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()
    ");
    $stmt->bind_param('ss', $key, $value);
    $stmt->execute();
    $stmt->close();
}

$action = $_GET['action'] ?? '';

if ($action === 'start') {
    $client = gg_oauth_client();
    $state = bin2hex(random_bytes(16));
    $_SESSION['google_oauth_state'] = $state;
    $params = [
        'client_id' => (string)(dmarc_resolve_key('google_client_id', dmarc_load_db_settings($conn)) ?? ''),
        'response_type' => 'code',
        'redirect_uri' => gg_oauth_redirect_uri(),
        'scope' => DmarcGmailClient::SCOPE,
        'state' => $state,
        // access_type=offline + prompt=consent guarantee Google issues
        // a refresh token on every connect, not just the first one.
        'access_type' => 'offline',
        'prompt' => 'consent',
    ];
    header('Location: ' . $client->authorize_url() . '?' . http_build_query($params));
    exit();
}

if ($action === 'disconnect') {
    // Reached from a Settings-page link, so the CSRF token rides in the
    // query string (the settings form cannot nest a second form); a
    // POSTed csrf_token field is also accepted.
    $given_token = $_GET['token'] ?? $_POST['csrf_token'] ?? '';
    if (!hash_equals($_SESSION['admin_csrf_token'] ?? '', $given_token)) {
        gg_oauth_flash('danger', 'Invalid security token. Please try again.');
    }
    foreach (['google_refresh_token', 'google_access_token', 'google_account'] as $key) {
        gg_oauth_save_setting($key, '');
    }
    gg_oauth_save_setting('google_token_expires', '0');
    if (isset($_SESSION['admin_id'])) {
        try { logAdminActivity($_SESSION['admin_id'], 'disconnect_gmail_mailbox', 'system', null, null, null); } catch (Exception $ignored) {}
    }
    gg_oauth_flash('success', 'Gmail mailbox disconnected. The stored tokens were removed.');
}

// Default: treat the request as the OAuth callback.
if (isset($_GET['error'])) {
    gg_oauth_flash('danger', 'Google sign-in failed: ' . (string)$_GET['error']);
}

if (!empty($_GET['code'])) {
    $expected_state = $_SESSION['google_oauth_state'] ?? '';
    unset($_SESSION['google_oauth_state']);
    if ($expected_state === '' || !isset($_GET['state']) || !hash_equals($expected_state, (string)$_GET['state'])) {
        gg_oauth_flash('danger', 'Google sign-in failed: the security state did not match. Please try Connect again.');
    }
    try {
        $client = gg_oauth_client();
        $response = $client->exchange_code((string)$_GET['code'], gg_oauth_redirect_uri());
        // The connection has already succeeded at this point (tokens are
        // stored). The account name is only a display label, so resolve
        // it best-effort and never fail the connect over it: prefer the
        // id_token's email claim; fall back to the Gmail profile.
        $account = '';
        if (!empty($response['id_token'])) {
            $segments = explode('.', $response['id_token']);
            if (count($segments) === 3) {
                $claims = json_decode(base64_decode(strtr($segments[1], '-_', '+/')), true);
                if (is_array($claims)) {
                    $account = $claims['email'] ?? '';
                }
            }
        }
        if ($account === '') {
            try {
                $profile = $client->request('GET', '/users/me/profile');
                $account = $profile['emailAddress'] ?? '';
            } catch (Exception $ignored) {
                $account = '';
            }
        }
        if ($account !== '') {
            gg_oauth_save_setting('google_account', $account);
        }
        if (isset($_SESSION['admin_id'])) {
            try { logAdminActivity($_SESSION['admin_id'], 'connect_gmail_mailbox', 'system', null, null, $account !== '' ? $account : null); } catch (Exception $ignored) {}
        }
        gg_oauth_flash('success', 'Gmail mailbox connected' . ($account !== '' ? ' as ' . $account : '') . '. The report fetcher will read it on its next run.');
    } catch (Exception $e) {
        gg_oauth_flash('danger', 'Google sign-in failed: ' . $e->getMessage());
    }
}

gg_oauth_flash('danger', 'Google sign-in failed: no authorization code was returned.');
