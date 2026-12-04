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
require_once __DIR__ . '/../inc/dns_check_functions.php';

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
$report_address = getDmarcReportAddress($conn);


// Run the live checks (shared implementation in inc/dns_check_functions.php)
extract(runDomainDnsCheck($conn, $domain_id, $fqdn, $report_address), EXTR_SKIP);

function statusBadge(bool $ok, string $label): string {
    $class = $ok ? 'bg-success' : 'bg-danger';
    $icon = $ok ? 'check-circle' : 'x-circle';
    $text = $ok ? 'Pass' : 'Fail';
    return "<span class=\"badge $class\"><i class=\"bi bi-$icon me-1\"></i>$label: $text</span>";
}

$page_title = 'DNS Check - ' . $fqdn;
$page_header = 'DNS Check';
$page_description = 'Live SPF, DKIM, DMARC, TLS-RPT and MTA-STS verification for ' . $fqdn;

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

<!-- TLS-RPT -->
<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
        <span><i class="bi bi-file-earmark-lock me-2"></i>TLS-RPT (SMTP TLS Reporting)</span>
        <?php echo statusBadge($tlsrpt_good, 'TLS-RPT'); ?>
    </div>
    <div class="card-body">
        <?php if ($tlsrptRecord): ?>
            <p class="mb-1">Record found at <code>_smtp._tls.<?php echo htmlspecialchars($fqdn); ?></code>:</p>
            <pre class="bg-light p-2 rounded text-break" style="white-space: pre-wrap;"><?php echo htmlspecialchars($tlsrptRecord); ?></pre>
            <ul class="mb-0">
                <li>Reports (rua): <?php echo $tlsrpt_has_rua ? htmlspecialchars($tlsrpt_existing_rua) : '<em>none set</em>'; ?></li>
                <li>Reports to <?php echo htmlspecialchars($report_address); ?>: <strong><?php echo $tlsrpt_rua_reports_here ? 'Yes' : 'No'; ?></strong></li>
            </ul>
        <?php else: ?>
            <p class="mb-0"><strong>No TLS-RPT record found</strong> at <code>_smtp._tls.<?php echo htmlspecialchars($fqdn); ?></code>. To receive SMTP TLS reports here, add a TXT record there containing <code>v=TLSRPTv1; rua=mailto:<?php echo htmlspecialchars($report_address); ?></code>.</p>
        <?php endif; ?>
    </div>
</div>

<!-- MTA-STS -->
<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
        <span><i class="bi bi-envelope-lock me-2"></i>MTA-STS</span>
        <?php echo statusBadge($mtasts_good, 'MTA-STS'); ?>
    </div>
    <div class="card-body">
        <?php if ($mtastsTxtRecord): ?>
            <p class="mb-1">DNS record found at <code>_mta-sts.<?php echo htmlspecialchars($fqdn); ?></code>:</p>
            <pre class="bg-light p-2 rounded text-break" style="white-space: pre-wrap;"><?php echo htmlspecialchars($mtastsTxtRecord); ?></pre>
            <?php if ($mtastsPolicy): ?>
                <ul class="mb-0">
                    <li>Policy mode: <strong><?php echo htmlspecialchars($mtastsPolicy['mode']); ?></strong><?php echo $mtastsPolicy['mode'] === 'testing' ? ' (monitoring only &mdash; switch to enforce once TLS reports look clean)' : ''; ?></li>
                    <li>Max age: <strong><?php echo $mtastsPolicy['max_age'] !== null ? number_format($mtastsPolicy['max_age']) . ' seconds' : '<em>not set</em>'; ?></strong></li>
                    <li>MX hosts: <?php echo !empty($mtastsPolicy['mx']) ? htmlspecialchars(implode(', ', $mtastsPolicy['mx'])) : '<em>none listed</em>'; ?></li>
                </ul>
            <?php else: ?>
                <div class="alert alert-warning py-2 mb-0">The policy file could not be fetched from <code>https://mta-sts.<?php echo htmlspecialchars($fqdn); ?>/.well-known/mta-sts.txt</code> &mdash; check that the mta-sts host resolves and serves the policy over HTTPS.</div>
            <?php endif; ?>
        <?php else: ?>
            <p class="mb-0"><strong>No MTA-STS record found</strong> at <code>_mta-sts.<?php echo htmlspecialchars($fqdn); ?></code>. To publish a policy, add a TXT record there containing <code>v=STSv1; id=<?php echo date('Ymd'); ?>01</code> and serve the policy file at <code>https://mta-sts.<?php echo htmlspecialchars($fqdn); ?>/.well-known/mta-sts.txt</code>.</p>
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
