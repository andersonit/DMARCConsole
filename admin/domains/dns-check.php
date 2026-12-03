<?php
/**
 * Admin Domain Management - DNS Check
 *
 * Live SPF / DKIM / DMARC check for a single monitored domain.
 * Ported from the retired public dns-checker.php (spoofmon.com.bak),
 * adapted to the single-admin panel: no cust_id (dropped in Phase 2),
 * domain comes from ?id=N instead of a picker form.
 */

require_once __DIR__ . '/../inc/bootstrap.php';

// Check permissions
requireAdminLogin();
if (!hasAdminPermission('manage_domains')) {
    header('Location: /403.php');
    exit();
}

$domain_id = intval($_GET['id'] ?? 0);
if (!$domain_id) {
    header('Location: /domains/');
    exit();
}

$stmt = $conn->prepare("SELECT * FROM dmarc_domains WHERE id = ?");
$stmt->bind_param("i", $domain_id);
$stmt->execute();
$domain = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$domain) {
    header('Location: /domains/');
    exit();
}

$fqdn = $domain['fqdn'];
$just_created = !empty($_GET['created']);

// Report address this instance's domains should send DMARC reports to:
// the global 'dmarc_report_email' setting (Settings page), NOT the IMAP
// mailbox in config/conf.php — the mailbox is plumbing, this is policy,
// and the two are independent. Phase 3.2.
$report_address = '';
$stmt = $conn->prepare("SELECT setting_value FROM admin_settings WHERE setting_key = 'dmarc_report_email'");
$stmt->execute();
$setting_row = $stmt->get_result()->fetch_assoc();
$stmt->close();
if ($setting_row && !empty($setting_row['setting_value'])) {
    $report_address = trim($setting_row['setting_value']);
}

// ---- Checker functions (ported from public/dns-checker.php) ----
function getSpfRecord(string $domain): ?string
{
    $records = dns_get_record($domain, DNS_TXT);
    if ($records === false || empty($records)) {
        return null;
    }
    foreach ($records as $record) {
        if (isset($record['txt']) && str_starts_with(trim($record['txt']), 'v=spf1')) {
            return trim($record['txt']);
        }
    }
    return null;
}

function getDkimRecords(string $domain, string $preferredSelector = 'default'): array
{
    $foundRecords = [];
    $searchedSelectors = [];
    $common_selectors = [
        'default', 'smarthost', 'selector1', 'selector2', 'selector3',
        'google', 'k1', 'k2', 'k3', 'mail', 'dkim', 's1', 's2',
        'key1', 'key2', 'primary', 'secondary',
        'mailgun', 'sendgrid', 'ses', 'mandrill', 'postmark',
        'office365', 'o365', 'outlook', 'gsuite', 'gmail'
    ];
    if (!in_array($preferredSelector, $common_selectors)) {
        array_unshift($common_selectors, $preferredSelector);
    } else {
        $common_selectors = array_diff($common_selectors, [$preferredSelector]);
        array_unshift($common_selectors, $preferredSelector);
    }
    foreach ($common_selectors as $selector) {
        $dkimDomain = "{$selector}._domainkey." . $domain;
        $records = dns_get_record($dkimDomain, DNS_TXT);
        $searchedSelectors[] = $selector;
        if ($records !== false && !empty($records)) {
            foreach ($records as $record) {
                if (isset($record['txt']) && str_contains($record['txt'], 'v=DKIM1')) {
                    $foundRecords[] = [
                        'selector' => $selector,
                        'record' => trim($record['txt']),
                        'domain' => $dkimDomain
                    ];
                    break;
                }
            }
        }
    }
    return [
        'records' => $foundRecords,
        'searched_selectors' => $searchedSelectors,
        'primary' => !empty($foundRecords) ? $foundRecords[0] : null
    ];
}

function getDmarcRecord(string $domain): ?string
{
    $records = dns_get_record("_dmarc." . $domain, DNS_TXT);
    if ($records === false || empty($records)) {
        return null;
    }
    foreach ($records as $record) {
        if (isset($record['txt']) && str_starts_with(trim($record['txt']), 'v=DMARC1')) {
            return trim($record['txt']);
        }
    }
    return null;
}

