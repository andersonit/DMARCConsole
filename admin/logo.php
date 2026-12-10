<?php
/**
 * Serves the admin-uploaded site logo (Settings -> Site Name / Logo).
 *
 * Public by design: the login page displays the logo before anyone is
 * authenticated, and outgoing emails reference this URL. The image is
 * stored in the site_assets table; when no logo has been uploaded this
 * endpoint returns 404 and callers use the built-in logo instead.
 */
require_once __DIR__ . '/inc/bootstrap.php';

$mime = null;
$data = null;
try {
    if (isset($pdo)) {
        $stmt = $pdo->prepare("SELECT mime_type, data FROM site_assets WHERE asset_key = 'logo'");
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
    } else {
        $stmt = $conn->prepare("SELECT mime_type, data FROM site_assets WHERE asset_key = 'logo'");
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
    }
    if ($row) {
        $mime = $row['mime_type'];
        $data = $row['data'];
    }
} catch (Exception $e) {
    // Table missing (pre-migration install) or DB error: behave as no logo.
}

if ($data === null) {
    http_response_code(404);
    exit('No uploaded logo.');
}

header('Content-Type: ' . $mime);
header('Content-Length: ' . strlen($data));
header('Cache-Control: public, max-age=3600');
// An uploaded SVG must never execute as a document in this origin.
header("Content-Security-Policy: script-src 'none'; sandbox");
echo $data;
