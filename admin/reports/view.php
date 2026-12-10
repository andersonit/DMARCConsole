<?php
/**
 * Admin Reports - View Individual Report Details
 */

require_once __DIR__ . '/../inc/bootstrap.php';
require_once __DIR__ . '/../../inc/shared_functions.php'; // getGeoIPInfo(), getASNInfo(), identifySenderService()

// Check permissions
requireAdminLogin();
if (!hasAdminPermission('view_reports')) {
    http_response_code(403);
    echo '<div class="alert alert-danger">Access denied.</div>';
    exit();
}

$report_id = intval($_GET['report_id'] ?? 0);

if (!$report_id) {
    echo '<div class="alert alert-danger">Invalid report ID.</div>';
    exit();
}

try {
    // Get report details
    $report_query = $conn->prepare("
        SELECT 
            r.id,
            r.org,
            r.external_id,
            r.email,
            r.extra_contact_info,
            r.policy_adkim,
            r.policy_aspf,
            r.policy_p,
            r.policy_sp,
            r.policy_pct,
            r.policy_fo,
            r.begin_time,
            r.end_time,
            r.loaded_time,
            r.seen,
            dd.fqdn as domain
        FROM dmarc_reports r
        JOIN dmarc_domains dd ON r.domain_id = dd.id
        WHERE r.id = ?
    ");
    $report_query->bind_param("i", $report_id);
    $report_query->execute();
    $report_result = $report_query->get_result();
    $report = $report_result->fetch_assoc();
    // Phase 2.9: friendly reporter name for display (stored org untouched).
    $org_display = $report ? reportingOrgDisplayName($report['org']) : '';
    $org_title = ($report && $org_display !== (string)$report['org'])
        ? ' title="Reported as: ' . htmlspecialchars((string)$report['org'], ENT_QUOTES) . '"'
        : '';
    
    if (!$report) {
        echo '<div class="alert alert-danger">Report not found.</div>';
        exit();
    }
    
    // Mark report as seen
    if (!$report['seen']) {
        $mark_seen = $conn->prepare("UPDATE dmarc_reports SET seen = 1 WHERE id = ?");
        $mark_seen->bind_param("i", $report_id);
        $mark_seen->execute();
    }
    
    // Get report records with enhanced details
    $records_query = $conn->prepare("
        SELECT 
            INET6_NTOA(rr.ip) as source_ip,
            rr.rcount as message_count,
            CASE rr.disposition 
                WHEN 0 THEN 'none'
                WHEN 1 THEN 'quarantine'
                WHEN 2 THEN 'reject'
                ELSE 'unknown'
            END as disposition,
            rr.dkim_auth,
            rr.dkim_auth_all,
            rr.spf_auth,
            rr.spf_auth_all,
            CASE rr.dkim_align 
                WHEN 0 THEN 'fail'
                WHEN 1 THEN 'pass'
                WHEN 2 THEN 'pass'
                ELSE 'unknown'
            END as dkim_result,
            CASE rr.spf_align 
                WHEN 0 THEN 'fail'
                WHEN 1 THEN 'pass'
                WHEN 2 THEN 'pass'
                ELSE 'unknown'
            END as spf_result,
            rr.header_from,
            rr.envelope_from,
            rr.envelope_to,
            rr.reason
        FROM dmarc_rptrecords rr
        WHERE rr.report_id = ?
        ORDER BY rr.rcount DESC, rr.ip
    ");
    $records_query->bind_param("i", $report_id);
    $records_query->execute();
    $records_result = $records_query->get_result();
    
    $records = [];
    $total_messages = 0;
    $auth_failures = 0;
    $disposition_counts = ['none' => 0, 'quarantine' => 0, 'reject' => 0];

    // Phase 2.7: per-IP lookup caches (a report often repeats sources)
    $geoip_cache = [];
    $asn_cache = [];

    while ($record = $records_result->fetch_assoc()) {
        // Perform reverse DNS lookup with caching
        $hostname = 'N/A';
        $ip = $record['source_ip'];
        
        if ($ip && $ip !== '0.0.0.0') {
            set_error_handler(function() { /* ignore errors */ });
            $hostname = gethostbyaddr($ip);
            restore_error_handler();
            
            if ($hostname === $ip) {
                $hostname = 'N/A';
            }
        }
        
        $record['hostname'] = $hostname;
        
        // DMARC verdict (RFC 7489): a record passes when SPF *or* DKIM
        // passed with alignment (the *_align columns store the reporter's
        // policy_evaluated results). It fails only when both fail.
        $record['dmarc_result'] = ($record['dkim_result'] === 'pass' || $record['spf_result'] === 'pass') ? 'pass' : 'fail';

        // --- Phase 2.7: sender identification -------------------------
        // Full auth entry sets (JSON columns, legacy fallback)
        $record['dkim_entries'] = recordDkimEntries($record);
        $record['spf_entries'] = recordSpfEntries($record);

        // GeoIP + ASN for this source (cached per IP)
        if ($ip && $ip !== '0.0.0.0') {
            if (!isset($geoip_cache[$ip])) {
                $geoip_cache[$ip] = getGeoIPInfo($ip);
                $asn_cache[$ip] = getASNInfo($ip);
            }
            $record['geoip'] = $geoip_cache[$ip];
            $record['asn_info'] = $asn_cache[$ip];
        } else {
            $record['geoip'] = null;
            $record['asn_info'] = null;
        }

        // Best-effort sending-service identification from the evidence
        $record['service'] = identifySenderService([
            'dkim' => $record['dkim_entries'],
            'spf' => $record['spf_entries'],
            'hostname' => $record['hostname'],
            'asn_org' => $record['asn_info']['asn_org'] ?? '',
            'envelope_from' => $record['envelope_from'] ?? ''
        ]);

        // Plain-language failure diagnosis (empty for passing records)
        $record['diagnosis'] = recordFailureDiagnosis($record);

        // Calculate statistics
        $total_messages += $record['message_count'];
        if ($record['dmarc_result'] === 'fail') {
            $auth_failures += $record['message_count'];
        }
        $disposition_counts[$record['disposition']] += $record['message_count'];
        
        $records[] = $record;
    }
    
    // Phase 2.7: each record's share of the report's total volume —
    // a failing trickle reads differently from a failing flood.
    foreach ($records as &$rec) {
        $rec['share_pct'] = $total_messages > 0 ? ($rec['message_count'] / $total_messages) * 100 : 0;
    }
    unset($rec);

    // Phase 2.7: per-sender rollup — records grouped by identified
    // service where possible, else by ASN org / hostname / IP, so the
    // admin can triage by sender before reading individual rows.
    $sender_groups = [];
    foreach ($records as $rec) {
        if (!empty($rec['service'])) {
            $gkey = 'svc:' . $rec['service']['label'];
            $gname = $rec['service']['label'];
            $gkind = 'Identified service';
        } elseif (!empty($rec['asn_info']['asn_org']) && !in_array($rec['asn_info']['asn_org'], ['Unknown', 'Private/Local', 'Database not found', 'Lookup failed', 'Invalid IP'], true)) {
            $gkey = 'asn:' . $rec['asn_info']['asn_org'];
            $gname = $rec['asn_info']['asn_org'];
            $gkind = 'ASN organisation';
        } elseif ($rec['hostname'] !== 'N/A') {
            $gkey = 'host:' . $rec['hostname'];
            $gname = $rec['hostname'];
            $gkind = 'Hostname';
        } else {
            $gkey = 'ip:' . $rec['source_ip'];
            $gname = $rec['source_ip'];
            $gkind = 'Source IP';
        }
        if (!isset($sender_groups[$gkey])) {
            $sender_groups[$gkey] = ['name' => $gname, 'kind' => $gkind, 'sources' => 0, 'messages' => 0, 'pass' => 0, 'fail' => 0];
        }
        $sender_groups[$gkey]['sources']++;
        $sender_groups[$gkey]['messages'] += $rec['message_count'];
        if ($rec['dmarc_result'] === 'pass') {
            $sender_groups[$gkey]['pass'] += $rec['message_count'];
        } else {
            $sender_groups[$gkey]['fail'] += $rec['message_count'];
        }
    }
    uasort($sender_groups, function ($a, $b) { return $b['messages'] <=> $a['messages']; });

    // Calculate failure rate
    $failure_rate = $total_messages > 0 ? ($auth_failures / $total_messages) * 100 : 0;

    // Phase 3.18: prev/next follow the reports list order (end_time DESC,
    // id DESC tiebreak) - Previous is the row above in the list (newer),
    // Next is the row below it (older).
    $prev_query = $conn->prepare("SELECT id FROM dmarc_reports WHERE (end_time > ? OR (end_time = ? AND id > ?)) ORDER BY end_time ASC, id ASC LIMIT 1");
    $prev_query->bind_param("ssi", $report['end_time'], $report['end_time'], $report_id);
    $prev_query->execute();
    $prev_id = $prev_query->get_result()->fetch_assoc()['id'] ?? null;

    $next_query = $conn->prepare("SELECT id FROM dmarc_reports WHERE (end_time < ? OR (end_time = ? AND id < ?)) ORDER BY end_time DESC, id DESC LIMIT 1");
    $next_query->bind_param("ssi", $report['end_time'], $report['end_time'], $report_id);
    $next_query->execute();
    $next_id = $next_query->get_result()->fetch_assoc()['id'] ?? null;
    
} catch (Exception $e) {
    echo '<div class="alert alert-danger">Error loading report: ' . htmlspecialchars($e->getMessage()) . '</div>';
    exit();
}
?>

<?php
// Phase 3.16: full page (this used to be a chrome-less fragment fetched
// into the list page's modal)
$page_title = 'DMARC Report Details';
$page_header = 'DMARC Report for ' . htmlspecialchars($report['domain']);
$page_description = 'DMARC aggregate report (RFC 7489) from ' . htmlspecialchars($org_display);
$page_actions = '
    <div class="btn-group" role="group" aria-label="Report navigation">
        ' . ($prev_id
            ? '<a href="/reports/view.php?report_id=' . intval($prev_id) . '" class="btn btn-outline-secondary"><i class="bi bi-chevron-left me-1"></i>Previous Report</a>'
            : '<a class="btn btn-outline-secondary disabled" aria-disabled="true"><i class="bi bi-chevron-left me-1"></i>Previous Report</a>') . '
        <a href="/reports/" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-2"></i>Back to DMARC Reports</a>
        ' . ($next_id
            ? '<a href="/reports/view.php?report_id=' . intval($next_id) . '" class="btn btn-outline-secondary">Next Report<i class="bi bi-chevron-right ms-1"></i></a>'
            : '<a class="btn btn-outline-secondary disabled" aria-disabled="true">Next Report<i class="bi bi-chevron-right ms-1"></i></a>') . '
    </div>