// Parse a DMARC record into an ordered tag => value map (first occurrence
// of a tag wins, per RFC 7489). Tag names are lowercased.
function parseDmarcTags(string $record): array
{
    $tags = [];
    foreach (explode(';', $record) as $part) {
        $part = trim($part);
        if ($part === '' || !str_contains($part, '=')) {
            continue;
        }
        [$name, $value] = explode('=', $part, 2);
        $name = strtolower(trim($name));
        if (!isset($tags[$name])) {
            $tags[$name] = trim($value);
        }
    }
    return $tags;
}

// Extract the bare email addresses from a rua/ruf value (a comma-separated
// list of mailto: URIs, each with an optional !size suffix).
function dmarcReportAddresses(string $value): array
{
    $addrs = [];
    foreach (explode(',', $value) as $uri) {
        $uri = trim($uri);
        if (stripos($uri, 'mailto:') === 0) {
            $uri = substr($uri, 7);
        }
        $uri = trim(preg_replace('/!.*$/', '', $uri));
        if ($uri !== '') {
            $addrs[] = strtolower($uri);
        }
    }
    return $addrs;
}

// Does the given rua/ruf tag in a parsed record include the address?
function dmarcReportsTo(array $tags, string $tag, string $address): bool
{
    if (empty($tags[$tag]) || $address === '') {
        return false;
    }
    return in_array(strtolower($address), dmarcReportAddresses($tags[$tag]), true);
}

// Build the recommended DMARC record. An existing record keeps ALL of its
// tags (policy, sp, adkim, aspf, pct, fo, ...) — only the report addresses
// are corrected so rua (and ruf, when the record has one) includes the
// configured reporting address alongside any existing recipients.
// With no existing record, emit the fleet-standard template.
// Output order: v, p, rua, ruf, fo, then any remaining tags in their
// original relative order; tags joined with '; '.
function buildRecommendedDmarc(?array $tags, string $reportAddress): string
{
    $out = ['v' => 'DMARC1'];
    $out['p'] = ($tags && !empty($tags['p'])) ? $tags['p'] : 'quarantine';

    $mergeReportUris = function (?string $existing): string {
        $uris = [];
        if ($existing !== null && trim($existing) !== '') {
            foreach (explode(',', $existing) as $uri) {
                $uri = trim($uri);
                if ($uri !== '') {
                    $uris[] = $uri;
                }
            }
        }
        return implode(',', $uris);
    };

    // rua: preserve existing recipients, add the configured address if absent
    $rua = $mergeReportUris($tags['rua'] ?? null);
    if ($reportAddress !== '' && !dmarcReportsTo($tags ?? [], 'rua', $reportAddress)) {
        $rua = ($rua === '') ? 'mailto:' . $reportAddress : $rua . ',mailto:' . $reportAddress;
    }
    if ($rua !== '') {
        $out['rua'] = $rua;
    }

    if ($tags === null) {
        // No existing record: fleet-standard template includes ruf + fo=1
        if ($reportAddress !== '') {
            $out['ruf'] = 'mailto:' . $reportAddress;
        }
        $out['fo'] = '1';
    } else {
        // ruf: only when the existing record carries one — same treatment
        if (isset($tags['ruf'])) {
            $ruf = $mergeReportUris($tags['ruf']);
            if ($reportAddress !== '' && !dmarcReportsTo($tags, 'ruf', $reportAddress)) {
                $ruf = ($ruf === '') ? 'mailto:' . $reportAddress : $ruf . ',mailto:' . $reportAddress;
            }
            if ($ruf !== '') {
                $out['ruf'] = $ruf;
            }
        }
        if (isset($tags['fo'])) {
            $out['fo'] = $tags['fo'];
        }
        // Remaining tags keep their original relative order
        foreach ($tags as $name => $value) {
            if (!isset($out[$name])) {
                $out[$name] = $value;
            }
        }
    }

    $parts = [];
    foreach ($out as $name => $value) {
        $parts[] = $name . '=' . $value;
    }
    return implode('; ', $parts);
}

