<?php
/**
 * DMARCConsole Microsoft 365 connect flow (Phase 3.37).
 *
 * Handles the OAuth 2.0 delegated sign-in that connects a Microsoft 365
 * mailbox as the report-ingestion source:
 *
 *   GET  ?action=start       (signed-in super admin) -> redirect to Microsoft
 *   GET  ?code=...&state=... (the registered redirect URI) -> exchange + store
 *   POST ?action=disconnect  (CSRF-checked) -> forget the stored tokens
 *
 * The redirect URI registered in the tenant's app registration must be
 * exactly:  <panel URL>/oauth/microsoft_callback.php
 *
 * Tokens live in admin_settings (ms_refresh_token / ms_access_token /
 * ms_token_expires / ms_account) and are never echoed back to the page.
 */

require_once '../inc/bootstrap.php';
require_once __DIR__ . '/../../inc/graph_client.php';

requireAdminLogin();
if (!hasAdminPermission('manage_settings')) {
    header('Location: /403.php');
    exit();
}

function ms_oauth_redirect_uri() {
    $base = defined('APP_URL') ? (string)APP_URL : '';
    if ($base === '') {
        global $conn;
        $base = (string)(dmarc_resolve_key('app_url', dmarc_load_db_settings($conn)) ?? '');
    }
    return rtrim($base, '/') . '/oauth/microsoft_callback.php';
}

function ms_oauth_flash($type, $text) {
    $_SESSION['ms_flash'] = ['type' => $type, 'text' => $text];
    header('Location: /settings/index.php');
    exit();
}

function ms_oauth_client() {
    global $conn;
    $db_settings = dmarc_load_db_settings($conn);
    $tenant = (string)(dmarc_resolve_key('ms_tenant_id', $db_settings) ?? '');
    $client_id = (string)(dmarc_resolve_key('ms_client_id', $db_settings) ?? '');
    $secret = (string)(dmarc_resolve_key('ms_client_secret', $db_settings) ?? '');
    if ($tenant === '' || $client_id === '' || $secret === '') {
        ms_oauth_flash('danger', 'Microsoft 365 is not configured yet: save the tenant ID, client ID and client secret in Settings first.');
    }
    return new DmarcGraphClient($tenant, $client_id, $secret, dmarc_ms_token_store_mysqli($conn));
}

function ms_oauth_save_setting($key, $value) {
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
    $client = ms_oauth_client();
    $state = bin2hex(random_bytes(16));
    $_SESSION['ms_oauth_state'] = $state;
    $params = [
        'client_id' => (string)(dmarc_resolve_key('ms_client_id', dmarc_load_db_settings($conn)) ?? ''),
        'response_type' => 'code',
        'redirect_uri' => ms_oauth_redirect_uri(),
        'response_mode' => 'query',
        'scope' => DmarcGraphClient::SCOPE,
        'state' => $state,
    ];
    header('Location: ' . $client->authorize_url() . '?' . http_build_query($params));
    exit();
}

if ($action === 'disconnect') {
    // Reached from a Settings-page link, so the CSRF token rides in the
    // query string (the settings form cannot nest a second form); a
    // POSTed csrf_token field is also accepted.
    $given_token = $_REQUEST['token'] ?? ($_POST['csrf_token'] ?? '');
    if ($given_token === '' || !hash_equals($_SESSION['admin_csrf_token'] ?? '', (string)$given_token)) {
        ms_oauth_flash('danger', 'Invalid security token. Please try again.');
    }
    foreach (['ms_refresh_token', 'ms_access_token', 'ms_account'] as $key) {
        ms_oauth_save_setting($key, '');
    }
    ms_oauth_save_setting('ms_token_expires', '0');
    if (isset($_SESSION['admin_id'])) {
        try { logAdminActivity($_SESSION['admin_id'], 'disconnect_microsoft_mailbox', 'system', null, null, null); } catch (Exception $ignored) {}
    }
    ms_oauth_flash('success', 'Microsoft 365 mailbox disconnected. The stored tokens were removed.');
}

// Default: treat the request as the OAuth callback.
if (isset($_GET['error'])) {
    $detail = $_GET['error_description'] ?? $_GET['error'];
    ms_oauth_flash('danger', 'Microsoft sign-in failed: ' . $detail);
}

if (!empty($_GET['code'])) {
    $expected_state = $_SESSION['ms_oauth_state'] ?? '';
    unset($_SESSION['ms_oauth_state']);
    if ($expected_state === '' || !isset($_GET['state']) || !hash_equals($expected_state, (string)$_GET['state'])) {
        ms_oauth_flash('danger', 'Microsoft sign-in failed: the security state did not match. Please try Connect again.');
    }
    try {
        $client = ms_oauth_client();
        $response = $client->exchange_code((string)$_GET['code'], ms_oauth_redirect_uri());
        // The connection has already succeeded at this point (tokens are
        // stored). The account name is only a display label, so resolve
        // it best-effort and never fail the connect over it: prefer the
        // id_token claims; fall back to /me, which a mail-scoped token
        // is not guaranteed to be able to read.
        $account = '';
        if (!empty($response['id_token'])) {
            $segments = explode('.', $response['id_token']);
            if (count($segments) === 3) {
                $claims = json_decode(base64_decode(strtr($segments[1], '-_', '+/')), true);
                if (is_array($claims)) {
                    $account = $claims['preferred_username'] ?? $claims['upn'] ?? $claims['email'] ?? '';
                }
            }
        }
        if ($account === '') {
            try {
                $me = $client->request('GET', '/me?$select=mail,userPrincipalName');
                $account = $me['mail'] ?? $me['userPrincipalName'] ?? '';
            } catch (Exception $ignored) {
                $account = '';
            }
        }
        if ($account !== '') {
            ms_oauth_save_setting('ms_account', $account);
        }
        if (isset($_SESSION['admin_id'])) {
            try { logAdminActivity($_SESSION['admin_id'], 'connect_microsoft_mailbox', 'system', null, null, $account !== '' ? $account : null); } catch (Exception $ignored) {}
        }
        ms_oauth_flash('success', 'Microsoft 365 mailbox connected' . ($account !== '' ? ' as ' . $account : '') . '. The report fetcher will read it on its next run.');
    } catch (Exception $e) {
        ms_oauth_flash('danger', 'Microsoft sign-in failed: ' . $e->getMessage());
    }
}

ms_oauth_flash('danger', 'Microsoft sign-in failed: no authorization code was returned.');