';

include __DIR__ . '/../inc/header.php';
?>

<!-- Summary Cards -->
<div class="row mb-4">
    <div class="col-md-3">
        <div class="card bg-primary text-white">
            <div class="card-body text-center">
                <div class="h4 mb-1"><?php echo number_format($total_messages); ?></div>
                <div class="small">Total Messages</div>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card bg-<?php echo $auth_failures > 0 ? 'danger' : 'success'; ?> text-white">
            <div class="card-body text-center">
                <div class="h4 mb-1"><?php echo number_format($auth_failures); ?></div>
                <div class="small">Auth Failures</div>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card bg-info text-white">
            <div class="card-body text-center">
                <div class="h4 mb-1"><?php echo number_format($failure_rate, 1); ?>%</div>
                <div class="small">Failure Rate</div>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card bg-secondary text-white">
            <div class="card-body text-center">
                <div class="h4 mb-1"><?php echo count($records); ?></div>
                <div class="small">Unique Sources</div>
            </div>
        </div>
    </div>
</div>

<!-- DMARC Verdict -->
<?php if ($total_messages > 0): ?>
<div class="alert alert-<?php echo $auth_failures == 0 ? 'success' : 'danger'; ?> d-flex align-items-center mb-4" role="alert">
    <i class="bi <?php echo $auth_failures == 0 ? 'bi-check-circle-fill' : 'bi-x-circle-fill'; ?> fs-4 me-3"></i>
    <div>
        <?php if ($auth_failures == 0): ?>
            <strong>All <?php echo number_format($total_messages); ?> message<?php echo $total_messages == 1 ? '' : 's'; ?> passed DMARC</strong>
        <?php else: ?>
            <strong><?php echo number_format($auth_failures); ?> of <?php echo number_format($total_messages); ?> messages failed DMARC</strong>
            <span class="ms-2">(<?php echo number_format($total_messages - $auth_failures); ?> passed)</span>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<!-- Domain and Report Info -->