function saveDnsStatus(mysqli $conn, int $dom_id, ?string $spfRecord, ?string $dkimRecord, ?string $dmarcRecord, string $reportAddress): void
{
    $spf_status = !empty($spfRecord) ? 1 : 0;
    $dkim_status = !empty($dkimRecord) ? 1 : 0;

    $dmarc_policy = 'none';
    $has_policy = false;
    $has_report_rua = false;
    if (!empty($dmarcRecord)) {
        $tags = parseDmarcTags($dmarcRecord);
        if (isset($tags['p'])) {
            $policy = strtolower(trim($tags['p']));
            if (in_array($policy, ['none', 'quarantine', 'reject'])) {
                $dmarc_policy = $policy;
                $has_policy = true;
            }
        }
        $has_report_rua = dmarcReportsTo($tags, 'rua', $reportAddress);
    }
    // DMARC passes with a parseable record carrying a valid policy whose
    // rua reports to the configured address (Phase 3.2 rule).
    $dmarc_status = (!empty($dmarcRecord) && $has_policy && $has_report_rua) ? 1 : 0;
    $dns_status = ($spf_status && $dkim_status && $dmarc_status) ? 1 : 0;

    $sql = "INSERT INTO dmarc_dns_status (dom_id, spf_rec, spf_status, dkim_rec, dkim_status, dmarc_rec, dmarc_policy, dmarc_status, dns_status, dns_last_checked)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
            ON DUPLICATE KEY UPDATE
                spf_rec = VALUES(spf_rec), spf_status = VALUES(spf_status),
                dkim_rec = VALUES(dkim_rec), dkim_status = VALUES(dkim_status),
                dmarc_rec = VALUES(dmarc_rec), dmarc_policy = VALUES(dmarc_policy),
                dmarc_status = VALUES(dmarc_status), dns_status = VALUES(dns_status),
                dns_last_checked = NOW()";
    $stmt = $conn->prepare($sql);
    $spf_save = $spfRecord ?? '';
    $dkim_save = $dkimRecord ?? '';
    $dmarc_save = $dmarcRecord ?? '';
    $stmt->bind_param("isisissii", $dom_id, $spf_save, $spf_status, $dkim_save, $dkim_status, $dmarc_save, $dmarc_policy, $dmarc_status, $dns_status);
    $stmt->execute();
    $stmt->close();
}
// ---- End checker functions ----

// Run the live checks
$spfRecord = getSpfRecord($fqdn);
$spf_good = !empty($spfRecord);

$dkimResults = getDkimRecords($fqdn, 'default');
$allDkimRecords = $dkimResults['records'];
$primaryDkim = $dkimResults['primary'];
$dkimRecord = $primaryDkim ? $primaryDkim['record'] : null;
$dkim_good = !empty($dkimRecord);

$dmarcRecord = getDmarcRecord($fqdn);
$dmarc_tags = !empty($dmarcRecord) ? parseDmarcTags($dmarcRecord) : null;
$dmarc_policy = 'none';
$dmarc_has_policy = false;
$dmarc_has_rua = false;
$dmarc_has_ruf = false;
$existing_rua = '';
$existing_ruf = '';
$dmarc_rua_reports_here = false;
$dmarc_ruf_reports_here = false;
if ($dmarc_tags !== null) {
    if (isset($dmarc_tags['p'])) {
        $policy = strtolower(trim($dmarc_tags['p']));
        if (in_array($policy, ['none', 'quarantine', 'reject'])) {
            $dmarc_policy = $policy;
            $dmarc_has_policy = true;
        }
    }
    $dmarc_has_rua = !empty($dmarc_tags['rua']);
    $existing_rua = $dmarc_tags['rua'] ?? '';
    $dmarc_has_ruf = !empty($dmarc_tags['ruf']);
    $existing_ruf = $dmarc_tags['ruf'] ?? '';
    $dmarc_rua_reports_here = dmarcReportsTo($dmarc_tags, 'rua', $report_address);
    $dmarc_ruf_reports_here = dmarcReportsTo($dmarc_tags, 'ruf', $report_address);
}
// DMARC passes when a parseable record exists with a valid policy and its
// rua includes the configured reporting address (Phase 3.2 rule).
$dmarc_good = !empty($dmarcRecord) && $dmarc_has_policy && $dmarc_rua_reports_here;
$overall_good = $spf_good && $dkim_good && $dmarc_good;

