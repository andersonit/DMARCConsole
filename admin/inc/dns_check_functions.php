<?php
/**
 * Domain DNS checker functions — shared by the DNS Check page
 * (admin/domains/dns-check.php) and the domain create flow
 * (admin/domains/create.php, which runs the check at add time).
 * Extracted from dns-check.php on Dec 4, 2026.
 */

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

// ---- TLS-RPT + MTA-STS (added Dec 4, 2026) ----

function getTlsRptRecord(string $domain): ?string
{
    $records = dns_get_record('_smtp._tls.' . $domain, DNS_TXT);
    if (!$records) {
        return null;
    }
    $fallback = null;
    foreach ($records as $rec) {
        $txt = $rec['txt'] ?? implode('', $rec['entries'] ?? []);
        if ($txt === '') {
            continue;
        }
        if ($fallback === null) {
            $fallback = $txt;
        }
        if (stripos($txt, 'v=TLSRPTv1') === 0) {
            return $txt;
        }
    }
    return $fallback;
}

function getMtaStsTxtRecord(string $domain): ?string
{
    $records = dns_get_record('_mta-sts.' . $domain, DNS_TXT);
    if (!$records) {
        return null;
    }
    $fallback = null;
    foreach ($records as $rec) {
        $txt = $rec['txt'] ?? implode('', $rec['entries'] ?? []);
        if ($txt === '') {
            continue;
        }
        if ($fallback === null) {
            $fallback = $txt;
        }
        if (stripos($txt, 'v=STSv1') === 0) {
            return $txt;
        }
    }
    return $fallback;
}

function fetchMtaStsPolicy(string $domain): ?array
{
    $url = 'https://mta-sts.' . $domain . '/.well-known/mta-sts.txt';
    $ctx = stream_context_create([
        'http' => ['timeout' => 5, 'ignore_errors' => true],
        'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
    ]);
    $raw = @file_get_contents($url, false, $ctx);
    if ($raw === false || trim($raw) === '') {
        return null;
    }
    $policy = ['mode' => null, 'max_age' => null, 'mx' => [], 'raw' => $raw];
    foreach (preg_split('/\r\n|\r|\n/', $raw) as $line) {
        if (!str_contains($line, ':')) {
            continue;
        }
        [$key, $value] = explode(':', $line, 2);
        $key = strtolower(trim($key));
        $value = trim($value);
        if ($key === 'mode') {
            $policy['mode'] = strtolower($value);
        } elseif ($key === 'max_age') {
            $policy['max_age'] = intval($value);
        } elseif ($key === 'mx') {
            $policy['mx'][] = $value;
        }
    }
    return $policy['mode'] !== null ? $policy : null;
}

function saveTlsStsStatus(mysqli $conn, int $dom_id, ?string $tlsRptRecord, int $tlsRptStatus, ?string $mtaStsRecord, int $mtaStsStatus): void
{
    $sql = "INSERT INTO dmarc_dns_status (dom_id, tlsrpt_rec, tlsrpt_status, mtasts_rec, mtasts_status)
            VALUES (?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                tlsrpt_rec = VALUES(tlsrpt_rec), tlsrpt_status = VALUES(tlsrpt_status),
                mtasts_rec = VALUES(mtasts_rec), mtasts_status = VALUES(mtasts_status)";
    $stmt = $conn->prepare($sql);
    $tls_save = $tlsRptRecord ?? '';
    $sts_save = $mtaStsRecord ?? '';
    $stmt->bind_param("isisi", $dom_id, $tls_save, $tlsRptStatus, $sts_save, $mtaStsStatus);
    $stmt->execute();
    $stmt->close();
}

function getDmarcReportAddress(mysqli $conn): string
{
    // Environment-pinned value wins (hosted provisioning sets
    // DMARC_DMARC_REPORT_EMAIL); the resolver is loaded by bootstrap.
    if (function_exists('dmarc_is_env_overridden') && dmarc_is_env_overridden('dmarc_report_email')) {
        return trim((string)dmarc_resolve_key('dmarc_report_email', dmarc_load_db_settings($conn)));
    }
    $stmt = $conn->prepare("SELECT setting_value FROM admin_settings WHERE setting_key = 'dmarc_report_email'");
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return ($row && !empty($row['setting_value'])) ? trim($row['setting_value']) : '';
}

/**
 * Run the full check set for one domain and persist the results.
 * Returns every value the DNS Check page renders, so the page and the
 * domain-create flow share one implementation.
 */
function runDomainDnsCheck(mysqli $conn, int $domain_id, string $fqdn, string $report_address): array
{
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
    $dmarc_good = !empty($dmarcRecord) && $dmarc_has_policy && $dmarc_rua_reports_here;
    $overall_good = $spf_good && $dkim_good && $dmarc_good;
    $recommended_dmarc = buildRecommendedDmarc($dmarc_tags, $report_address);

    $tlsrptRecord = getTlsRptRecord($fqdn);
    $tlsrpt_tags = !empty($tlsrptRecord) ? parseDmarcTags($tlsrptRecord) : null;
    $tlsrpt_has_rua = $tlsrpt_tags !== null && !empty($tlsrpt_tags['rua']);
    $tlsrpt_existing_rua = $tlsrpt_tags['rua'] ?? '';
    $tlsrpt_rua_reports_here = $tlsrpt_tags !== null && dmarcReportsTo($tlsrpt_tags, 'rua', $report_address);
    $tlsrpt_good = !empty($tlsrptRecord)
        && stripos($tlsrptRecord, 'v=TLSRPTv1') === 0
        && $tlsrpt_rua_reports_here;

    $mtastsTxtRecord = getMtaStsTxtRecord($fqdn);
    $mtastsPolicy = !empty($mtastsTxtRecord) ? fetchMtaStsPolicy($fqdn) : null;
    $mtasts_good = !empty($mtastsTxtRecord)
        && stripos($mtastsTxtRecord, 'v=STSv1') === 0
        && $mtastsPolicy !== null
        && in_array($mtastsPolicy['mode'], ['testing', 'enforce'], true);

    saveDnsStatus($conn, $domain_id, $spfRecord, $dkimRecord, $dmarcRecord, $report_address);
    saveTlsStsStatus($conn, $domain_id, $tlsrptRecord, $tlsrpt_good ? 1 : 0, $mtastsTxtRecord, $mtasts_good ? 1 : 0);

    return compact(
        'spfRecord', 'spf_good', 'dkimResults', 'allDkimRecords', 'dkimRecord', 'dkim_good',
        'dmarcRecord', 'dmarc_tags', 'dmarc_policy', 'dmarc_has_policy', 'dmarc_has_rua',
        'dmarc_has_ruf', 'existing_rua', 'existing_ruf', 'dmarc_rua_reports_here',
        'dmarc_ruf_reports_here', 'dmarc_good', 'overall_good', 'recommended_dmarc',
        'tlsrptRecord', 'tlsrpt_tags', 'tlsrpt_has_rua', 'tlsrpt_existing_rua',
        'tlsrpt_rua_reports_here', 'tlsrpt_good',
        'mtastsTxtRecord', 'mtastsPolicy', 'mtasts_good'
    );
}

