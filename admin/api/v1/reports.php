<?php
/**
 * API: aggregate DMARC reports.
 *
 *   GET /api/v1/reports.php                          list (newest first)
 *       ?domain_id=N        only this domain
 *       ?days=N             window, default 30, max 365
 *       ?failures_only=1    only reports containing failures
 *       ?limit=N&offset=N   paging, limit default 50, max 200
 *   GET /api/v1/reports.php?id=N                     full detail with
 *                                                    per-source records,
 *                                                    sender identification
 *                                                    and diagnoses
 */

require_once __DIR__ . '/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    api_fail(405, 'method_not_allowed', 'Reports are read-only.');
}

// --- Detail -----------------------------------------------------------
if (isset($_GET['id'])) {
    require_once __DIR__ . '/../../../inc/shared_functions.php';
    $id = intval($_GET['id']);
    $stmt = $conn->prepare('SELECT r.*, d.fqdn AS domain FROM dmarc_reports r JOIN dmarc_domains d ON d.id = r.domain_id WHERE r.id = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $report = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$report) {
        api_fail(404, 'not_found', 'Report not found.');
    }

    $stmt = $conn->prepare("SELECT INET6_NTOA(rr.ip) AS source_ip, rr.rcount, rr.disposition,
            rr.dkim_auth, rr.spf_auth, rr.dkim_auth_all, rr.spf_auth_all,
            rr.header_from, rr.envelope_from, rr.envelope_to, rr.reason,
            CASE rr.dkim_align WHEN 0 THEN 'fail' WHEN 1 THEN 'pass' WHEN 2 THEN 'pass' ELSE 'unknown' END AS dkim_result,
            CASE rr.spf_align WHEN 0 THEN 'fail' WHEN 1 THEN 'pass' WHEN 2 THEN 'pass' ELSE 'unknown' END AS spf_result
        FROM dmarc_rptrecords rr WHERE rr.report_id = ? ORDER BY rr.rcount DESC, rr.ip");
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $result = $stmt->get_result();

    $dispositions = [0 => 'none', 1 => 'quarantine', 2 => 'reject'];
    $records = [];
    $total = 0;
    $failures = 0;
    $geoCache = [];
    $asnCache = [];
    while ($rec = $result->fetch_assoc()) {
        $ip = $rec['source_ip'];
        $hostname = null;
        if ($ip && $ip !== '0.0.0.0') {
            set_error_handler(function () { /* ignore DNS errors */ });
            $h = gethostbyaddr($ip);
            restore_error_handler();
            $hostname = ($h && $h !== $ip) ? $h : null;
            if (!isset($geoCache[$ip])) {
                $geoCache[$ip] = getGeoIPInfo($ip);
                $asnCache[$ip] = getASNInfo($ip);
            }
        }
        $rec['hostname'] = $hostname;
        $rec['geoip'] = $geoCache[$ip] ?? null;
        $rec['asn_info'] = $asnCache[$ip] ?? null;
        $rec['dkim_entries'] = recordDkimEntries($rec);
        $rec['spf_entries'] = recordSpfEntries($rec);
        $service = identifySenderService([
            'dkim' => $rec['dkim_entries'],
            'spf' => $rec['spf_entries'],
            'hostname' => $hostname ?? '',
            'asn_org' => $rec['asn_info']['asn_org'] ?? '',
            'envelope_from' => $rec['envelope_from'] ?? '',
        ]);
        $dmarc = ($rec['dkim_result'] === 'pass' || $rec['spf_result'] === 'pass') ? 'pass' : 'fail';
        $rec['dmarc_result'] = $dmarc;
        $rec['service'] = $service;
        $count = intval($rec['rcount']);
        $total += $count;
        if ($dmarc === 'fail') {
            $failures += $count;
        }
        $records[] = [
            'source_ip' => $ip,
            'hostname' => $hostname,
            'service' => $service,
            'messages' => $count,
            'disposition' => $dispositions[intval($rec['disposition'])] ?? 'none',
            'dmarc' => $dmarc,
            'spf' => ['result' => $rec['spf_result'], 'aligned' => $rec['spf_result'] === 'pass'],
            'dkim' => ['result' => $rec['dkim_result'], 'aligned' => $rec['dkim_result'] === 'pass'],
            'envelope_from' => $rec['envelope_from'],
            'header_from' => $rec['header_from'],
            'diagnosis' => $dmarc === 'fail' ? recordFailureDiagnosis($rec) : '',
        ];
    }
    $stmt->close();

    api_out([
        'id' => intval($report['id']),
        'domain' => $report['domain'],
        'domain_id' => intval($report['domain_id']),
        'org' => $report['org'],
        'external_id' => $report['external_id'],
        'period' => ['begin' => $report['begin_time'], 'end' => $report['end_time']],
        'received_at' => $report['loaded_time'],
        'policy' => [
            'p' => $report['policy_p'], 'sp' => $report['policy_sp'], 'np' => $report['policy_np'],
            'adkim' => $report['policy_adkim'], 'aspf' => $report['policy_aspf'],
            'pct' => $report['policy_pct'], 'fo' => $report['policy_fo'],
        ],
        'messages' => $total,
        'failures' => $failures,
        'records' => $records,
    ]);
}

// --- List -------------------------------------------------------------
$domainId = isset($_GET['domain_id']) ? intval($_GET['domain_id']) : 0;
$days = isset($_GET['days']) ? max(1, min(365, intval($_GET['days']))) : 30;
$failuresOnly = !empty($_GET['failures_only']);
$limit = isset($_GET['limit']) ? max(1, min(200, intval($_GET['limit']))) : 50;
$offset = isset($_GET['offset']) ? max(0, intval($_GET['offset'])) : 0;
$since = date('Y-m-d H:i:s', time() - $days * 86400);

$sql = "SELECT r.id, r.domain_id, d.fqdn AS domain, r.org, r.begin_time, r.end_time, r.loaded_time, r.seen,
    (SELECT COALESCE(SUM(rcount), 0) FROM dmarc_rptrecords WHERE report_id = r.id) AS messages,
    (SELECT COALESCE(SUM(rcount), 0) FROM dmarc_rptrecords WHERE report_id = r.id AND dkim_align = 0 AND spf_align = 0) AS failures
    FROM dmarc_reports r JOIN dmarc_domains d ON d.id = r.domain_id
    WHERE r.begin_time >= ?" . ($domainId ? ' AND r.domain_id = ?' : '') .
    ($failuresOnly ? ' HAVING failures > 0' : '') .
    " ORDER BY r.begin_time DESC LIMIT ? OFFSET ?";
$stmt = $conn->prepare($sql);
if ($domainId) {
    $stmt->bind_param('siii', $since, $domainId, $limit, $offset);
} else {
    $stmt->bind_param('sii', $since, $limit, $offset);
}
$stmt->execute();
$result = $stmt->get_result();
$rows = [];
while ($r = $result->fetch_assoc()) {
    $messages = intval($r['messages']);
    $fails = intval($r['failures']);
    $rows[] = [
        'id' => intval($r['id']),
        'domain' => $r['domain'],
        'domain_id' => intval($r['domain_id']),
        'org' => $r['org'],
        'period' => ['begin' => $r['begin_time'], 'end' => $r['end_time']],
        'received_at' => $r['loaded_time'],
        'messages' => $messages,
        'failures' => $fails,
        'pass_rate' => $messages > 0 ? round(100 * ($messages - $fails) / $messages, 2) : 100.0,
        'seen' => (bool)$r['seen'],
    ];
}
$stmt->close();
api_out($rows, 200, ['count' => count($rows), 'limit' => $limit, 'offset' => $offset, 'days' => $days]);