// Recommended DMARC record: preserves the existing record's tags and only
// corrects the report addresses (or the fleet template when there is none)
$recommended_dmarc = buildRecommendedDmarc($dmarc_tags, $report_address);

// Persist for the domains list / edit page status display
saveDnsStatus($conn, $domain_id, $spfRecord, $dkimRecord, $dmarcRecord, $report_address);

function statusBadge(bool $ok, string $label): string {
    $class = $ok ? 'bg-success' : 'bg-danger';
    $icon = $ok ? 'check-circle' : 'x-circle';
    $text = $ok ? 'Pass' : 'Fail';
    return "<span class=\"badge $class\"><i class=\"bi bi-$icon me-1\"></i>$label: $text</span>";
}

$page_title = 'DNS Check - ' . $fqdn;
$page_header = 'DNS Check';
$page_description = 'Live SPF, DKIM and DMARC verification for ' . $fqdn;

include __DIR__ . '/../inc/header.php';
?>

<div class="d-flex justify-content-end mb-4">
    <a href="/domains/dns-check.php?id=<?php echo $domain_id; ?>" class="btn btn-outline-primary me-2">
        <i class="bi bi-arrow-clockwise me-2"></i>Recheck
    </a>
    <a href="/domains/edit.php?id=<?php echo $domain_id; ?>" class="btn btn-outline-secondary me-2">
        <i class="bi bi-pencil me-2"></i>Edit Domain
    </a>
    <a href="/domains/" class="btn btn-outline-secondary">
        <i class="bi bi-arrow-left me-2"></i>Back to Domains
    </a>
</div>

<?php if ($just_created): ?>
    <div class="alert alert-success alert-dismissible fade show alert-auto-dismiss" role="alert">
        <i class="bi bi-check-circle me-2"></i>
        Domain <strong><?php echo htmlspecialchars($fqdn); ?></strong> was created. Here is its current DNS status:
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
<?php endif; ?>

<div class="alert <?php echo $overall_good ? 'alert-success' : 'alert-warning'; ?>" role="alert">
    <i class="bi bi-<?php echo $overall_good ? 'shield-check' : 'exclamation-triangle'; ?> me-2"></i>
    <?php if ($overall_good): ?>
        <strong><?php echo htmlspecialchars($fqdn); ?></strong> passes all checks &mdash; SPF, DKIM and DMARC are in place and DMARC reports come to <?php echo htmlspecialchars($report_address); ?>.
    <?php else: ?>
        <strong><?php echo htmlspecialchars($fqdn); ?></strong> has DNS issues to review below. Status was saved at <?php echo date('Y-m-d H:i:s'); ?>.
    <?php endif; ?>
</div>

<!-- SPF -->
<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
        <span><i class="bi bi-envelope-check me-2"></i>SPF</span>
        <?php echo statusBadge($spf_good, 'SPF'); ?>
    </div>
    <div class="card-body">
        <?php if ($spfRecord): ?>
            <p class="mb-1">Record found at <code><?php echo htmlspecialchars($fqdn); ?></code>:</p>
            <pre class="bg-light p-2 rounded text-break" style="white-space: pre-wrap;"><?php echo htmlspecialchars($spfRecord); ?></pre>
        <?php else: ?>
            <p class="mb-0"><strong>No SPF record found</strong> for <?php echo htmlspecialchars($fqdn); ?>. Add a TXT record starting with <code>v=spf1</code> authorising your sending servers.</p>
        <?php endif; ?>
    </div>
</div>

