<?php
/**
 * API: monitored domains.
 *
 *   GET  /api/v1/domains.php            list all domains with DNS status
 *   GET  /api/v1/domains.php?id=N       one domain, full DNS detail
 *   POST /api/v1/domains.php            {"fqdn": "example.com"} — add a
 *                                       domain (runs the DNS check, like
 *                                       the panel's Add Domain)
 */

require_once __DIR__ . '/bootstrap.php';

function api_domain_shape($row) {
    $dns = null;
    if ($row['dom_id'] !== null) {
        $st = function ($v) {
            return $v === null ? 'not_checked' : ($v ? 'pass' : 'fail');
        };
        $dns = [
            'overall' => $st($row['dns_status'] === null ? null : intval($row['dns_status'])),
            'spf' => ['status' => $st($row['spf_status'] === null ? null : intval($row['spf_status'])), 'record' => $row['spf_rec']],
            'dkim' => ['status' => $st($row['dkim_status'] === null ? null : intval($row['dkim_status'])), 'record' => $row['dkim_rec']],
            'dmarc' => ['status' => $st($row['dmarc_status'] === null ? null : intval($row['dmarc_status'])), 'record' => $row['dmarc_rec'], 'policy' => $row['dmarc_policy']],
            'tls_rpt' => ['status' => $st($row['tlsrpt_status'] === null ? null : intval($row['tlsrpt_status'])), 'record' => $row['tlsrpt_rec']],
            'mta_sts' => ['status' => $st($row['mtasts_status'] === null ? null : intval($row['mtasts_status'])), 'record' => $row['mtasts_rec']],
            'last_checked' => $row['dns_last_checked'],
        ];
    }
    return [
        'id' => intval($row['id']),
        'fqdn' => $row['fqdn'],
        'active' => (bool)$row['active'],
        'created_at' => $row['created_time'],
        'dns' => $dns,
    ];
}

$select = 'SELECT d.id, d.fqdn, d.active, d.created_time,
    s.dom_id, s.spf_rec, s.spf_status, s.dkim_rec, s.dkim_status,
    s.dmarc_rec, s.dmarc_policy, s.dmarc_status, s.tlsrpt_rec, s.tlsrpt_status,
    s.mtasts_rec, s.mtasts_status, s.dns_status, s.dns_last_checked
    FROM dmarc_domains d
    LEFT JOIN dmarc_dns_status s ON s.dom_id = d.id';

$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    if (isset($_GET['id'])) {
        $id = intval($_GET['id']);
        $stmt = $conn->prepare($select . ' WHERE d.id = ?');
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row) {
            api_fail(404, 'not_found', 'Domain not found.');
        }
        api_out(api_domain_shape($row));
    }
    $rows = [];
    $result = $conn->query($select . ' ORDER BY d.fqdn');
    while ($row = $result->fetch_assoc()) {
        $rows[] = api_domain_shape($row);
    }
    api_out($rows, 200, ['count' => count($rows)]);
}

if ($method === 'POST') {
    $body = api_body();
    $fqdn = strtolower(trim($body['fqdn'] ?? ''));
    if (!preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/', $fqdn)) {
        api_fail(422, 'invalid_domain', 'Provide a valid domain name in "fqdn".');
    }
    $stmt = $conn->prepare('SELECT id FROM dmarc_domains WHERE fqdn = ?');
    $stmt->bind_param('s', $fqdn);
    $stmt->execute();
    $exists = (bool)$stmt->get_result()->fetch_row();
    $stmt->close();
    if ($exists) {
        api_fail(409, 'domain_exists', 'That domain is already monitored.');
    }
    $domain_cap = dmarc_domain_cap_status($conn);
    if ($domain_cap['reached']) {
        api_fail(403, 'domain_limit_reached', 'This instance has reached its plan limit of ' . $domain_cap['limit'] . ' monitored domains. Upgrade the plan to add more domains.');
    }
    $stmt = $conn->prepare('INSERT INTO dmarc_domains (fqdn, active, created_time, updated_time) VALUES (?, 1, NOW(), NOW())');
    $stmt->bind_param('s', $fqdn);
    $stmt->execute();
    $id = $stmt->insert_id;
    $stmt->close();

    // Same as the panel: a new domain gets its first DNS check inline.
    $dnsError = null;
    try {
        require_once __DIR__ . '/../../inc/dns_check_functions.php';
        runDomainDnsCheck($conn, $id, $fqdn, getDmarcReportAddress($conn));
    } catch (Throwable $e) {
        $dnsError = 'Domain added, but the initial DNS check failed.';
    }

    $stmt = $conn->prepare($select . ' WHERE d.id = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $out = api_domain_shape($row);
    if ($dnsError) {
        $out['dns_check_error'] = $dnsError;
    }
    api_out($out, 201);
}

api_fail(405, 'method_not_allowed', 'Method not allowed on this endpoint.');