<div class="row mb-4">
    <div class="col-md-6">
        <div class="card">
            <div class="card-header">
                <h5 class="card-title mb-0">
                    <i class="bi bi-globe me-2"></i>Domain Information
                </h5>
            </div>
            <div class="card-body">
                <dl class="row mb-0">
                    <dt class="col-sm-4">Domain:</dt>
                    <dd class="col-sm-8">
                        <span class="fw-bold"><?php echo htmlspecialchars($report['domain']); ?></span>
                    </dd>
                    <dt class="col-sm-4">Reporting Org:</dt>
                    <dd class="col-sm-8"<?php echo $org_title; ?>><?php echo htmlspecialchars($org_display); ?></dd>
                </dl>
            </div>
        </div>
    </div>
    
    <div class="col-md-6">
        <div class="card">
            <div class="card-header">
                <h5 class="card-title mb-0">
                    <i class="bi bi-info-circle me-2"></i>Report Information
                </h5>
            </div>
            <div class="card-body">
                <dl class="row mb-0">
                    <dt class="col-sm-4">Reporting Org:</dt>
                    <dd class="col-sm-8"<?php echo $org_title; ?>><?php echo htmlspecialchars($org_display); ?></dd>
                    
                    <dt class="col-sm-4">Report ID:</dt>
                    <dd class="col-sm-8"><?php echo htmlspecialchars($report['external_id']); ?></dd>

                    <dt class="col-sm-4">Period:</dt>
                    <dd class="col-sm-8"><?php echo date('M j, Y', strtotime($report['begin_time'])); ?> &ndash; <?php echo date('M j, Y', strtotime($report['end_time'])); ?></dd>

                    <dt class="col-sm-4">Contact Email:</dt>
                    <dd class="col-sm-8">
                        <a href="mailto:<?php echo htmlspecialchars($report['email']); ?>">
                            <?php echo htmlspecialchars($report['email']); ?>
                        </a>
                    </dd>
                    
                    <dt class="col-sm-4">Loaded:</dt>
                    <dd class="col-sm-8"><?php echo date('M j, Y g:i A', strtotime($report['loaded_time'])); ?></dd>
                </dl>
            </div>
        </div>
    </div>