<!-- DKIM -->
<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
        <span><i class="bi bi-key me-2"></i>DKIM</span>
        <?php echo statusBadge($dkim_good, 'DKIM'); ?>
    </div>
    <div class="card-body">
        <?php if (!empty($allDkimRecords)): ?>
            <?php foreach ($allDkimRecords as $i => $rec): ?>
                <p class="mb-1">Record #<?php echo $i + 1; ?> (selector: <code><?php echo htmlspecialchars($rec['selector']); ?></code>) at <code><?php echo htmlspecialchars($rec['domain']); ?></code>:</p>
                <pre class="bg-light p-2 rounded text-break" style="white-space: pre-wrap;"><?php echo htmlspecialchars($rec['record']); ?></pre>
            <?php endforeach; ?>
        <?php else: ?>
            <p class="mb-0"><strong>No DKIM records found</strong> &mdash; searched <?php echo count($dkimResults['searched_selectors']); ?> common selectors.</p>
        <?php endif; ?>
    </div>
</div>

<!-- DMARC -->
<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
        <span><i class="bi bi-shield-lock me-2"></i>DMARC</span>
        <?php echo statusBadge($dmarc_good, 'DMARC'); ?>
    </div>
    <div class="card-body">
        <?php if ($dmarcRecord): ?>
            <p class="mb-1">Record found at <code>_dmarc.<?php echo htmlspecialchars($fqdn); ?></code>:</p>
            <pre class="bg-light p-2 rounded text-break" style="white-space: pre-wrap;"><?php echo htmlspecialchars($dmarcRecord); ?></pre>
            <?php if ($report_address === ''): ?>
                <div class="alert alert-warning py-2">No DMARC reporting address is configured for this instance &mdash; set one under <strong>Settings &rarr; DMARC Reporting Email</strong> so this check can validate report destinations.</div>
            <?php endif; ?>
            <ul class="mb-0">
                <li>Policy: <strong><?php echo htmlspecialchars($dmarc_policy); ?></strong><?php echo in_array($dmarc_policy, ['quarantine', 'reject']) ? '' : ' (monitoring only &mdash; quarantine or reject is recommended)'; ?></li>
                <li>Aggregate reports (rua): <?php echo $dmarc_has_rua ? htmlspecialchars($existing_rua) : '<em>none set</em>'; ?></li>
                <li>Aggregate reports to <?php echo htmlspecialchars($report_address); ?>: <strong><?php echo $dmarc_rua_reports_here ? 'Yes' : 'No'; ?></strong></li>
                <li>Forensic reports (ruf): <?php echo $dmarc_has_ruf ? htmlspecialchars($existing_ruf) : '<em>none set</em>'; ?></li>
                <li>Forensic reports to <?php echo htmlspecialchars($report_address); ?>: <strong><?php echo $dmarc_ruf_reports_here ? 'Yes' : 'No'; ?></strong></li>
            </ul>
        <?php else: ?>
            <p><strong>No DMARC record found</strong> at <code>_dmarc.<?php echo htmlspecialchars($fqdn); ?></code>. Add the recommended record below so reports are sent to this tool.</p>
        <?php endif; ?>

        <?php if (!$dmarc_good): ?>
            <hr>
            <p class="mb-1"><strong>Recommended DMARC record</strong> for <code>_dmarc.<?php echo htmlspecialchars($fqdn); ?></code>:</p>
            <div class="input-group">
                <input type="text" class="form-control font-monospace" id="recommendedDmarc" readonly value="<?php echo htmlspecialchars($recommended_dmarc); ?>">
                <button class="btn btn-outline-primary" type="button" onclick="copyRecommended(this)">
                    <i class="bi bi-clipboard me-1"></i>Copy
                </button>
            </div>
            <?php if (!empty($dmarcRecord)): ?>
                <div class="form-text">Built from your existing record: your policy and all other tags are preserved &mdash; only the report addresses are corrected to include <?php echo htmlspecialchars($report_address); ?>, alongside any existing report recipients.</div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>

<script>
function copyRecommended(btn) {
    var input = document.getElementById('recommendedDmarc');
    input.select();
    input.setSelectionRange(0, 99999);
    var done = function () {
        var old = btn.innerHTML;
        btn.innerHTML = '<i class="bi bi-check me-1"></i>Copied';
        setTimeout(function () { btn.innerHTML = old; }, 2000);
    };
    if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(input.value).then(done, done);
    } else {
        document.execCommand('copy');
        done();
    }
}
</script>

<?php include __DIR__ . '/../inc/footer.php'; ?>
