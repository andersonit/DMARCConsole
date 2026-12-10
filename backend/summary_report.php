<?php
/**
 * DMARCConsole Summary Report Generator
 * 
 * This script generates and sends summary reports to configured recipients.
 * It processes DMARC report data and formats it into digestible summaries.
 * Designed to be run via cron job at specified intervals.
 * 
 * Usage: php backend/summary_report.php [OPTIONS]
 * 
 * Options:
 *   --all                     Send to all recipients (required for cron jobs)
 *   --period=PERIOD          Override report period (last1day, last7days, last30days)
 *   --start-date=YYYY-MM-DD  Custom start date (requires --end-date)
 *   --end-date=YYYY-MM-DD    Custom end date (requires --start-date)
 *   --frequency=FREQUENCY    Filter by frequency (daily, weekly, monthly) - only with --all
 * 
 * Examples:
 *   php backend/summary_report.php --all
 *   php backend/summary_report.php --all --frequency=daily
 *   php backend/summary_report.php --all --start-date=2024-01-01 --end-date=2024-01-31
 * 
 * Debug mode can be enabled in config/conf.php by setting $debug['summary_report'] = true;
 *
 * Scheduled daily runs (--period=last1day --frequency=daily) select reports by
 * loaded_time since the 'last_daily_summary_watermark' value in admin_settings,
 * so every received report is included in exactly one daily summary regardless
 * of its report-window dates. All other run types keep window-based selection
 * and never read or move the watermark.
 * See backend/README.md for complete documentation and cron job examples.
 */

// Set server timezone for consistent logging
date_default_timezone_set(date_default_timezone_get() ?: 'UTC');

// Include configurations
require_once __DIR__ . '/../config/conf.php';
// Phase 3.3: overlay instance configuration resolved from admin_settings
// (environment > database > file) onto the config section globals.
require_once __DIR__ . '/../inc/config_resolver.php';
dmarc_apply_backend_config();
require_once __DIR__ . '/../inc/shared_functions.php';
require_once __DIR__ . '/../vendor/autoload.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;
use PHPMailer\PHPMailer\Exception;

class DmarcSummaryReporter {
    private $db;
    private $debug = false;
    private $period = 'lastweek';
    private $sendToAll = false;
    private $frequencyFilter = null; // 'daily' or 'weekly' to filter recipients
    private $recipientFilter = null; // null = all recipients; otherwise an array of dmarc_recipients ids (manual sends)
    private $domainFilter = null; // null = all domains; otherwise an array of dmarc_domains ids (manual sends)
    private $logFile;
    private $customStartDate = null; // Custom start date (YYYY-MM-DD format)
    private $customEndDate = null;   // Custom end date (YYYY-MM-DD format)
    private $dailyWatermarkMode = false; // Scheduled daily path: select by loaded_time since watermark
    private $runStartTs = null;          // Captured once per run (selection upper bound + next watermark)
    private $sendFailures = 0;           // Sends that failed this run; any failure blocks the watermark advance (Phase 3.36)
    private $loadWindowStart = null;     // 'Y-m-d H:i:s' lower bound (exclusive) for daily selection
    private $loadWindowEnd = null;       // 'Y-m-d H:i:s' upper bound (inclusive) for daily selection
    private $rdnsCache = [];             // Phase 3.0: ip => hostname (sources repeat across domains)
    private $asnCache = [];              // Phase 3.0: ip => getASNInfo() result array
    
    public function __construct($period = 'lastweek', $sendToAll = false, $frequencyFilter = null, $startDate = null, $endDate = null, $recipientFilter = null, $domainFilter = null) {
        global $logging, $debug;
        
        // Use debug setting from configuration
        $this->debug = $debug['summary_report'] ?? false;
        $this->period = $period;
        $this->sendToAll = $sendToAll;
        $this->frequencyFilter = $frequencyFilter;
        $this->recipientFilter = $recipientFilter;
        $this->domainFilter = $domainFilter;
        $this->customStartDate = $startDate;
        $this->customEndDate = $endDate;
        
        // Set up log file path
        if (isset($logging) && $logging['enabled']) {
            $logDir = $logging['log_dir'];
            if (!is_dir($logDir)) {
                mkdir($logDir, 0755, true);
            }
            $this->logFile = $logDir . '/' . $logging['summary_log'];
        }
        
        $this->connectDatabase();
    }
    
    private function connectDatabase() {
        global $database;
        
        $this->db = new mysqli($database['host'], $database['user'], $database['password'], $database['name']);
        if ($this->db->connect_error) {
            $errorMsg = "Database connection failed: " . $this->db->connect_error;
            
            // Always output error to console
            echo "[ERROR " . date('Y-m-d H:i:s') . "] [DMARC Summary] $errorMsg\n";
            
            // Try to log to file if logging is configured
            if ($this->logFile) {
                $logMessage = "[ERROR " . date('Y-m-d H:i:s') . "] [DMARC Summary] $errorMsg";
                file_put_contents($this->logFile, "$logMessage\n", FILE_APPEND | LOCK_EX);
            } else {
                // Fallback to error_log
                error_log("[DMARC Summary ERROR] $errorMsg");
            }
            
            exit(1);
        }
        $this->db->set_charset("utf8mb4");
    }

    private $brandCache = [];

    /**
     * White-label brand settings (site name, application name, logo URL)
     * from admin_settings, read once per run. Cosmetic only: any failure
     * falls back to the product defaults.
     */
    private function brandSetting($key, $default = '') {
        if (array_key_exists($key, $this->brandCache)) {
            return $this->brandCache[$key];
        }
        $value = $default;
        try {
            $stmt = $this->db->prepare("SELECT setting_value FROM admin_settings WHERE setting_key = ?");
            $stmt->bind_param("s", $key);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($row && $row['setting_value'] !== null && $row['setting_value'] !== '') {
                $value = $row['setting_value'];
            }
        } catch (Exception $e) {
            // keep the default
        }
        return $this->brandCache[$key] = $value;
    }

    private function brandVars($withLogo = false) {
        $vars = [
            'name' => $this->brandSetting('site_name', 'DMARCConsole'),
            'app_name' => $this->brandSetting('app_name', 'DMARC Reporting Service'),
            'logo_html' => '',
        ];
        if ($withLogo) {
            $app_url = $this->brandSetting('app_url', '');
            $logo = '';
            // An uploaded logo (site_assets, served by /logo.php) wins.
            try {
                $res = $this->db->query("SELECT 1 FROM site_assets WHERE asset_key = 'logo' LIMIT 1");
                if ($res && $res->num_rows > 0 && $app_url !== '') {
                    $logo = rtrim($app_url, '/') . '/logo.php';
                }
            } catch (Exception $e) {
                // Table may not exist yet on older installs.
            }
            if ($logo === '') {
                $logo = $this->brandSetting('site_logo_url', '');
            }
            if ($logo === '' && $app_url !== '') {
                $logo = rtrim($app_url, '/') . '/assets/logo.svg';
            }
            if ($logo !== '') {
                $vars['logo_html'] = "<img src='" . htmlspecialchars($logo) . "' alt='' style='height:48px; margin-bottom:10px;'><br>";
            }
        }
        return $vars;
    }
    
    /**
     * Main execution function
     */
    public function run() {
        $this->log("Starting DMARC summary report generation...");
        
        if ($this->sendToAll) {
            // Send reports to all recipients (single-admin model: one global run)
            $this->sendInstanceReport();
        } else {
            $this->log("No target specified. Use --all");
            return;
        }
        
        $this->log("DMARC summary report generation completed.");
    }
    