</div>

<!-- DMARC Policy -->
<div class="row mb-4">
    <div class="col-md-12">
        <div class="card">
            <div class="card-header">
                <h5 class="card-title mb-0">
                    <i class="bi bi-shield me-2"></i>DMARC Policy Configuration
                </h5>
            </div>
            <div class="card-body">
                <div class="row">
                    <div class="col-md-2">
                        <strong>Policy (p):</strong>
                        <span class="badge bg-<?php echo $report['policy_p'] === 'reject' ? 'danger' : ($report['policy_p'] === 'quarantine' ? 'warning' : 'secondary'); ?>">
                            <?php echo strtoupper($report['policy_p'] ?? 'none'); ?>
                        </span>
                    </div>
                    <div class="col-md-2">
                        <strong>Subdomain (sp):</strong>
                        <span class="badge bg-secondary">
                            <?php echo strtoupper($report['policy_sp'] ?? 'inherit'); ?>
                        </span>
                    </div>
                    <div class="col-md-2">
                        <strong>DKIM Alignment:</strong>
                        <span class="badge bg-info">
                            <?php echo strtoupper($report['policy_adkim'] ?? 'relaxed'); ?>
                        </span>
                    </div>
                    <div class="col-md-2">
                        <strong>SPF Alignment:</strong>
                        <span class="badge bg-info">
                            <?php echo strtoupper($report['policy_aspf'] ?? 'relaxed'); ?>
                        </span>
                    </div>
                    <div class="col-md-2">
                        <strong>Percentage:</strong>
                        <span class="badge bg-primary">
                            <?php echo ($report['policy_pct'] ?? 100); ?>%
                        </span>
                    </div>
                    <div class="col-md-2">
                        <strong>Failure Options:</strong>
                        <?php
                        $policy_fo = strtolower(trim((string)($report['policy_fo'] ?? '')));
                        $fo_tooltips = [
                            '0' => 'Forensic report only when both SPF and DKIM fail',
                            '1' => 'Forensic report when either SPF or DKIM fails',
                            'd' => 'Forensic reports for DKIM failures',
                            's' => 'Forensic reports for SPF failures',
                        ];
                        ?>
                        <?php if ($policy_fo === ''): ?>
                            <span class="badge bg-light text-muted border" title="No failure reporting options (fo) were published in the DMARC record for this report">Not set</span>
                        <?php else: ?>
                            <span class="badge bg-secondary"<?php echo isset($fo_tooltips[$policy_fo]) ? ' title="' . $fo_tooltips[$policy_fo] . '"' : ''; ?>>
                                <?php echo strtoupper($policy_fo); ?>
                            </span>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Disposition Summary -->
