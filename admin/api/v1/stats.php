<?php
/**
 * API: headline statistics — the numbers a monitoring dashboard wants.
 *
 *   GET /api/v1/stats.php                 all domains
 *   GET /api/v1/stats.php?domain_id=N     one domain
 *   GET /api/v1/stats.php?days=N          window, default 30, max 365
 *
 * A record counts as failed when neither SPF nor DKIM passed with
 * alignment (the RFC 7489 rule the panel uses everywhere).
 */

require_once __DIR__ . '/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    api_fail(405, 'method_not_allowed', 'Stats are read-only.');
}

$domainId = isset($_GET['domain_id']) ? intval($_GET['domain_id']) : 0;
$days = isset($_GET['days']) ? max(1, min(365, intval($_GET['days']))) : 30;
$since = date('Y-m-d H:i:s', time() - $days * 86400);
$domainClause = $domainId ? ' AND r.domain_id = ' . $domainId : '';

// Totals
$row = $conn->query("SELECT COUNT(DISTINCT r.id) AS reports,
        COALESCE(SUM(rec.rcount), 0) AS messages,
        COALESCE(SUM(CASE WHEN rec.dkim_align = 0 AND rec.spf_align = 0 THEN rec.rcount ELSE 0 END), 0) AS failures
    FROM dmarc_reports r
    LEFT JOIN dmarc_rptrecords rec ON rec.report_id = r.id
    WHERE r.begin_time >= '" . $conn->real_escape_string($since) . "'$domainClause")->fetch_assoc();
$messages = intval($row['messages']);
$failures = intval($row['failures']);
$out = [
    'days' => $days,
    'reports' => intval($row['reports']),
    'messages' => $messages,
    'failures' => $failures,
    'pass_rate' => $messages > 0 ? round(100 * ($messages - $failures) / $messages, 2) : 100.0,
];

// Per-domain breakdown (only meaningful across all domains)
if (!$domainId) {
    $out['domains'] = [];
    $result = $conn->query("SELECT d.id, d.fqdn,
            COUNT(DISTINCT r.id) AS reports,
            COALESCE(SUM(rec.rcount), 0) AS messages,
            COALESCE(SUM(CASE WHEN rec.dkim_align = 0 AND rec.spf_align = 0 THEN rec.rcount ELSE 0 END), 0) AS failures
        FROM dmarc_domains d
        LEFT JOIN dmarc_reports r ON r.domain_id = d.id AND r.begin_time >= '" . $conn->real_escape_string($since) . "'
        LEFT JOIN dmarc_rptrecords rec ON rec.report_id = r.id
        WHERE d.active = 1
        GROUP BY d.id, d.fqdn ORDER BY messages DESC");
    while ($d = $result->fetch_assoc()) {
        $m = intval($d['messages']);
        $f = intval($d['failures']);
        $out['domains'][] = [
            'id' => intval($d['id']),
            'fqdn' => $d['fqdn'],
            'reports' => intval($d['reports']),
            'messages' => $m,
            'failures' => $f,
            'pass_rate' => $m > 0 ? round(100 * ($m - $f) / $m, 2) : 100.0,
        ];
    }
}

// Top failing sources in the window
$out['top_failing_sources'] = [];
$result = $conn->query("SELECT INET6_NTOA(rec.ip) AS ip, SUM(rec.rcount) AS failures
    FROM dmarc_rptrecords rec
    JOIN dmarc_reports r ON r.id = rec.report_id
    WHERE r.begin_time >= '" . $conn->real_escape_string($since) . "'$domainClause
      AND rec.dkim_align = 0 AND rec.spf_align = 0
    GROUP BY rec.ip ORDER BY failures DESC LIMIT 10");
while ($s = $result->fetch_assoc()) {
    $out['top_failing_sources'][] = ['ip' => $s['ip'], 'failures' => intval($s['failures'])];
}

api_out($out);