    /**
     * Send the summary report for this instance: every enabled, verified
     * recipient receives a report covering the domains selected for them
     * in dmarc_recipient_domains (Phase 3.1). Recipients whose selection
     * is empty receive nothing.
     */
    private function sendInstanceReport() {
        $this->log("Generating summary report for all recipients");

        // Capture the run start once: it bounds the daily selection and is
        // the value the watermark advances to after a successful run.
        $this->runStartTs = time();

        // Only the scheduled daily cron invocation uses watermark selection:
        // --all --period=last1day --frequency=daily with no custom range.
        // Manual/custom-range sends and the weekly keep window-based logic
        // and never read or move the watermark.
        $this->dailyWatermarkMode = ($this->period === 'last1day'
            && $this->frequencyFilter === 'daily'
            && !$this->customStartDate && !$this->customEndDate
            && !$this->recipientFilter && !$this->domainFilter);
        
        // Get all active domains for this instance
        $domains = $this->getInstanceDomains();
        if ($this->domainFilter) {
            $domains = array_values(array_filter($domains, function ($d) {
                return in_array(intval($d['id']), $this->domainFilter, true);
            }));
            $this->log("Domain filter applied: " . count($domains) . " domain(s) selected");
        }
        if (empty($domains)) {
            $this->log("No active domains found - nothing to report");
            return;
        }
        
        // Calculate date range
        if ($this->dailyWatermarkMode) {
            $dateRange = $this->calculateDailyWatermarkRange();
        } else {
            $dateRange = $this->calculateDateRange($this->period);
        }
        
        // Generate report data
        $reportData = $this->generateReportData($domains, $dateRange);

        if ($this->dailyWatermarkMode) {
            $this->log("Daily watermark selection: " . $reportData['summary']['total_reports'] . " report(s), " . $reportData['summary']['total_messages'] . " message(s)");
        }
        
        // Get recipients with frequency filtering
        $recipients = $this->getRecipients($this->frequencyFilter);

        if (empty($recipients)) {
            $frequencyMsg = $this->frequencyFilter ? " (frequency: {$this->frequencyFilter})" : "";
            $this->log("No recipients found" . $frequencyMsg);
            return;
        }

        // Attach each recipient's selected domains (dmarc_recipient_domains),
        // as a subset of the instance's active domain list. The filtering is
        // per-recipient presentation of the same selection window; the daily
        // watermark stays global (Phase 2.3 semantics unchanged).
        foreach ($recipients as &$recipient) {
            $recipient['domains'] = $this->getRecipientDomains($recipient['id'], $domains);
        }
        unset($recipient);

        // Check if we should send notification even when no reports are found
        global $summary;
        $sendNoReportsNotification = $summary['send_no_reports_notification'] ?? false;

        if (empty($reportData['reports'])) {
            if ($sendNoReportsNotification) {
                $this->log("No DMARC reports found - sending no-reports notification");

                // Send no-reports notification to each recipient, listing
                // only that recipient's own domains. Recipients with no
                // domains selected are skipped silently.
                foreach ($recipients as $recipient) {
                    if (empty($recipient['domains'])) {
                        continue;
                    }
                    $this->sendNoReportsEmailToRecipient($recipient, $dateRange, $recipient['domains']);
                    // Small delay between emails
                    sleep(1);
                }
            } else {
                $this->log("No DMARC reports found");
            }
            $this->advanceDailyWatermark();
            return;
        }

        // Group recipients by identical domain set, so the report data for
        // each distinct set is generated once rather than once per recipient.
        // The full-set group reuses the data generated above, keeping the
        // common case on exactly the pre-filtering code path.
        $fullSignature = $this->domainSetSignature($domains);
        $groups = [];
        foreach ($recipients as $recipient) {
            if (empty($recipient['domains'])) {
                $this->log("Skipping recipient with no domains selected: " . $recipient['email']);
                continue;
            }
            $signature = $this->domainSetSignature($recipient['domains']);
            if (!isset($groups[$signature])) {
                $groups[$signature] = [
                    'domains' => $recipient['domains'],
                    'reportData' => ($signature === $fullSignature)
                        ? $reportData
                        : $this->generateReportData($recipient['domains'], $dateRange),
                    'recipients' => []
                ];
            }
            $groups[$signature]['recipients'][] = $recipient;
        }

        // Send each group its summary, covering only its selected domains
        foreach ($groups as $group) {
            if (empty($group['reportData']['reports'])) {
                // None of this group's domains had reports in the window:
                // same treatment as the global no-reports case.
                if ($sendNoReportsNotification) {
                    foreach ($group['recipients'] as $recipient) {
                        $this->sendNoReportsEmailToRecipient($recipient, $dateRange, $group['domains']);
                        // Small delay between emails
                        sleep(1);
                    }
                }
                continue;
            }
            foreach ($group['recipients'] as $recipient) {
                $this->sendReportEmailToRecipient($recipient, $group['reportData'], $dateRange);
                // Small delay between emails
                sleep(1);
            }
        }

        $this->advanceDailyWatermark();
    }
    