<div class="row mb-4">
    <div class="col-md-12">
        <div class="card">
            <div class="card-header">
                <h5 class="card-title mb-0">
                    <i class="bi bi-pie-chart me-2"></i>Message Disposition Summary
                </h5>
            </div>
            <div class="card-body">
                <div class="row text-center">
                    <div class="col-md-4">
                        <div class="h3 text-secondary"><?php echo number_format($disposition_counts['none']); ?></div>
                        <div class="text-muted">None (Delivered)</div>
                        <div class="progress mt-2" style="height: 6px;">
                            <div class="progress-bar bg-secondary" style="width: <?php echo $total_messages > 0 ? ($disposition_counts['none'] / $total_messages) * 100 : 0; ?>%"></div>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="h3 text-warning"><?php echo number_format($disposition_counts['quarantine']); ?></div>
                        <div class="text-muted">Quarantined</div>
                        <div class="progress mt-2" style="height: 6px;">
                            <div class="progress-bar bg-warning" style="width: <?php echo $total_messages > 0 ? ($disposition_counts['quarantine'] / $total_messages) * 100 : 0; ?>%"></div>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="h3 text-danger"><?php echo number_format($disposition_counts['reject']); ?></div>
                        <div class="text-muted">Rejected</div>
                        <div class="progress mt-2" style="height: 6px;">
                            <div class="progress-bar bg-danger" style="width: <?php echo $total_messages > 0 ? ($disposition_counts['reject'] / $total_messages) * 100 : 0; ?>%"></div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Sender Rollup (Phase 2.7) -->
