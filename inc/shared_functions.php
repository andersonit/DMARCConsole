<?php
/**
 * Shared functions extracted from the former public/inc/funcs.php
 * (the public portal was removed in the single-admin conversion;
 * these two helpers are still used by the backend summary reporter
 * and the admin panel). Paths adjusted for this file location (inc/).
 */

function getGeoIPInfo($ip_address) {
    // Path to MaxMind database file (try City first, fallback to Country)
    $city_db_path = __DIR__ . '/../backend/GeoLite2-City.mmdb';
    $country_db_path = __DIR__ . '/../backend/GeoLite2-Country.mmdb';

    // Determine which database to use
    $db_path = file_exists($city_db_path) ? $city_db_path : $country_db_path;

    // Check if database file exists
    if (!file_exists($db_path)) {
        return [
            'success' => false,
            'country' => 'Database not found',
            'country_code' => 'XX',
            'region' => 'Unknown',
            'region_code' => '',
            'city' => 'Unknown',
            'continent' => 'Unknown',
            'continent_code' => 'XX'
        ];
    }

    // Make sure the MaxMind DB Reader library (Composer package
    // maxmind-db/reader) is loaded
    if (!class_exists('MaxMind\Db\Reader')) {
        $autoload_path = __DIR__ . '/../vendor/autoload.php';
        if (file_exists($autoload_path)) {
            require_once $autoload_path;
        }
    }

    // Check if the reader library is available (this replaces the former
    // check for the Python helper script's existence)
    if (!class_exists('MaxMind\Db\Reader')) {
        return [
            'success' => false,
            'country' => 'Script not found',
            'country_code' => 'XX',
            'region' => 'Unknown',
            'region_code' => '',
            'city' => 'Unknown',
            'continent' => 'Unknown',
            'continent_code' => 'XX'
        ];
    }

    // Validate IP address format
    if (!filter_var($ip_address, FILTER_VALIDATE_IP)) {
        return [
            'success' => false,
            'country' => 'Invalid IP',
            'country_code' => 'XX',
            'region' => 'Unknown',
            'region_code' => '',
            'city' => 'Unknown',
            'continent' => 'Unknown',
            'continent_code' => 'XX'
        ];
    }

    // Skip private/local IP addresses
    if (!filter_var($ip_address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
        return [
            'success' => true,
            'country' => 'Private/Local',
            'country_code' => 'XX',
            'region' => 'Local Network',
            'region_code' => '',
            'city' => 'Local',
            'continent' => 'Local',
            'continent_code' => 'XX'
        ];
    }

    // Perform the lookup with the MaxMind PHP reader (this replaces the
    // former shell-out to the Python helper script)
    try {
        $reader = new \MaxMind\Db\Reader($db_path);
        $result = $reader->get($ip_address);
        $reader->close();
    } catch (\Throwable $e) {
        return [
            'success' => false,
            'country' => 'Lookup failed',
            'country_code' => 'XX',
            'region' => 'Unknown',
            'region_code' => '',
            'city' => 'Unknown',
            'continent' => 'Unknown',
            'continent_code' => 'XX'
        ];
    }

    if ($result === null) {
        return [
            'success' => true,
            'country' => 'Unknown',
            'country_code' => 'XX',
            'region' => 'Unknown',
            'region_code' => '',
            'city' => 'Unknown',
            'continent' => 'Unknown',
            'continent_code' => 'XX'
        ];
    }

    // Extract location information (same fields the Python helper returned)
    $country_info = $result['country'] ?? [];
    $continent_info = $result['continent'] ?? [];
    $subdivisions = $result['subdivisions'] ?? [];
    $city_info = $result['city'] ?? [];

    // Get region info from subdivisions
    $region_name = 'Unknown';
    $region_code = '';
    if (!empty($subdivisions)) {
        $region_name = $subdivisions[0]['names']['en'] ?? 'Unknown';
        $region_code = $subdivisions[0]['iso_code'] ?? '';
    }

    return [
        'success' => true,
        'country' => $country_info['names']['en'] ?? 'Unknown',
        'country_code' => $country_info['iso_code'] ?? 'XX',
        'region' => $region_name,
        'region_code' => $region_code,
        'city' => $city_info['names']['en'] ?? 'Unknown',
        'continent' => $continent_info['names']['en'] ?? 'Unknown',
        'continent_code' => $continent_info['code'] ?? 'XX'
    ];
}

function phpMail($emailTo, $emailSubject, $emailBody, $replyToEmail = null, $replyToName = null, $attachment = null)
{
    $mail = new PHPMailer\PHPMailer\PHPMailer(true);
    try {
        $mail->Timeout = 10;
        $mail->isSMTP();
        $mail->Host = SMTP_HOST;
        // Authenticate only when a username is configured, so an
        // unauthenticated local relay (e.g. Postfix on localhost)
        // works instead of failing on an empty AUTH attempt.
        $mail->SMTPAuth = defined('SMTP_USER') && SMTP_USER !== '';
        $mail->Username = SMTP_USER;
        $mail->Password = SMTP_PASS;
        $smtp_encryption = defined('SMTP_ENCRYPTION') ? SMTP_ENCRYPTION : 'starttls';
        if ($smtp_encryption === 'ssl') {
            $mail->SMTPSecure = PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS;
        } elseif ($smtp_encryption === 'starttls') {
            $mail->SMTPSecure = PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
        }
        $mail->Port = SMTP_PORT;
        $mail->setFrom(SMTP_FROM_EMAIL, SMTP_FROM_NAME);
        $mail->addAddress($emailTo);
        if ($replyToEmail) {
            $mail->addReplyTo($replyToEmail, $replyToName ?: $replyToEmail);
        }
        if ($attachment && isset($attachment['tmp_name'], $attachment['name']) && is_uploaded_file($attachment['tmp_name'])) {
            $mail->addAttachment($attachment['tmp_name'], $attachment['name']);
        }
        $mail->isHTML(true);
        $mail->CharSet = 'UTF-8';
        $mail->Subject = $emailSubject;
        $mail->Body = $emailBody;
        $mail->AltBody = strip_tags(str_replace(["<br>", "<br />", "<br/>"], "\n", $emailBody));
        $mail->send();
        return 'success';
    } catch (PHPMailer\PHPMailer\Exception $e) {
        return "Message could not be sent. Mailer Error: {$mail->ErrorInfo}";
    }
}

/**
 * Look up ASN (autonomous system) information for an IP address using the
 * GeoLite2-ASN database (Phase 2.7). Sibling of getGeoIPInfo() with the
 * same style of fallbacks; getGeoIPInfo()'s contract is unchanged.
 *
 * Returns:
 *   [
 *     'success' => bool,          // false only for missing DB / bad input / lookup error
 *     'asn'     => int|null,      // e.g. 14618, null when unknown
 *     'asn_org' => string,        // e.g. 'AMAZON', or a fallback label
 *   ]
 */
function getASNInfo($ip_address) {
    $db_path = __DIR__ . '/../backend/GeoLite2-ASN.mmdb';

    if (!file_exists($db_path)) {
        return ['success' => false, 'asn' => null, 'asn_org' => 'Database not found'];
    }

    // Make sure the MaxMind DB Reader library is loaded
    if (!class_exists('MaxMind\Db\Reader')) {
        $autoload_path = __DIR__ . '/../vendor/autoload.php';
        if (file_exists($autoload_path)) {
            require_once $autoload_path;
        }
    }

    if (!class_exists('MaxMind\Db\Reader')) {
        return ['success' => false, 'asn' => null, 'asn_org' => 'Database not found'];
    }

    // Validate IP address format
    if (!filter_var($ip_address, FILTER_VALIDATE_IP)) {
        return ['success' => false, 'asn' => null, 'asn_org' => 'Invalid IP'];
    }

    // Skip private/local IP addresses (mirrors getGeoIPInfo)
    if (!filter_var($ip_address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
        return ['success' => true, 'asn' => null, 'asn_org' => 'Private/Local'];
    }

    try {
        $reader = new \MaxMind\Db\Reader($db_path);
        $result = $reader->get($ip_address);
        $reader->close();
    } catch (\Throwable $e) {
        return ['success' => false, 'asn' => null, 'asn_org' => 'Lookup failed'];
    }

    if ($result === null || empty($result['autonomous_system_number'])) {
        return ['success' => true, 'asn' => null, 'asn_org' => 'Unknown'];
    }

    return [
        'success' => true,
        'asn' => (int)$result['autonomous_system_number'],
        'asn_org' => $result['autonomous_system_organization'] ?? 'Unknown'
    ];
}

/**
 * Friendly display name for a DMARC reporting organisation (Phase 2.9).
 *
 * Display-only: the stored org value is never modified. A small map of
 * reporter self-descriptions that admins know by a different product
 * name; every other org string is returned unchanged.
 *
 * @param string|null $org Raw org value as stored on the report.
 * @return string Org name to display.
 */
function reportingOrgDisplayName($org) {
    $org = (string)($org ?? '');
    $map = [
        // Microsoft's Exchange Online reporting pipeline reports itself
        // as "Enterprise Outlook"; admins know the service as Microsoft 365.
        'Enterprise Outlook' => 'Microsoft 365',
    ];
    return $map[$org] ?? $org;
}

/**
 * Best-effort identification of the sending service/platform behind a
 * DMARC report record (Phase 2.7), from the evidence the record carries.
 *
 * This is a heuristic for admin triage, NOT an authentication result:
 * the caller always displays the underlying evidence alongside the
 * label so the admin can judge for themselves.
 *
 * @param array $evidence Keys (all optional):
 *   'dkim'          => list of ['domain'=>, 'result'=>, 'selector'=>]
 *   'spf'           => list of ['domain'=>, 'result'=>]
 *   'hostname'      => reverse-DNS hostname (or 'N/A')
 *   'asn_org'       => ASN organisation string from getASNInfo()
 *   'envelope_from' => envelope sender address/domain
 *
 * @return array|null ['label' => string, 'reason' => string] or null
 *                    when nothing matched.
 */
function identifySenderService($evidence) {
    /*
     * Fingerprint maps — matched in the priority order below. Keep these
     * conservative: only well-known, defensible fingerprints belong here.
     * To cover a new service, add an entry to the relevant map.
     */

    // 1) DKIM selector fingerprints (the selector a service tells its
    //    customers to publish is often unique to that service).
    $selectorMap = [
        'google'    => 'Google Workspace',
        'selector1' => 'Microsoft 365',
        'selector2' => 'Microsoft 365',
        'k1'        => 'Mailchimp',
        's1'        => 'SendGrid',
        's2'        => 'SendGrid',
    ];

    // 2) Auth-domain fingerprints (DKIM d=, SPF domain, envelope-from
    //    domain). Matched exactly or as a parent-domain suffix.
    $domainMap = [
        'amazonses.com'     => 'Amazon SES',
        'sendgrid.net'      => 'SendGrid',
        'mcsv.net'          => 'Mailchimp',
        'mailchimp.com'     => 'Mailchimp',
        'mandrillapp.com'   => 'Mailchimp',
        'mailgun.org'       => 'Mailgun',
        'mailgun.com'       => 'Mailgun',
        'sparkpostmail.com' => 'SparkPost',
        'postmarkapp.com'   => 'Postmark',
        'mtasv.net'         => 'Postmark',
        'socketlabs.com'    => 'SocketLabs',
        'zendesk.com'       => 'Zendesk',
        'zoho.com'          => 'Zoho',
        'google.com'        => 'Google Workspace',
        // Microsoft 365's default signing/SPF domains (seen in real
        // reports: d= and SPF domains under both of these).
        'onmicrosoft.com'               => 'Microsoft 365',
        'outbound.protection.outlook.com' => 'Microsoft 365',
    ];

    // 3) Reverse-DNS suffix fingerprints.
    $rdnsMap = [
        'outbound.protection.outlook.com' => 'Microsoft 365',
        'amazonses.com'                   => 'Amazon SES',
        'sendgrid.net'                    => 'SendGrid',
        'google.com'                      => 'Google Workspace',
        'rsgsv.net'                       => 'Mailchimp',
        'mailgun.org'                     => 'Mailgun',
        'sparkpostmail.com'               => 'SparkPost',
        'mtasv.net'                       => 'Postmark',
    ];

    // 4) ASN organisation substrings (least specific — generic operators
    //    last, and labelled generically: an Amazon ASN alone does not
    //    prove SES, it proves Amazon infrastructure).
    $asnMap = [
        'SENDGRID'  => 'SendGrid',
        'MAILGUN'   => 'Mailgun',
        'SPARKPOST' => 'SparkPost',
        'MAILCHIMP' => 'Mailchimp',
        'INTUIT'    => 'Mailchimp',
        'AMAZON'    => 'Amazon',
        'GOOGLE'    => 'Google',
        'MICROSOFT' => 'Microsoft',
        'ZOHO'      => 'Zoho',
    ];

    $domainMatches = function ($domain, $map) {
        $domain = strtolower(trim((string)$domain));
        if ($domain === '') {
            return null;
        }
        foreach ($map as $suffix => $label) {
            if ($domain === $suffix || substr($domain, -strlen($suffix) - 1) === '.' . $suffix) {
                return $label;
            }
        }
        return null;
    };

    $dkimEntries = $evidence['dkim'] ?? [];
    $spfEntries  = $evidence['spf'] ?? [];

    // Priority 1: DKIM selector
    foreach ($dkimEntries as $entry) {
        $selector = strtolower(trim($entry['selector'] ?? ''));
        if ($selector !== '' && isset($selectorMap[$selector])) {
            return [
                'label' => $selectorMap[$selector],
                'reason' => 'DKIM selector "' . $selector . '" (d=' . ($entry['domain'] ?? '') . ')'
            ];
        }
    }

    // Priority 2: auth domains (DKIM d=, then SPF domain, then envelope)
    foreach ($dkimEntries as $entry) {
        if ($label = $domainMatches($entry['domain'] ?? '', $domainMap)) {
            return ['label' => $label, 'reason' => 'DKIM signing domain ' . $entry['domain']];
        }
    }
    foreach ($spfEntries as $entry) {
        if ($label = $domainMatches($entry['domain'] ?? '', $domainMap)) {
            return ['label' => $label, 'reason' => 'SPF domain ' . $entry['domain']];
        }
    }
    $envelopeFrom = (string)($evidence['envelope_from'] ?? '');
    if ($envelopeFrom !== '') {
        $envelopeDomain = strpos($envelopeFrom, '@') !== false
            ? substr(strrchr($envelopeFrom, '@'), 1)
            : $envelopeFrom;
        if ($label = $domainMatches($envelopeDomain, $domainMap)) {
            return ['label' => $label, 'reason' => 'Envelope-from domain ' . $envelopeDomain];
        }
    }

    // Priority 3: reverse DNS
    $hostname = strtolower(trim((string)($evidence['hostname'] ?? '')));
    if ($hostname !== '' && $hostname !== 'n/a') {
        if ($label = $domainMatches($hostname, $rdnsMap)) {
            return ['label' => $label, 'reason' => 'Reverse DNS ' . $hostname];
        }
    }

    // Priority 4: ASN organisation
    $asnOrg = strtoupper(trim((string)($evidence['asn_org'] ?? '')));
    if ($asnOrg !== '' && $asnOrg !== 'UNKNOWN' && $asnOrg !== 'PRIVATE/LOCAL') {
        foreach ($asnMap as $needle => $label) {
            if (strpos($asnOrg, $needle) !== false) {
                return ['label' => $label, 'reason' => 'ASN org ' . $evidence['asn_org']];
            }
        }
    }

    return null;
}

/**
 * Full DKIM auth entry set for a record (Phase 2.7). Prefers the
 * dkim_auth_all JSON column; older rows fall back to the legacy packed
 * "domain:result:selector" string in dkim_auth.
 */
function recordDkimEntries($record) {
    if (!empty($record['dkim_auth_all'])) {
        $decoded = json_decode($record['dkim_auth_all'], true);
        if (is_array($decoded)) {
            return $decoded;
        }
    }
    if (!empty($record['dkim_auth'])) {
        $parts = explode(':', $record['dkim_auth']);
        return [[
            'domain' => $parts[0] ?? '',
            'result' => $parts[1] ?? '',
            'selector' => $parts[2] ?? ''
        ]];
    }
    return [];
}

/**
 * Full SPF auth entry set for a record (Phase 2.7). Prefers the
 * spf_auth_all JSON column; older rows fall back to the legacy packed
 * "domain:result" string in spf_auth.
 */
function recordSpfEntries($record) {
    if (!empty($record['spf_auth_all'])) {
        $decoded = json_decode($record['spf_auth_all'], true);
        if (is_array($decoded)) {
            return $decoded;
        }
    }
    if (!empty($record['spf_auth'])) {
        $parts = explode(':', $record['spf_auth']);
        return [[
            'domain' => $parts[0] ?? '',
            'result' => $parts[1] ?? ''
        ]];
    }
    return [];
}

/**
 * Plain-language diagnosis for a DMARC-failing record (Phase 2.7):
 * what exactly failed — the DKIM side, the SPF side, or both — in
 * terms an email admin can act on. (A DMARC fail under the RFC 7489
 * OR-rule always means neither mechanism produced an aligned pass;
 * this spells out WHY each side didn't.)
 */
function recordFailureDiagnosis($record) {
    if (($record['dmarc_result'] ?? '') !== 'fail') {
        return '';
    }

    // DKIM side
    $dkimEntries = $record['dkim_entries'] ?? [];
    if (empty($dkimEntries)) {
        $dkimNote = 'no DKIM signature';
    } else {
        $dkimNote = null;
        foreach ($dkimEntries as $entry) {
            if (($entry['result'] ?? '') === 'pass') {
                $dkimNote = 'DKIM signature valid (d=' . $entry['domain'] . ') but not aligned with the From domain';
                break;
            }
        }
        if ($dkimNote === null) {
            $dkimNote = 'DKIM signature failed validation (d=' . ($dkimEntries[0]['domain'] ?? '') . ')';
        }
    }

    // SPF side
    $spfEntries = $record['spf_entries'] ?? [];
    if (empty($spfEntries)) {
        $spfNote = 'no SPF result reported';
    } else {
        $spfNote = null;
        foreach ($spfEntries as $entry) {
            if (($entry['result'] ?? '') === 'pass') {
                $spfNote = 'SPF passed for ' . $entry['domain'] . ' but that domain is not aligned with the From domain';
                break;
            }
        }
        if ($spfNote === null) {
            $spfNote = 'SPF failed for ' . ($spfEntries[0]['domain'] ?? '');
        }
    }

    $diagnosis = 'Failing: ' . $dkimNote . '; ' . $spfNote . '.';
    if (!empty($record['service'])) {
        $diagnosis .= ' If ' . $record['service']['label'] . ' sends mail for you, its authentication setup for your domain needs fixing (DKIM delegation / SPF include); if you don\'t recognise it, treat this as likely spoofing.';
    }
    return $diagnosis;
}
