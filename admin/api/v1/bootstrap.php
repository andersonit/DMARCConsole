<?php
/**
 * DMARCConsole public API — shared bootstrap.
 *
 * Authentication is a bearer token created in the panel
 * (Settings → API Tokens, super_admin only). Only the SHA-256 hash of
 * each token is stored (api_tokens table); the token itself is shown
 * once at creation. Every response is JSON:
 *
 *   success: {"data": ...}            (some endpoints add "meta")
 *   failure: {"error": {"code": "...", "message": "..."}}
 *
 * This bootstrap deliberately does NOT use the panel's session auth —
 * the API is for scripts, not browsers.
 */

require_once __DIR__ . '/../../../config/conf.php';
require_once __DIR__ . '/../../../inc/config_resolver.php';

header('Content-Type: application/json');

function api_fail($status, $code, $message) {
    http_response_code($status);
    echo json_encode(['error' => ['code' => $code, 'message' => $message]]);
    exit;
}

function api_out($data, $status = 200, $meta = null) {
    http_response_code($status);
    $out = ['data' => $data];
    if ($meta !== null) {
        $out['meta'] = $meta;
    }
    echo json_encode($out);
    exit;
}

function api_body() {
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        api_fail(400, 'invalid_json', 'Request body must be a JSON object.');
    }
    return $decoded;
}

$conn = dmarc_open_bootstrap_db();
if (!$conn) {
    api_fail(500, 'server_error', 'Database connection failed.');
}
$conn->set_charset('utf8mb4');

// --- Bearer token authentication -------------------------------------
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
if (!preg_match('/^Bearer\s+(.+)$/i', trim($auth), $m)) {
    api_fail(401, 'unauthorized', 'Missing or malformed Authorization header. Use: Authorization: Bearer <token>');
}
$tokenHash = hash('sha256', trim($m[1]));
$stmt = $conn->prepare('SELECT id, name FROM api_tokens WHERE token_hash = ? AND is_active = 1');
$stmt->bind_param('s', $tokenHash);
$stmt->execute();
$apiToken = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$apiToken) {
    api_fail(401, 'unauthorized', 'Invalid or revoked API token.');
}
$conn->query('UPDATE api_tokens SET last_used_at = NOW() WHERE id = ' . intval($apiToken['id']));