<?php if (count($records) > 1 && !empty($sender_groups)): ?>
<div class="card mb-4">
    <div class="card-header">
        <h5 class="card-title mb-0">
            <i class="bi bi-people me-2"></i>Senders in this Report
        </h5>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Sender</th>
                        <th class="text-center">Sources</th>
                        <th class="text-center">Messages</th>
                        <th class="text-center">Share</th>
                        <th style="min-width: 180px;">Pass / Fail</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($sender_groups as $group): ?>
                        <?php $group_share = $total_messages > 0 ? ($group['messages'] / $total_messages) * 100 : 0; ?>
                        <?php $group_pass_pct = $group['messages'] > 0 ? ($group['pass'] / $group['messages']) * 100 : 0; ?>
                        <tr>
                            <td>
                                <span class="fw-semibold"><?php echo htmlspecialchars($group['name']); ?></span>
                                <div class="small text-muted"><?php echo htmlspecialchars($group['kind']); ?></div>
                            </td>
                            <td class="text-center"><?php echo number_format($group['sources']); ?></td>
                            <td class="text-center fw-bold"><?php echo number_format($group['messages']); ?></td>
                            <td class="text-center"><?php echo number_format($group_share, 1); ?>%</td>
                            <td>
                                <div class="progress" style="height: 6px;">
                                    <div class="progress-bar bg-success" style="width: <?php echo $group_pass_pct; ?>%"></div>
                                    <div class="progress-bar bg-danger" style="width: <?php echo 100 - $group_pass_pct; ?>%"></div>
                                </div>
                                <div class="small text-muted mt-1">
                                    <?php echo number_format($group['pass']); ?> pass &middot; <?php echo number_format($group['fail']); ?> fail
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- Detailed Records -->
<div class="card">
    <div class="card-header">
        <div class="d-flex justify-content-between align-items-center">
            <h5 class="card-title mb-0">
                <i class="bi bi-list-ul me-2"></i>Detailed Records
                <span class="badge bg-secondary"><?php echo count($records); ?></span>
            </h5>
        </div>
    </div>
    <div class="card-body p-0">
        <?php if (empty($records)): ?>
            <div class="text-center py-4">
                <i class="bi bi-inbox display-4 text-muted"></i>
                <h5 class="mt-3">No Records Found</h5>
                <p class="text-muted">This report contains no detailed records.</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Source</th>
                            <th>Sender</th>
                            <th class="text-center">Messages</th>
                            <th class="text-center">Disposition</th>
                            <th class="text-center">DMARC</th>
                            <th class="text-center">DKIM</th>
                            <th class="text-center">SPF</th>
                            <th>Header From</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($records as $record): ?>
                            <tr class="<?php echo ($record['dmarc_result'] === 'fail') ? 'table-warning' : ''; ?>">
                                <td>
                                    <code><?php echo htmlspecialchars($record['source_ip']); ?></code>
                                    <?php if ($record['hostname'] !== 'N/A'): ?>
                                        <div class="small text-muted text-truncate" style="max-width: 220px;" title="<?php echo htmlspecialchars($record['hostname']); ?>">
                                            <?php echo htmlspecialchars($record['hostname']); ?>
                                        </div>
                                    <?php endif; ?>
                                    <?php if (!empty($record['geoip']) && $record['geoip']['success'] && $record['geoip']['country_code'] !== 'XX'): ?>
                                        <?php
                                        $geo_parts = [];
                                        if (($record['geoip']['city'] ?? 'Unknown') !== 'Unknown') $geo_parts[] = $record['geoip']['city'];
                                        if (($record['geoip']['country'] ?? 'Unknown') !== 'Unknown') $geo_parts[] = $record['geoip']['country'];
                                        ?>
                                        <?php if (!empty($geo_parts)): ?>
                                            <div class="small text-muted">
                                                <i class="bi bi-geo-alt me-1"></i><?php echo htmlspecialchars(implode(', ', $geo_parts)); ?>
                                            </div>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                    <?php if (!empty($record['asn_info']) && !empty($record['asn_info']['asn'])): ?>
                                        <div class="small text-muted" title="Autonomous system">
                                            AS<?php echo $record['asn_info']['asn']; ?> &middot; <?php echo htmlspecialchars($record['asn_info']['asn_org']); ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if (!empty($record['service'])): ?>
                                        <span class="badge bg-primary" title="<?php echo htmlspecialchars($record['service']['reason']); ?>">
                                            <?php echo htmlspecialchars($record['service']['label']); ?>
                                        </span>
                                        <div class="small text-muted"><?php echo htmlspecialchars($record['service']['reason']); ?></div>
                                    <?php else: ?>
                                        <span class="text-muted">Unidentified</span>
                                    <?php endif; ?>
                                    <?php if ($record['envelope_from']): ?>
                                        <div class="small text-muted text-truncate" style="max-width: 200px;" title="<?php echo htmlspecialchars($record['envelope_from']); ?>">
                                            Env: <?php echo htmlspecialchars($record['envelope_from']); ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center">
                                    <span class="fw-bold"><?php echo number_format($record['message_count']); ?></span>
                                    <div class="small text-muted"><?php echo number_format($record['share_pct'], 1); ?>%</div>
                                </td>
                                <td class="text-center">
                                    <span class="badge bg-<?php echo $record['disposition'] === 'reject' ? 'danger' : ($record['disposition'] === 'quarantine' ? 'warning' : 'secondary'); ?>">
                                        <?php echo ucfirst($record['disposition']); ?>
                                    </span>
                                    <?php if (!empty($record['reason']) && $record['reason'] !== 'none'): ?>
                                        <div class="small text-muted mt-1"><?php echo htmlspecialchars(str_replace('_', ' ', $record['reason'])); ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center">
                                    <span class="badge bg-<?php echo $record['dmarc_result'] === 'pass' ? 'success' : 'danger'; ?>">
                                        <?php echo ucfirst($record['dmarc_result']); ?>
                                    </span>
                                    <?php if ($record['diagnosis']): ?>
                                        <div class="small mt-1 text-start" style="min-width: 200px; max-width: 300px;">
                                            <?php echo htmlspecialchars($record['diagnosis']); ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center">
                                    <span class="badge bg-<?php echo $record['dkim_result'] === 'pass' ? 'success' : 'danger'; ?>">
                                        <?php echo ucfirst($record['dkim_result']); ?>
                                    </span>
                                    <?php if (!empty($record['dkim_entries'])): ?>
                                        <?php foreach ($record['dkim_entries'] as $dkim_entry): ?>
                                            <div class="small text-muted text-start" title="DKIM authentication result">
                                                <?php echo htmlspecialchars($dkim_entry['domain']); ?>: <?php echo htmlspecialchars($dkim_entry['result']); ?><?php if (!empty($dkim_entry['selector'])): ?> &middot; sel <?php echo htmlspecialchars($dkim_entry['selector']); ?><?php endif; ?>
                                            </div>
                                        <?php endforeach; ?>
                                    <?php else: ?>
                                        <div class="small text-muted">No signature</div>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center">
                                    <span class="badge bg-<?php echo $record['spf_result'] === 'pass' ? 'success' : 'danger'; ?>">
                                        <?php echo ucfirst($record['spf_result']); ?>
                                    </span>
                                    <?php if (!empty($record['spf_entries'])): ?>
                                        <?php foreach ($record['spf_entries'] as $spf_entry): ?>
                                            <div class="small text-muted text-start" title="SPF authentication result">
                                                <?php echo htmlspecialchars($spf_entry['domain']); ?>: <?php echo htmlspecialchars($spf_entry['result']); ?>
                                            </div>
                                        <?php endforeach; ?>
                                    <?php else: ?>
                                        <div class="small text-muted">No result</div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="text-truncate" style="max-width: 150px;" title="<?php echo htmlspecialchars($record['header_from']); ?>">
                                        <?php echo htmlspecialchars($record['header_from']); ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php include __DIR__ . '/../inc/footer.php'; ?>