    /**
     * Get all active monitored domains for this instance
     */
    private function getInstanceDomains() {
        $stmt = $this->db->prepare("
            SELECT id, fqdn
            FROM dmarc_domains
            WHERE active = 1
            ORDER BY fqdn
        ");
        $stmt->execute();
        $result = $stmt->get_result();
        
        $domains = [];
        while ($row = $result->fetch_assoc()) {
            $domains[] = $row;
        }
        $stmt->close();
        
        return $domains;
    }

    /**
     * Get all recipients with optional frequency filtering
     */
    private function getRecipients($frequencyFilter = null) {
        $sql = "
            SELECT id, email, recipient_name, report_frequency
            FROM dmarc_recipients
            WHERE enabled = 1 AND verified = 1
        ";
        
        $bindTypes = '';
        $bindValues = [];
        if ($this->recipientFilter) {
            $placeholders = implode(',', array_fill(0, count($this->recipientFilter), '?'));
            $sql .= " AND id IN ($placeholders)";
            $bindTypes .= str_repeat('i', count($this->recipientFilter));
            $bindValues = array_merge($bindValues, $this->recipientFilter);
        } elseif ($frequencyFilter) {
            $sql .= " AND report_frequency = ?";
            $bindTypes .= 's';
            $bindValues[] = $frequencyFilter;
        }

        $sql .= " ORDER BY email";

        $stmt = $this->db->prepare($sql);

        if ($bindTypes !== '') {
            $stmt->bind_param($bindTypes, ...$bindValues);
        }
        
        $stmt->execute();
        $result = $stmt->get_result();
        
        $recipients = [];
        while ($row = $result->fetch_assoc()) {
            $recipients[] = $row;
        }
        $stmt->close();
        
        return $recipients;
    }
    
    /**
     * Get the subset of the instance's active domains that a recipient
     * receives summary reports for (dmarc_recipient_domains), preserving
     * the instance domain list's order.
     */
    private function getRecipientDomains($recipientId, $domains) {
        $stmt = $this->db->prepare("
            SELECT domain_id
            FROM dmarc_recipient_domains
            WHERE recipient_id = ?
        ");
        $stmt->bind_param("i", $recipientId);
        $stmt->execute();
        $result = $stmt->get_result();

        $selectedIds = [];
        while ($row = $result->fetch_assoc()) {
            $selectedIds[] = intval($row['domain_id']);
        }
        $stmt->close();

        $subset = [];
        foreach ($domains as $domain) {
            if (in_array(intval($domain['id']), $selectedIds, true)) {
                $subset[] = $domain;
            }
        }
        return $subset;
    }

    /**
     * Signature identifying a domain set, used to group recipients whose
     * summaries cover the same domains.
     */
    private function domainSetSignature($domains) {
        $ids = [];
        foreach ($domains as $domain) {
            $ids[] = intval($domain['id']);
        }
        sort($ids);
        return implode(',', $ids);
    }

    /**
     * Read the daily-summary watermark from admin_settings.
     * Returns a unix timestamp, or null when unset/unparseable.
     */
    private function getDailyWatermark() {
        $stmt = $this->db->prepare("SELECT setting_value FROM admin_settings WHERE setting_key = 'last_daily_summary_watermark'");
        $stmt->execute();
        $result = $stmt->get_result();
        $row = $result->fetch_assoc();
        $stmt->close();

        if (!$row || $row['setting_value'] === null || trim($row['setting_value']) === '') {
            return null;
        }
        $ts = strtotime($row['setting_value']);
        return $ts === false ? null : $ts;
    }

    /**
     * Whether any send failed during this run (Phase 3.36).
     */
    public function hasSendFailures() {
        return $this->sendFailures > 0;
    }

    /**
     * Advance the daily-summary watermark to this run's start time.
     * Called only after a scheduled-daily run has completed its sends (or
     * its no-reports notifications); a no-op for every other run type, so
     * manual/custom-range and weekly runs never move the watermark.
     */
    private function advanceDailyWatermark() {
        if (!$this->dailyWatermarkMode) {
            return;
        }
        if ($this->sendFailures > 0) {
            // Phase 3.36: never advance past undelivered mail. Before this
            // guard, the Dec 4-5 2026 runs advanced the watermark while every
            // send was SMTP-rejected, silently dropping two days of summaries.
            $this->logError("Daily summary watermark NOT advanced - " . $this->sendFailures . " send(s) failed this run; the same window will be retried on the next scheduled run.");
            return;
        }
        $value = date('Y-m-d H:i:s', $this->runStartTs);
        $stmt = $this->db->prepare("
            INSERT INTO admin_settings (setting_key, setting_value, setting_type, description, is_editable)
            VALUES ('last_daily_summary_watermark', ?, 'string', 'Internal: loaded_time watermark for the scheduled daily summary', 0)
            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)
        ");
        $stmt->bind_param("s", $value);
        $stmt->execute();
        $stmt->close();
        $this->log("Daily summary watermark advanced to $value");
    }

    /**
     * Date range for the scheduled daily: everything loaded since the
     * watermark, up to this run's start. Reports arriving mid-run fall
     * above the upper bound and are picked up by the next run instead.
     * When no watermark exists yet (first run after deployment), fall back
     * to an empty window at the run start so the historical backfill is
     * never dumped into a single daily email.
     */
    private function calculateDailyWatermarkRange() {
        $watermarkTs = $this->getDailyWatermark();
        if ($watermarkTs === null) {
            $this->log("No daily summary watermark found - initialising to run start (historical backfill will not be sent)");
            $watermarkTs = $this->runStartTs;
        } elseif ($watermarkTs > $this->runStartTs) {
            $this->log("Daily summary watermark is in the future - clamping to run start");
            $watermarkTs = $this->runStartTs;
        }

        $this->loadWindowStart = date('Y-m-d H:i:s', $watermarkTs);
        $this->loadWindowEnd = date('Y-m-d H:i:s', $this->runStartTs);
        $this->log("Daily watermark window: reports loaded after {$this->loadWindowStart} up to {$this->loadWindowEnd} (UTC)");

        return [
            'start' => $watermarkTs,
            'end' => $this->runStartTs,
            'start_date' => date('Y-m-d', $watermarkTs),
            'end_date' => date('Y-m-d', $this->runStartTs),
            'period_name' => 'Received since ' . date('M j, Y H:i', $watermarkTs) . ' UTC'
        ];
    }

    /**
     * Calculate date range based on period
     */
    private function calculateDateRange($period) {
        // If custom date range is provided, use it
        if ($this->customStartDate && $this->customEndDate) {
            $startDate = strtotime($this->customStartDate . ' 00:00:00');
            $endDate = strtotime($this->customEndDate . ' 23:59:59');
            
            return [
                'start' => $startDate,
                'end' => $endDate,
                'start_date' => $this->customStartDate,
                'end_date' => $this->customEndDate,
                'period_name' => 'Custom Range (' . $this->customStartDate . ' to ' . $this->customEndDate . ')'
            ];
        }
        
        // Use predefined periods
        switch ($period) {
            case 'lastweek':
                $endDate = time();
                $startDate = strtotime('-7 days', $endDate);
                break;
            case 'last7days':
                $endDate = time();
                $startDate = strtotime('-7 days', $endDate);
                break;
            case 'last30days':
                $endDate = time();
                $startDate = strtotime('-30 days', $endDate);
                break;
            case 'last1day':
                // For daily reports, look at yesterday's calendar day
                $yesterday = strtotime('yesterday');
                $startDate = strtotime('00:00:00', $yesterday);
                $endDate = strtotime('23:59:59', $yesterday);
                break;
            default:
                $endDate = time();
                $startDate = strtotime('-7 days', $endDate);
        }
        
        return [
            'start' => $startDate,
            'end' => $endDate,
            'start_date' => date('Y-m-d', $startDate),
            'end_date' => date('Y-m-d', $endDate),
            'period_name' => $this->getPeriodName($period)
        ];
    }
    
    /**
     * Get human-readable period name
     */
    private function getPeriodName($period) {
        switch ($period) {
            case 'lastweek':
            case 'last7days':
                return 'Last Week';
            case 'last30days':
                return 'Last 30 Days';
            case 'last1day':
                return 'Yesterday';
            default:
                return 'Last Week';
        }
    }
    
    /**
     * Generate report data for domains
     */
    private function generateReportData($domains, $dateRange) {
        $reportData = [
            'reports' => [],
            'summary' => [
                'total_reports' => 0,
                'total_messages' => 0,
                'passed_dmarc' => 0,
                'failed_dmarc' => 0,
                'domains_count' => count($domains)
            ]
        ];
        
        foreach ($domains as $domain) {
            $domainData = $this->getDomainReportData($domain['id'], $dateRange);
            if (!empty($domainData['reports'])) {
                $reportData['reports'][$domain['fqdn']] = $domainData;
                
                // Update summary
                $reportData['summary']['total_reports'] += count($domainData['reports']);
                $reportData['summary']['total_messages'] += $domainData['summary']['total_messages'];
                $reportData['summary']['passed_dmarc'] += $domainData['summary']['passed_dmarc'];
                $reportData['summary']['failed_dmarc'] += $domainData['summary']['failed_dmarc'];
            }
        }
        
        return $reportData;
    }
    
    /**
     * Get report data for specific domain
     */
    private function getDomainReportData($domainId, $dateRange) {
        if ($this->dailyWatermarkMode) {
            // Scheduled daily: select by load time within the watermark
            // window, so the report list and the summary stats always cover
            // exactly the same set. Rows with NULL loaded_time never match
            // the comparison and are excluded from every daily run.
            $stmt = $this->db->prepare("
                SELECT
                    r.id, r.external_id, r.org, r.begin_time, r.end_time,
                    COUNT(rr.id) as record_count,
                    SUM(rr.rcount) as total_messages,
                    SUM(CASE WHEN rr.spf_align = 1 OR rr.dkim_align = 1 THEN rr.rcount ELSE 0 END) as passed_messages,
                    SUM(CASE WHEN rr.spf_align = 0 AND rr.dkim_align = 0 THEN rr.rcount ELSE 0 END) as failed_messages
                FROM dmarc_reports r
                LEFT JOIN dmarc_rptrecords rr ON r.id = rr.report_id
                WHERE r.domain_id = ?
                AND r.loaded_time > ?
                AND r.loaded_time <= ?
                GROUP BY r.id
                ORDER BY r.begin_time DESC
            ");

            $stmt->bind_param("iss", $domainId, $this->loadWindowStart, $this->loadWindowEnd);
        } elseif ($this->period === 'last1day') {
        // For daily reports, use date-based filtering for better accuracy
            $stmt = $this->db->prepare("
                SELECT 
                    r.id, r.external_id, r.org, r.begin_time, r.end_time,
                    COUNT(rr.id) as record_count,
                    SUM(rr.rcount) as total_messages,
                    SUM(CASE WHEN rr.spf_align = 1 OR rr.dkim_align = 1 THEN rr.rcount ELSE 0 END) as passed_messages,
                    SUM(CASE WHEN rr.spf_align = 0 AND rr.dkim_align = 0 THEN rr.rcount ELSE 0 END) as failed_messages
                FROM dmarc_reports r
                LEFT JOIN dmarc_rptrecords rr ON r.id = rr.report_id
                WHERE r.domain_id = ? 
                AND DATE(r.begin_time) = ?
                GROUP BY r.id
                ORDER BY r.begin_time DESC
            ");
            
            $targetDate = date('Y-m-d', $dateRange['start']);
            $stmt->bind_param("is", $domainId, $targetDate);
        } else {
            // Use timestamp-based filtering for other periods
            $stmt = $this->db->prepare("
                SELECT 
                    r.id, r.external_id, r.org, r.begin_time, r.end_time,
                    COUNT(rr.id) as record_count,
                    SUM(rr.rcount) as total_messages,
                    SUM(CASE WHEN rr.spf_align = 1 OR rr.dkim_align = 1 THEN rr.rcount ELSE 0 END) as passed_messages,
                    SUM(CASE WHEN rr.spf_align = 0 AND rr.dkim_align = 0 THEN rr.rcount ELSE 0 END) as failed_messages
                FROM dmarc_reports r
                LEFT JOIN dmarc_rptrecords rr ON r.id = rr.report_id
                WHERE r.domain_id = ? 
                AND r.begin_time >= ? 
                AND r.end_time <= ?
                GROUP BY r.id
                ORDER BY r.begin_time DESC
            ");
            
            $startDateTime = date('Y-m-d H:i:s', $dateRange['start']);
            $endDateTime = date('Y-m-d H:i:s', $dateRange['end']);
            $stmt->bind_param("iss", $domainId, $startDateTime, $endDateTime);
        }
        $stmt->execute();
        $result = $stmt->get_result();
        
        $reports = [];
        $summary = [
            'total_messages' => 0,
            'passed_dmarc' => 0,
            'failed_dmarc' => 0
        ];
        
        while ($row = $result->fetch_assoc()) {
            $reports[] = $row;
            $summary['total_messages'] += $row['total_messages'];
            $summary['passed_dmarc'] += $row['passed_messages'];
            $summary['failed_dmarc'] += $row['failed_messages'];
        }
        $stmt->close();
        
        // Get detailed IP/hostname data for this domain
        $ipDetails = $this->getDomainIpDetails($domainId, $dateRange);
        
        return [
            'reports' => $reports,
            'summary' => $summary,
            'ip_details' => $ipDetails
        ];
    }
    
    /**
     * Get detailed IP address and hostname data for domain
     */
    private function getDomainIpDetails($domainId, $dateRange) {
        if ($this->dailyWatermarkMode) {
            // Scheduled daily: same loaded_time watermark window as
            // getDomainReportData(), so IP stats cover the identical set.
            $stmt = $this->db->prepare("
                SELECT
                    rr.ip,
                    SUM(rr.rcount) as total_messages,
                    SUM(CASE WHEN rr.spf_align = 1 THEN rr.rcount ELSE 0 END) as spf_pass,
                    SUM(CASE WHEN rr.dkim_align = 1 THEN rr.rcount ELSE 0 END) as dkim_pass,
                    SUM(CASE WHEN rr.spf_align = 0 THEN rr.rcount ELSE 0 END) as spf_fail,
                    SUM(CASE WHEN rr.dkim_align = 0 THEN rr.rcount ELSE 0 END) as dkim_fail
                FROM dmarc_reports r
                JOIN dmarc_rptrecords rr ON r.id = rr.report_id
                WHERE r.domain_id = ?
                AND r.loaded_time > ?
                AND r.loaded_time <= ?
                GROUP BY rr.ip
                ORDER BY total_messages DESC
            ");

            $stmt->bind_param("iss", $domainId, $this->loadWindowStart, $this->loadWindowEnd);
        } elseif ($this->period === 'last1day') {
        // For daily reports, use date-based filtering for consistency
            $stmt = $this->db->prepare("
                SELECT 
                    rr.ip,
                    SUM(rr.rcount) as total_messages,
                    SUM(CASE WHEN rr.spf_align = 1 THEN rr.rcount ELSE 0 END) as spf_pass,
                    SUM(CASE WHEN rr.dkim_align = 1 THEN rr.rcount ELSE 0 END) as dkim_pass,
                    SUM(CASE WHEN rr.spf_align = 0 THEN rr.rcount ELSE 0 END) as spf_fail,
                    SUM(CASE WHEN rr.dkim_align = 0 THEN rr.rcount ELSE 0 END) as dkim_fail
                FROM dmarc_reports r
                JOIN dmarc_rptrecords rr ON r.id = rr.report_id
                WHERE r.domain_id = ? 
                AND DATE(r.begin_time) = ?
                GROUP BY rr.ip
                ORDER BY total_messages DESC
            ");
            
            $targetDate = date('Y-m-d', $dateRange['start']);
            $stmt->bind_param("is", $domainId, $targetDate);
        } else {
            // Use timestamp-based filtering for other periods
            $stmt = $this->db->prepare("
                SELECT 
                    rr.ip,
                    SUM(rr.rcount) as total_messages,
                    SUM(CASE WHEN rr.spf_align = 1 THEN rr.rcount ELSE 0 END) as spf_pass,
                    SUM(CASE WHEN rr.dkim_align = 1 THEN rr.rcount ELSE 0 END) as dkim_pass,
                    SUM(CASE WHEN rr.spf_align = 0 THEN rr.rcount ELSE 0 END) as spf_fail,
                    SUM(CASE WHEN rr.dkim_align = 0 THEN rr.rcount ELSE 0 END) as dkim_fail
                FROM dmarc_reports r
                JOIN dmarc_rptrecords rr ON r.id = rr.report_id
                WHERE r.domain_id = ? 
                AND r.begin_time >= ? 
                AND r.end_time <= ?
                GROUP BY rr.ip
                ORDER BY total_messages DESC
            ");
            
            $startDateTime = date('Y-m-d H:i:s', $dateRange['start']);
            $endDateTime = date('Y-m-d H:i:s', $dateRange['end']);
            $stmt->bind_param("iss", $domainId, $startDateTime, $endDateTime);
        }
        $stmt->execute();
        $result = $stmt->get_result();
        
        $ipDetails = [];
        while ($row = $result->fetch_assoc()) {
            // Convert binary IP to readable format
            $ip = inet_ntop($row['ip']);
            
            // Attempt to get hostname via reverse DNS lookup (cached)
            $hostname = $this->lookupHostname($ip);
            
            // Get GeoIP information
            $geoip_info = getGeoIPInfo($ip);
            
            $ipDetails[] = [
                'ip' => $ip,
                'hostname' => $hostname,
                'geoip' => $geoip_info,
                'total_messages' => $row['total_messages'],
                'spf_pass' => $row['spf_pass'],
                'dkim_pass' => $row['dkim_pass'],
                'spf_fail' => $row['spf_fail'],
                'dkim_fail' => $row['dkim_fail']
            ];
        }
        $stmt->close();
        
        // Phase 3.0: attach sender identification (identified service,
        // ASN, plain-language failure diagnosis) gathered from the
        // record-level data for this domain.
        $senderDetails = $this->getDomainIpSenderDetails($domainId, $dateRange);
        foreach ($ipDetails as &$ipData) {
            $extra = $senderDetails[$ipData['ip']] ?? null;
            $ipData['service'] = $extra['service'] ?? null;
            $ipData['asn_info'] = $extra['asn_info'] ?? null;
            $ipData['diagnosis'] = $extra['diagnosis'] ?? '';
        }
        unset($ipData);
        
        return $ipDetails;
    }
    
    /**
     * Reverse-DNS lookup with a per-run cache (Phase 3.0). Returns the
     * same values the uncached code produced ('Unknown' when the lookup
     * returns the IP itself).
     */
    private function lookupHostname($ip) {
        if (!array_key_exists($ip, $this->rdnsCache)) {
            $hostname = gethostbyaddr($ip);
            if ($hostname === $ip) {
                $hostname = 'Unknown';
            }
            $this->rdnsCache[$ip] = $hostname;
        }
        return $this->rdnsCache[$ip];
    }
    
    /**
     * ASN lookup with a per-run cache (Phase 3.0).
     */
    private function lookupAsn($ip) {
        if (!isset($this->asnCache[$ip])) {
            $this->asnCache[$ip] = getASNInfo($ip);
        }
        return $this->asnCache[$ip];
    }
    
    /**
     * Phase 3.0: per-IP sender identification for a domain, built from
     * ONE record-level query using the same window predicates as
     * getDomainIpDetails(). For each source IP: the identified sending
     * service (identifySenderService() over the union of the IP's auth
     * entries), its ASN info, and — when the IP has DMARC-failing
     * records — the highest-volume plain-language failure diagnosis.
     *
     * @return array ip => ['service' => array|null, 'asn_info' => array,
     *                      'diagnosis' => string]
     */
    private function getDomainIpSenderDetails($domainId, $dateRange) {
        if ($this->dailyWatermarkMode) {
            // Scheduled daily: same loaded_time watermark window as
            // getDomainIpDetails(), so sender data covers the same set.
            $stmt = $this->db->prepare("
                SELECT
                    rr.ip, rr.rcount,
                    rr.dkim_auth, rr.dkim_auth_all, rr.spf_auth, rr.spf_auth_all,
                    rr.dkim_align, rr.spf_align, rr.envelope_from
                FROM dmarc_reports r
                JOIN dmarc_rptrecords rr ON r.id = rr.report_id
                WHERE r.domain_id = ?
                AND r.loaded_time > ?
                AND r.loaded_time <= ?
            ");

            $stmt->bind_param("iss", $domainId, $this->loadWindowStart, $this->loadWindowEnd);
        } elseif ($this->period === 'last1day') {
            $stmt = $this->db->prepare("
                SELECT
                    rr.ip, rr.rcount,
                    rr.dkim_auth, rr.dkim_auth_all, rr.spf_auth, rr.spf_auth_all,
                    rr.dkim_align, rr.spf_align, rr.envelope_from
                FROM dmarc_reports r
                JOIN dmarc_rptrecords rr ON r.id = rr.report_id
                WHERE r.domain_id = ? 
                AND DATE(r.begin_time) = ?
            ");
            
            $targetDate = date('Y-m-d', $dateRange['start']);
            $stmt->bind_param("is", $domainId, $targetDate);
        } else {
            $stmt = $this->db->prepare("
                SELECT
                    rr.ip, rr.rcount,
                    rr.dkim_auth, rr.dkim_auth_all, rr.spf_auth, rr.spf_auth_all,
                    rr.dkim_align, rr.spf_align, rr.envelope_from
                FROM dmarc_reports r
                JOIN dmarc_rptrecords rr ON r.id = rr.report_id
                WHERE r.domain_id = ? 
                AND r.begin_time >= ? 
                AND r.end_time <= ?
            ");
            
            $startDateTime = date('Y-m-d H:i:s', $dateRange['start']);
            $endDateTime = date('Y-m-d H:i:s', $dateRange['end']);
            $stmt->bind_param("iss", $domainId, $startDateTime, $endDateTime);
        }
        $stmt->execute();
        $result = $stmt->get_result();
        
        $byIp = [];
        while ($row = $result->fetch_assoc()) {
            $ip = inet_ntop($row['ip']);
            if (!isset($byIp[$ip])) {
                $byIp[$ip] = ['dkim' => [], 'spf' => [], 'envelope_from' => '', 'diag_volumes' => []];
            }
            
            $dkimEntries = recordDkimEntries($row);
            $spfEntries = recordSpfEntries($row);
            
            // Union of this IP's auth entries (identical entries deduped)
            foreach ($dkimEntries as $entry) {
                $byIp[$ip]['dkim'][json_encode($entry)] = $entry;
            }
            foreach ($spfEntries as $entry) {
                $byIp[$ip]['spf'][json_encode($entry)] = $entry;
            }
            if ($byIp[$ip]['envelope_from'] === '' && !empty($row['envelope_from'])) {
                $byIp[$ip]['envelope_from'] = $row['envelope_from'];
            }
            
            // DMARC verdict for this record (RFC 7489 OR-rule; the
            // *_align columns store the reporter's policy_evaluated
            // results, 1/2 = pass — same mapping as the report viewer).
            $dmarcPass = in_array((int)$row['dkim_align'], [1, 2], true)
                      || in_array((int)$row['spf_align'], [1, 2], true);
            if (!$dmarcPass) {
                $hostname = $this->lookupHostname($ip);
                $asnInfo = $this->lookupAsn($ip);
                $recordService = identifySenderService([
                    'dkim' => $dkimEntries,
                    'spf' => $spfEntries,
                    'hostname' => ($hostname && $hostname !== 'Unknown') ? $hostname : 'N/A',
                    'asn_org' => $asnInfo['asn_org'] ?? '',
                    'envelope_from' => $row['envelope_from'] ?? ''
                ]);
                $diagnosis = recordFailureDiagnosis([
                    'dmarc_result' => 'fail',
                    'dkim_entries' => $dkimEntries,
                    'spf_entries' => $spfEntries,
                    'service' => $recordService
                ]);
                if ($diagnosis !== '') {
                    $byIp[$ip]['diag_volumes'][$diagnosis] =
                        ($byIp[$ip]['diag_volumes'][$diagnosis] ?? 0) + (int)$row['rcount'];
                }
            }
        }
        $stmt->close();
        
        $senderDetails = [];
        foreach ($byIp as $ip => $acc) {
            $hostname = $this->lookupHostname($ip);
            $asnInfo = $this->lookupAsn($ip);
            
            $service = identifySenderService([
                'dkim' => array_values($acc['dkim']),
                'spf' => array_values($acc['spf']),
                'hostname' => ($hostname && $hostname !== 'Unknown') ? $hostname : 'N/A',
                'asn_org' => $asnInfo['asn_org'] ?? '',
                'envelope_from' => $acc['envelope_from']
            ]);
            
            // Highest-volume diagnosis wording for this IP, if any
            $diagnosis = '';
            if (!empty($acc['diag_volumes'])) {
                arsort($acc['diag_volumes']);
                $diagnosis = array_key_first($acc['diag_volumes']);
            }
            
            $senderDetails[$ip] = [
                'service' => $service,
                'asn_info' => $asnInfo,
                'diagnosis' => $diagnosis
            ];
        }
        
        return $senderDetails;
    }
    
    /**
     * Send report email to individual recipient
     */
    private function sendReportEmailToRecipient($recipient, $reportData, $dateRange) {
        global $mailer, $summary;
        
        $this->log("Sending report email to: " . $recipient['email'] . " (frequency: " . $recipient['report_frequency'] . ")");
        
        // Generate subject from template
        $subjectTemplate = $summary['subject'] ?? 'DMARCConsole Report - {period} ({start_date} to {end_date})';
        $subject = str_replace([
            '{period}',
            '{start_date}',
            '{end_date}'
        ], [
            $dateRange['period_name'],
            $dateRange['start_date'],
            $dateRange['end_date']
        ], $subjectTemplate);
        
        // Generate HTML email body using recipient info
        $htmlBody = $this->generateHtmlReport($recipient, $reportData, $dateRange);
        
        // Generate plain-text alternative body (Phase 3.0)
        $textBody = $this->generateTextReport($recipient, $reportData, $dateRange);
        
        // Send email using backend mailer configuration
        $result = $this->sendEmail($recipient['email'], $subject, $htmlBody, $mailer, $textBody);
        
        if ($result === 'success') {
            $this->log("Report sent successfully to: " . $recipient['email']);
        } else {
            $this->sendFailures++;
            $this->logError("Failed to send report to " . $recipient['email'] . ": " . $result);
        }
    }

    /**
     * Send "no reports" notification email to individual recipient
     */
    private function sendNoReportsEmailToRecipient($recipient, $dateRange, $domains) {
        global $mailer, $summary;
        
        $this->log("Sending no-reports notification email to: " . $recipient['email'] . " (frequency: " . $recipient['report_frequency'] . ")");
        
        // Generate subject from template
        $subjectTemplate = $summary['no_reports_subject'] ?? 'DMARC Report - No Data Available for {period} ({start_date} to {end_date})';
        $subject = str_replace([
            '{period}',
            '{start_date}',
            '{end_date}'
        ], [
            $dateRange['period_name'],
            $dateRange['start_date'],
            $dateRange['end_date']
        ], $subjectTemplate);
        
        // Generate HTML email body for no reports
        $htmlBody = $this->generateNoReportsHtmlReport($recipient, $dateRange, $domains);
        
        // Generate plain-text alternative body (Phase 3.0)
        $textBody = $this->generateNoReportsTextReport($recipient, $dateRange, $domains);
        
        // Send email using backend mailer configuration
        $result = $this->sendEmail($recipient['email'], $subject, $htmlBody, $mailer, $textBody);
        
        if ($result === 'success') {
            $this->log("No-reports notification sent successfully to: " . $recipient['email']);
        } else {
            $this->sendFailures++;
            $this->logError("Failed to send no-reports notification to " . $recipient['email'] . ": " . $result);
        }
    }

    /**
     * Send email using PHPMailer with backend configuration
     */
    private function sendEmail($toEmail, $subject, $htmlBody, $mailerConfig, $textBody = null) {
        try {
            $mail = new PHPMailer(true);
            
            // Server settings
            $mail->isSMTP();
            $mail->Host = $mailerConfig['host'];
            $mail->SMTPAuth = true;
            $mail->Username = $mailerConfig['username'];
            $mail->Password = $mailerConfig['password'];
            $mail->Port = $mailerConfig['port'];
            
            // Encryption
            if ($mailerConfig['encryption'] === 'ssl') {
                $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
            } elseif ($mailerConfig['encryption'] === 'starttls') {
                $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
            }
            
            // Certificate validation
            if ($mailerConfig['novalidate-cert'] ?? false) {
                $mail->SMTPOptions = [
                    'ssl' => [
                        'verify_peer' => false,
                        'verify_peer_name' => false,
                        'allow_self_signed' => true
                    ]
                ];
            }
            
            // Recipients
            $mail->setFrom($mailerConfig['from'], $mailerConfig['from_name'] ?? 'DMARCConsole');
            $mail->addAddress($toEmail);
            $mail->addReplyTo($mailerConfig['default'] ?? $mailerConfig['from']);
            
            // Content
            $mail->isHTML(true);
            $mail->CharSet = 'UTF-8';
            $mail->Subject = $subject;
            $mail->Body = $htmlBody;
            if ($textBody !== null && $textBody !== '') {
                $mail->AltBody = $textBody;
            }
            
            $mail->send();
            return 'success';
            
        } catch (Exception $e) {
            return "Mailer Error: {$mail->ErrorInfo}";
        }
    }

    /**
     * Generate HTML report content
     */
    private function generateHtmlReport($recipient, $reportData, $dateRange) {
        $brand = $this->brandVars(true);
        $brand_name = $brand['name'];
        $brand_app_name = $brand['app_name'];
        $brand_logo_html = $brand['logo_html'];
        global $summary;
        
        $summaryData = $reportData['summary'];
        $passRate = $summaryData['total_messages'] > 0 ? 
                   round(($summaryData['passed_dmarc'] / $summaryData['total_messages']) * 100, 1) : 0;
        
        $html = "
        <html>
        <head>
            <style>
                body { font-family: Arial, sans-serif; margin: 0; padding: 20px; background-color: #f5f5f5; }
                .container { max-width: 900px; margin: 0 auto; background: white; padding: 30px; border-radius: 8px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
                .header { text-align: center; border-bottom: 2px solid #446e9b; padding-bottom: 20px; margin-bottom: 30px; }
                .header h1 { color: #446e9b; margin: 0; }
                .summary { background: #f8f9fa; padding: 20px; border-radius: 5px; margin-bottom: 30px; }
                .summary-table { width: 100%; border-collapse: collapse; }
                .summary-row { display: table-row; }
                .summary-item { display: table-cell; text-align: center; padding: 15px; width: 20%; vertical-align: top; }
                .summary-number { font-size: 2em; font-weight: bold; color: #446e9b; display: block; margin-bottom: 5px; }
                .summary-label { color: #666; font-size: 0.9em; }
                .domain-section { margin-bottom: 30px; }
                .domain-title { background: #446e9b; color: white !important; padding: 10px 15px; margin: 0; font-size: 1.1em; }
                .domain-title a, .domain-title a:link, .domain-title a:visited, .domain-title a:hover, .domain-title a:active { color: white !important; text-decoration: none !important; }
                .domain-content { border: 1px solid #dee2e6; }
                .report-table { width: 100%; border-collapse: collapse; table-layout: fixed; }
                .report-table th, .report-table td { padding: 8px 8px; text-align: left; border-bottom: 1px solid #dee2e6; word-wrap: break-word; overflow-wrap: break-word; }
                .report-table th { background: #f8f9fa; font-weight: bold; }
                .th-sub { display: block; font-weight: normal; font-size: 0.8em; color: #666; }
                .status-pass { color: #28a745; font-weight: bold; }
                .status-fail { color: #dc3545; font-weight: bold; }
                .status-warn { color: #ffc107; font-weight: bold; }
                .sender-reason { color: #666; font-size: 0.85em; }
                .diagnosis-row td { background: #fdf2f2; color: #842029; font-size: 0.9em; }
                code { background: #f8f9fa; padding: 2px 4px; border-radius: 3px; font-family: 'Courier New', monospace; }
                .footer { margin-top: 40px; padding-top: 20px; border-top: 1px solid #dee2e6; color: #666; font-size: 0.9em; }
                
                /* Narrow screens (phones): tighten the tables so columns stay
                   readable. Progressive enhancement only - the detail table's
                   7-column structure is what carries the fix in clients that
                   strip media queries. */
                @media only screen and (max-width: 620px) {
                    .summary-item { display: block; width: 100%; margin-bottom: 15px; }
                    .container { max-width: 100%; padding: 15px; }
                    body { padding: 10px; }
                    .report-table th, .report-table td { padding: 5px 4px; font-size: 0.88em; }
                    .detail-table th, .detail-table td { padding: 4px 2px; font-size: 0.8em; }
                    .detail-table th { letter-spacing: -0.3px; }
                    .detail-table code { font-size: 0.92em; }
                }
            </style>
        </head>
        <body>
            <div class='container'>
                <div class='header'>
                    " . $brand_logo_html . "<h1>" . htmlspecialchars($brand_name) . " Summary Report</h1>
                    <p>Hello " . htmlspecialchars($recipient['recipient_name']) . ",</p>
                    <p>Report Period: <strong>" . $dateRange['period_name'] . "</strong> (" . $dateRange['start_date'] . " to " . $dateRange['end_date'] . ")</p>
                </div>
                
                <div class='summary'>
                    <h2>Summary Overview</h2>
                    <table class='summary-table'>
                        <tr class='summary-row'>
                            <td class='summary-item'>
                                <span class='summary-number'>" . number_format($summaryData['total_reports']) . "</span>
                                <span class='summary-label'>Total Reports</span>
                            </td>
                            <td class='summary-item'>
                                <span class='summary-number'>" . number_format($summaryData['total_messages']) . "</span>
                                <span class='summary-label'>Total Messages</span>
                            </td>
                            <td class='summary-item'>
                                <span class='summary-number status-pass'>" . number_format($summaryData['passed_dmarc']) . "</span>
                                <span class='summary-label'>Passed DMARC</span>
                            </td>
                            <td class='summary-item'>
                                <span class='summary-number status-fail'>" . number_format($summaryData['failed_dmarc']) . "</span>
                                <span class='summary-label'>Failed DMARC</span>
                            </td>
                            <td class='summary-item'>
                                <span class='summary-number'>" . $passRate . "%</span>
                                <span class='summary-label'>Pass Rate</span>
                            </td>
                        </tr>
                    </table>
                </div>";
        
        // Add domain sections
        foreach ($reportData['reports'] as $domain => $domainData) {
            $html .= "
                <div class='domain-section'>
                    <h3 class='domain-title'>" . htmlspecialchars($domain) . "</h3>
                    <div class='domain-content'>
                        <h4 style='margin: 15px; color: #446e9b;'>Report Summary</h4>
                        <table class='report-table'>
                            <thead>
                                <tr>
                                    <th>Organization</th>
                                    <th>Report Date</th>
                                    <th>Total Messages</th>
                                    <th>Passed</th>
                                    <th>Failed</th>
                                    <th>Pass Rate</th>
                                </tr>
                            </thead>
                            <tbody>";
            
            foreach ($domainData['reports'] as $report) {
                $reportPassRate = $report['total_messages'] > 0 ? 
                                 round(($report['passed_messages'] / $report['total_messages']) * 100, 1) : 0;
                
                $html .= "
                    <tr>
                        <td>" . htmlspecialchars(reportingOrgDisplayName($report['org'])) . "</td>
                        <td>" . date('M j, Y', strtotime($report['begin_time'])) . "</td>
                        <td>" . number_format($report['total_messages']) . "</td>
                        <td class='status-pass'>" . number_format($report['passed_messages']) . "</td>
                        <td class='status-fail'>" . number_format($report['failed_messages']) . "</td>
                        <td>" . $reportPassRate . "%</td>
                    </tr>";
            }
            
            $html .= "
                            </tbody>
                        </table>";
            
            // Add IP details section if we have data
            if (!empty($domainData['ip_details'])) {
                $html .= "
                        <h4 style='margin: 20px 15px 15px 15px; color: #446e9b;'>Detailed IP Address Analysis</h4>
                        <table class='report-table detail-table'>
                            <colgroup>
                                <col style='width: 16%'>
                                <col style='width: 20%'>
                                <col style='width: 18%'>
                                <col style='width: 10%'>
                                <col style='width: 11%'>
                                <col style='width: 11%'>
                                <col style='width: 14%'>
                            </colgroup>
                            <thead>
                                <tr>
                                    <th>IP</th>
                                    <th>Host / Sender</th>
                                    <th>Location</th>
                                    <th>Msgs</th>
                                    <th>SPF<span class='th-sub'>pass / fail</span></th>
                                    <th>DKIM<span class='th-sub'>pass / fail</span></th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>";
                
                foreach ($domainData['ip_details'] as $ipData) {
                    // Calculate overall status
                    $overallStatus = 'Unknown';
                    $statusClass = '';
                    
                    if ($ipData['spf_pass'] > 0 && $ipData['dkim_pass'] > 0 && 
                        $ipData['spf_fail'] == 0 && $ipData['dkim_fail'] == 0) {
                        $overallStatus = 'Pass';
                        $statusClass = 'status-pass';
                    } elseif ($ipData['spf_pass'] > 0 || $ipData['dkim_pass'] > 0) {
                        $overallStatus = 'Partial';
                        $statusClass = 'status-warn';
                    } elseif ($ipData['spf_fail'] > 0 || $ipData['dkim_fail'] > 0) {
                        $overallStatus = 'Fail';
                        $statusClass = 'status-fail';
                    }
                    
                    // Format location information
                    $location_info = '';
                    if ($ipData['geoip']['success']) {
                        // Build location string: City, Country (region dropped -
                        // the detail table stays narrow for phone mail clients)
                        $location_parts = [];
                        if ($ipData['geoip']['city'] !== 'Unknown') {
                            $location_parts[] = htmlspecialchars($ipData['geoip']['city']);
                        }
                        if ($ipData['geoip']['country'] !== 'Unknown') {
                            $location_parts[] = htmlspecialchars($ipData['geoip']['country']);
                        }
                        
                        if (!empty($location_parts)) {
                            $location_info = implode(', ', $location_parts);
                        } else {
                            $location_info = htmlspecialchars($ipData['geoip']['country']);
                        }
                    } else {
                        $location_info = '<span style="color: #999;">' . htmlspecialchars($ipData['geoip']['country']) . '</span>';
                    }
                    
                    // Phase 3.0: sender identification cell — identified
                    // service (or 'Unidentified'), the evidence for it,
                    // and the source network (ASN).
                    $sender_info = '';
                    if (!empty($ipData['service'])) {
                        $sender_info = "<strong>" . htmlspecialchars($ipData['service']['label']) . "</strong>";
                        if (!empty($ipData['service']['reason'])) {
                            $sender_info .= "<br><span class='sender-reason'>" . htmlspecialchars($ipData['service']['reason']) . "</span>";
                        }
                    } else {
                        $sender_info = "Unidentified";
                    }
                    if (!empty($ipData['asn_info']) && !empty($ipData['asn_info']['asn'])) {
                        $sender_info .= "<br><span class='sender-reason'>AS" . intval($ipData['asn_info']['asn']) . " &middot; " . htmlspecialchars($ipData['asn_info']['asn_org']) . "</span>";
                    }
                    
                    // Host cell: hostname on the first line, sender
                    // identification (service, evidence, ASN) stacked below
                    // it - one column instead of two keeps the table narrow
                    // enough for phone mail clients.
                    $host_cell = htmlspecialchars($ipData['hostname']);
                    if ($host_cell !== '') {
                        $host_cell .= "<br>";
                    }
                    $host_cell .= $sender_info;

                    $html .= "
                        <tr>
                            <td><code>" . htmlspecialchars($ipData['ip']) . "</code></td>
                            <td>" . $host_cell . "</td>
                            <td>" . $location_info . "</td>
                            <td>" . number_format($ipData['total_messages']) . "</td>
                            <td><span class='status-pass'>" . number_format($ipData['spf_pass']) . "</span> / <span class='status-fail'>" . number_format($ipData['spf_fail']) . "</span></td>
                            <td><span class='status-pass'>" . number_format($ipData['dkim_pass']) . "</span> / <span class='status-fail'>" . number_format($ipData['dkim_fail']) . "</span></td>
                            <td class='$statusClass'>" . $overallStatus . "</td>
                        </tr>";
                    
                    // Phase 3.0: plain-language diagnosis sub-row under
                    // IPs with DMARC-failing records.
                    if (!empty($ipData['diagnosis'])) {
                        $html .= "
                        <tr class='diagnosis-row'>
                            <td colspan='7'>" . htmlspecialchars($ipData['diagnosis']) . "</td>
                        </tr>";
                    }
                }
                
                $html .= "
                            </tbody>
                        </table>";
            }
            
            $html .= "
                    </div>
                </div>";
        }
        
        $html .= "
                <div class='footer'>
                    <p>This report was automatically generated by " . htmlspecialchars($brand_app_name) . ".</p>
                    <p>If you have any questions, please contact our support team.</p>
                    <p><a href='" . ($summary['app_url'] ?? '') . "/reports/'>View detailed reports in your dashboard</a></p>
                </div>
            </div>
        </body>
        </html>";
        
        return $html;
    }
    
    /**
     * Generate plain-text report content (Phase 3.0) — the same facts as
     * generateHtmlReport(), including sender identification and failure
     * diagnoses, formatted for the email's text/plain alternative part.
     */
    private function generateTextReport($recipient, $reportData, $dateRange) {
        $brand = $this->brandVars();
        $brand_name = $brand['name'];
        $brand_app_name = $brand['app_name'];
        global $summary;
        
        $summaryData = $reportData['summary'];
        $passRate = $summaryData['total_messages'] > 0 ? 
                   round(($summaryData['passed_dmarc'] / $summaryData['total_messages']) * 100, 1) : 0;
        
        $lines = [];
        $lines[] = $brand_name . " Summary Report";
        $lines[] = "===========================";
        $lines[] = "";
        $lines[] = "Hello " . $recipient['recipient_name'] . ",";
        $lines[] = "Report Period: " . $dateRange['period_name'] . " (" . $dateRange['start_date'] . " to " . $dateRange['end_date'] . ")";
        $lines[] = "";
        $lines[] = "Summary Overview";
        $lines[] = "----------------";
        $lines[] = "Total Reports:  " . number_format($summaryData['total_reports']);
        $lines[] = "Total Messages: " . number_format($summaryData['total_messages']);
        $lines[] = "Passed DMARC:   " . number_format($summaryData['passed_dmarc']);
        $lines[] = "Failed DMARC:   " . number_format($summaryData['failed_dmarc']);
        $lines[] = "Pass Rate:      " . $passRate . "%";
        
        // Add domain sections
        foreach ($reportData['reports'] as $domain => $domainData) {
            $lines[] = "";
            $lines[] = $domain;
            $lines[] = str_repeat("=", strlen($domain));
            $lines[] = "";
            $lines[] = "Report Summary";
            $lines[] = "--------------";
            
            foreach ($domainData['reports'] as $report) {
                $reportPassRate = $report['total_messages'] > 0 ? 
                                 round(($report['passed_messages'] / $report['total_messages']) * 100, 1) : 0;
                
                $lines[] = reportingOrgDisplayName($report['org']) . " - " . date('M j, Y', strtotime($report['begin_time'])) . ": "
                         . number_format($report['total_messages']) . " messages, "
                         . number_format($report['passed_messages']) . " passed, "
                         . number_format($report['failed_messages']) . " failed (" . $reportPassRate . "% pass rate)";
            }
            
            // Add IP details section if we have data
            if (!empty($domainData['ip_details'])) {
                $lines[] = "";
                $lines[] = "Detailed IP Address Analysis";
                $lines[] = "----------------------------";
                
                foreach ($domainData['ip_details'] as $ipData) {
                    // Calculate overall status (same logic as HTML)
                    $overallStatus = 'Unknown';
                    if ($ipData['spf_pass'] > 0 && $ipData['dkim_pass'] > 0 && 
                        $ipData['spf_fail'] == 0 && $ipData['dkim_fail'] == 0) {
                        $overallStatus = 'Pass';
                    } elseif ($ipData['spf_pass'] > 0 || $ipData['dkim_pass'] > 0) {
                        $overallStatus = 'Partial';
                    } elseif ($ipData['spf_fail'] > 0 || $ipData['dkim_fail'] > 0) {
                        $overallStatus = 'Fail';
                    }
                    
                    // Format location information (same parts as HTML)
                    $location_info = '';
                    if ($ipData['geoip']['success']) {
                        $location_parts = [];
                        if ($ipData['geoip']['city'] !== 'Unknown') {
                            $location_parts[] = $ipData['geoip']['city'];
                        }
                        if ($ipData['geoip']['region'] !== 'Unknown') {
                            if (!empty($ipData['geoip']['region_code'])) {
                                $location_parts[] = $ipData['geoip']['region_code'];
                            } else {
                                $location_parts[] = $ipData['geoip']['region'];
                            }
                        }
                        if ($ipData['geoip']['country'] !== 'Unknown') {
                            $location_parts[] = $ipData['geoip']['country'];
                        }
                        
                        $location_info = !empty($location_parts) ? implode(', ', $location_parts) : $ipData['geoip']['country'];
                    } else {
                        $location_info = $ipData['geoip']['country'];
                    }
                    
                    $lines[] = "";
                    $lines[] = $ipData['ip'] . " (" . $ipData['hostname'] . ")";
                    $lines[] = "  Location: " . $location_info;
                    if (!empty($ipData['service'])) {
                        $sender_line = "  Sender: " . $ipData['service']['label'];
                        if (!empty($ipData['service']['reason'])) {
                            $sender_line .= " (" . $ipData['service']['reason'] . ")";
                        }
                        $lines[] = $sender_line;
                    } else {
                        $lines[] = "  Sender: Unidentified";
                    }
                    if (!empty($ipData['asn_info']) && !empty($ipData['asn_info']['asn'])) {
                        $lines[] = "  Network: AS" . intval($ipData['asn_info']['asn']) . " - " . $ipData['asn_info']['asn_org'];
                    }
                    $lines[] = "  Messages: " . number_format($ipData['total_messages'])
                             . " (SPF pass " . number_format($ipData['spf_pass'])
                             . ", SPF fail " . number_format($ipData['spf_fail'])
                             . ", DKIM pass " . number_format($ipData['dkim_pass'])
                             . ", DKIM fail " . number_format($ipData['dkim_fail']) . ")"
                             . " - Status: " . $overallStatus;
                    if (!empty($ipData['diagnosis'])) {
                        $lines[] = "  " . $ipData['diagnosis'];
                    }
                }
            }
        }
        
        $lines[] = "";
        $lines[] = "This report was automatically generated by " . $brand_app_name . ".";
        $lines[] = "If you have any questions, please contact our support team.";
        $lines[] = "View detailed reports in your dashboard: " . ($summary['app_url'] ?? '') . "/reports/";
        
        return implode("\n", $lines) . "\n";
    }
    
    /**
     * Generate HTML content for "no reports" notification
     */
    private function generateNoReportsHtmlReport($recipient, $dateRange, $domains) {
        $brand = $this->brandVars(true);
        $brand_name = $brand['name'];
        $brand_app_name = $brand['app_name'];
        $brand_logo_html = $brand['logo_html'];
        global $summary;
        
        // Build domain list for display
        $domainList = [];
        foreach ($domains as $domain) {
            $domainList[] = htmlspecialchars($domain['fqdn']);
        }
        $domainCount = count($domainList);
        $domainDisplay = $domainCount === 1 ? $domainList[0] : $domainCount . ' domains';
        
        $html = "
        <html>
        <head>
            <style>
                body { font-family: Arial, sans-serif; margin: 0; padding: 20px; background-color: #f5f5f5; }
                .container { max-width: 900px; margin: 0 auto; background: white; padding: 30px; border-radius: 8px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
                .header { text-align: center; border-bottom: 2px solid #446e9b; padding-bottom: 20px; margin-bottom: 30px; }
                .header h1 { color: #446e9b; margin: 0; }
                .no-data-notice { background: #f8f9fa; border: 1px solid #dee2e6; border-left: 4px solid #446e9b; color: #333; padding: 20px; border-radius: 8px; margin-bottom: 30px; }
                .no-data-notice h2 { color: #446e9b; margin-top: 0; }
                .info-section { background: #f8f9fa; padding: 20px; border-radius: 5px; margin-bottom: 30px; }
                .domain-list { background: #ffffff; border: 1px solid #dee2e6; padding: 15px; border-radius: 5px; margin: 15px 0; }
                .domain-list h4 { margin-top: 0; color: #446e9b; }
                .domain-list ul { margin: 10px 0; padding-left: 20px; }
                .domain-list li { margin: 5px 0; }
                .footer { margin-top: 40px; padding-top: 20px; border-top: 1px solid #dee2e6; color: #666; font-size: 0.9em; }
                .helpful-links { background: #f8f9fa; border: 1px solid #dee2e6; color: #333; padding: 15px; border-radius: 5px; margin: 20px 0; }
                .helpful-links h4 { margin-top: 0; color: #446e9b; }
                .helpful-links ul { margin: 10px 0; padding-left: 20px; }
                .helpful-links li { margin: 5px 0; }
                .helpful-links a { color: #446e9b; }
            </style>
        </head>
        <body>
            <div class='container'>
                <div class='header'>
                    " . $brand_logo_html . "<h1>" . htmlspecialchars($brand_name) . " Report</h1>
                    <p>Hello " . htmlspecialchars($recipient['recipient_name']) . ",</p>
                    <p>Report Period: <strong>" . $dateRange['period_name'] . "</strong> (" . $dateRange['start_date'] . " to " . $dateRange['end_date'] . ")</p>
                </div>
                
                <div class='no-data-notice'>
                    <h2>No DMARC Reports Received</h2>
                    <p>We didn't receive any DMARC reports for your " . $domainDisplay . " during this period.</p>
                    <p>This could mean:</p>
                    <ul style='margin: 0;'>
                        <li>No emails were sent from your domain(s)</li>
                        <li>Email providers haven't sent their reports yet (they can take 24-48 hours)</li>
                        <li>Your email traffic is very low</li>
                    </ul>
                </div>
                
                <div class='info-section'>
                    <h3>Monitored Domains</h3>
                    <p>We are actively monitoring the following " . ($domainCount === 1 ? 'domain' : 'domains') . " for DMARC reports:</p>
                    <div class='domain-list'>
                        <ul>";
        
        foreach ($domainList as $domain) {
            $html .= "<li><strong>" . $domain . "</strong></li>";
        }
        
        $html .= "
                        </ul>
                    </div>
                    <p><em>DMARC reports are typically sent by major email providers (Gmail, Yahoo, Outlook, etc.) on a daily basis, but timing can vary.</em></p>
                </div>
                
                <div class='helpful-links'>
                    <h4>Helpful Resources</h4>
                    <ul>
                        <li><a href='" . ($summary['app_url'] ?? '') . "/reports/'>View Historical Reports in Dashboard</a></li>
                        <li><a href='" . ($summary['app_url'] ?? '') . "/domains/'>Manage Your Domains</a></li>
                    </ul>
                </div>
                
                <div class='info-section'>
                    <h3>What's Next?</h3>
                    <p>Your DMARC monitoring is active and working correctly. If you expect to see reports but aren't receiving them consistently:</p>
                    <ol>
                        <li><strong>Verify your DMARC policy</strong> includes our reporting email address</li>
                        <li><strong>Check your email sending volume</strong> - low volume domains may not generate daily reports</li>
                        <li><strong>Wait 24-48 hours</strong> for email providers to send their reports</li>
                        <li><strong>Contact support</strong> if you continue to have concerns</li>
                    </ol>
                </div>
                
                <div class='footer'>
                    <p>This notification was automatically generated by " . htmlspecialchars($brand_app_name) . ".</p>
                    <p>If you have any questions, please contact our support team.</p>
                    <p><strong>Next report:</strong> We'll continue monitoring and send your next scheduled report when data is available.</p>
                    <p><a href='" . ($summary['app_url'] ?? '') . "/reports/'>View detailed reports in your dashboard</a></p>
                </div>
            </div>
        </body>
        </html>";
        
        return $html;
    }
    
    /**
     * Generate plain-text content for "no reports" notification
     * (Phase 3.0) — mirrors generateNoReportsHtmlReport().
     */
    private function generateNoReportsTextReport($recipient, $dateRange, $domains) {
        $brand = $this->brandVars();
        $brand_name = $brand['name'];
        $brand_app_name = $brand['app_name'];
        global $summary;
        
        // Build domain list for display
        $domainList = [];
        foreach ($domains as $domain) {
            $domainList[] = $domain['fqdn'];
        }
        $domainCount = count($domainList);
        $domainDisplay = $domainCount === 1 ? $domainList[0] : $domainCount . ' domains';
        
        $lines = [];
        $lines[] = $brand_name . " Report";
        $lines[] = "===================";
        $lines[] = "";
        $lines[] = "Hello " . $recipient['recipient_name'] . ",";
        $lines[] = "Report Period: " . $dateRange['period_name'] . " (" . $dateRange['start_date'] . " to " . $dateRange['end_date'] . ")";
        $lines[] = "";
        $lines[] = "No DMARC Reports Available";
        $lines[] = "--------------------------";
        $lines[] = "We didn't receive any DMARC reports for your " . $domainDisplay . " during this period.";
        $lines[] = "This could mean:";
        $lines[] = "- No emails were sent from your domain(s)";
        $lines[] = "- Email providers haven't sent their reports yet (they can take 24-48 hours)";
        $lines[] = "- Your email traffic is very low";
        $lines[] = "";
        $lines[] = "Monitored Domains";
        $lines[] = "-----------------";
        $lines[] = "We are actively monitoring the following " . ($domainCount === 1 ? 'domain' : 'domains') . " for DMARC reports:";
        foreach ($domainList as $domain) {
            $lines[] = "- " . $domain;
        }
        $lines[] = "";
        $lines[] = "DMARC reports are typically sent by major email providers (Gmail, Yahoo, Outlook, etc.) on a daily basis, but timing can vary.";
        $lines[] = "";
        $lines[] = "Helpful Resources";
        $lines[] = "-----------------";
        $lines[] = "- View Historical Reports in Dashboard: " . ($summary['app_url'] ?? '') . "/reports/";
        $lines[] = "- Manage Your Domains: " . ($summary['app_url'] ?? '') . "/domains/";
        $lines[] = "";
        $lines[] = "What's Next?";
        $lines[] = "------------";
        $lines[] = "Your DMARC monitoring is active and working correctly. If you expect to see reports but aren't receiving them consistently:";
        $lines[] = "1. Verify your DMARC policy includes our reporting email address";
        $lines[] = "2. Check your email sending volume - low volume domains may not generate daily reports";
        $lines[] = "3. Wait 24-48 hours for email providers to send their reports";
        $lines[] = "4. Contact support if you continue to have concerns";
        $lines[] = "";
        $lines[] = "This notification was automatically generated by " . $brand_app_name . ".";
        $lines[] = "You receive this because no DMARC data was available for the reporting period.";
        $lines[] = "If you have any questions, please contact our support team.";
        $lines[] = "Next report: We'll continue monitoring and send your next scheduled report when data is available.";
        
        return implode("\n", $lines) . "\n";
    }
    
    /**
     * Log message with timestamp
     */
    private function log($message) {
        $logMessage = "[" . date('Y-m-d H:i:s') . "] [DMARC Summary] $message";
        
        if ($this->debug) {
            echo "$logMessage\n";
        }
        
        // Log to dedicated file if configured, otherwise use error_log
        if ($this->logFile) {
            file_put_contents($this->logFile, "$logMessage\n", FILE_APPEND | LOCK_EX);
        } else {
            error_log("[DMARC Summary] $message");
        }
    }
    
    /**
     * Log error message
     */
    private function logError($message) {
        $logMessage = "[ERROR " . date('Y-m-d H:i:s') . "] [DMARC Summary] $message";
        
        echo "$logMessage\n";
        
        // Log to dedicated file if configured, otherwise use error_log
        if ($this->logFile) {
            file_put_contents($this->logFile, "$logMessage\n", FILE_APPEND | LOCK_EX);
        } else {
            error_log("[DMARC Summary ERROR] $message");
        }
    }
}

// Parse command line arguments
$period = 'lastweek';
$sendToAll = false;
$frequencyFilter = null;
$recipientFilter = null;
$domainFilter = null;

// Parse a comma-separated id list option (e.g. --recipients=1,4,11).
function parseIdList($raw, $option) {
    $ids = [];
    foreach (explode(',', $raw) as $part) {
        $part = trim($part);
        if ($part !== '' && ctype_digit($part) && intval($part) > 0) {
            $ids[] = intval($part);
        }
    }
    if (empty($ids)) {
        echo "Error: Invalid $option value. Use a comma-separated list of numeric ids.\n";
        exit(1);
    }
    return array_values(array_unique($ids));
}
$startDate = null;
$endDate = null;

for ($i = 1; $i < $argc; $i++) {
    if ($argv[$i] === '--all') {
        $sendToAll = true;
    } elseif (strpos($argv[$i], '--period=') === 0) {
        $period = substr($argv[$i], 9);
    } elseif (strpos($argv[$i], '--start-date=') === 0) {
        $startDate = substr($argv[$i], 13);
    } elseif (strpos($argv[$i], '--end-date=') === 0) {
        $endDate = substr($argv[$i], 11);
    } elseif (strpos($argv[$i], '--recipients=') === 0) {
        $recipientFilter = parseIdList(substr($argv[$i], 13), '--recipients');
    } elseif (strpos($argv[$i], '--domains=') === 0) {
        $domainFilter = parseIdList(substr($argv[$i], 10), '--domains');
    } elseif (strpos($argv[$i], '--frequency=') === 0) {
        $frequencyFilter = substr($argv[$i], 12);
        // Validate frequency filter
        if (!in_array($frequencyFilter, ['daily', 'weekly'])) {
            echo "Error: Invalid frequency '{$frequencyFilter}'. Must be 'daily' or 'weekly'.\n";
            exit(1);
        }
    }
}

// Validate date range parameters
if (($startDate && !$endDate) || (!$startDate && $endDate)) {
    echo "Error: Both --start-date and --end-date must be provided when using custom date range.\n";
    exit(1);
}

if ($startDate && $endDate) {
    // Validate date format
    $startDateTime = DateTime::createFromFormat('Y-m-d', $startDate);
    $endDateTime = DateTime::createFromFormat('Y-m-d', $endDate);
    
    if (!$startDateTime || $startDateTime->format('Y-m-d') !== $startDate) {
        echo "Error: Invalid start date format. Use YYYY-MM-DD format.\n";
        exit(1);
    }
    
    if (!$endDateTime || $endDateTime->format('Y-m-d') !== $endDate) {
        echo "Error: Invalid end date format. Use YYYY-MM-DD format.\n";
        exit(1);
    }
    
    if ($startDateTime > $endDateTime) {
        echo "Error: Start date must be before or equal to end date.\n";
        exit(1);
    }
    
    // Override period when custom dates are provided
    $period = 'custom';
}

// Validate that the id filters are only used with --all
if (($recipientFilter || $domainFilter) && !$sendToAll) {
    echo "Error: --recipients and --domains can only be used with --all option.\n";
    exit(1);
}

// Validate that frequency filter is only used with --all
if ($frequencyFilter && !$sendToAll) {
    echo "Error: --frequency can only be used with --all option.\n";
    exit(1);
}

// Run the reporter
try {
    $reporter = new DmarcSummaryReporter($period, $sendToAll, $frequencyFilter, $startDate, $endDate, $recipientFilter, $domainFilter);
    $reporter->run();
    if ($reporter->hasSendFailures()) {
        exit(1);
    }
} catch (Exception $e) {
    echo "Fatal error: " . $e->getMessage() . "\n";
    exit(1);
}
