<?php
/**
 * DMARCConsole DMARC Report Fetcher - Simplified CLI Script
 * 
 * This script fetches DMARC reports from IMAP mailboxes and processes them into the database.
 * Designed to be run via cron job.
 * 
 * Usage: php backend/fetch_reports.php
 * 
 * Options: None (no command-line options available)
 * 
 * Debug mode can be enabled in config/conf.php by setting $debug['fetch_reports'] = true;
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
require_once __DIR__ . '/../inc/notification_helpers.php';

class DmarcReportFetcher {
    private $db;
    private $debug = false;
    private $mailboxConfig;
    private $fetcherConfig;
    private $logFile;
    
    public function __construct() {
        global $mailboxes, $fetcher, $logging, $debug;
        
        // Use debug setting from configuration
        $this->debug = $debug['fetch_reports'] ?? false;
        $this->mailboxConfig = $mailboxes;
        $this->fetcherConfig = $fetcher;
        
        // Set up log file path
        if (isset($logging) && $logging['enabled']) {
            $logDir = $logging['log_dir'];
            if (!is_dir($logDir)) {
                mkdir($logDir, 0755, true);
            }
            $this->logFile = $logDir . '/' . $logging['fetch_log'];
        }
        
        $this->connectDatabase();
    }
    
    private function connectDatabase() {
        global $database;
        
        $this->db = new mysqli($database['host'], $database['user'], $database['password'], $database['name']);
        if ($this->db->connect_error) {
            $errorMsg = "Database connection failed: " . $this->db->connect_error;
            
            // Always output error to console
            echo "[ERROR " . date('Y-m-d H:i:s') . "] [DMARC Fetcher] $errorMsg\n";
            
            // Try to log to file if logging is configured
            if ($this->logFile) {
                $logMessage = "[ERROR " . date('Y-m-d H:i:s') . "] [DMARC Fetcher] $errorMsg";
                file_put_contents($this->logFile, "$logMessage\n", FILE_APPEND | LOCK_EX);
            } else {
                // Fallback to error_log
                error_log("[DMARC Fetcher ERROR] $errorMsg");
            }
            
            // Send system error notification
            if (function_exists('safeNotifySystemError')) {
                safeNotifySystemError($errorMsg, __FILE__, __LINE__, ['script' => 'fetch_reports']);
            }
            
            exit(1);
        }
        $this->db->set_charset("utf8mb4");
    }
    
    /**
     * Main execution function
     */
    public function run() {
        $this->log("Starting DMARC report fetcher...");
        
        // Get mailbox configuration from database or config
        $mailboxes = $this->getMailboxConfigurations();
        
        if (empty($mailboxes)) {
            $this->log("No mailbox configurations found. Exiting.");
            return;
        }
        
        foreach ($mailboxes as $mailbox) {
            $this->processMailbox($mailbox);
        }
        
        $this->log("DMARC report fetcher completed.");
    }
    
    /**
     * Get mailbox configurations from conf.php
     */
    private function getMailboxConfigurations() {
        // Use the mailbox configuration from conf.php
        if (empty($this->mailboxConfig)) {
            $this->log("No mailbox configuration found in conf.php");
            return [];
        }
        
        return [
            [
                'name' => $this->mailboxConfig['name'] ?? 'DMARC Reports Mailbox',
                'host' => $this->mailboxConfig['host'],
                'port' => ($this->mailboxConfig['encryption'] === 'ssl') ? 993 : 143,
                'encryption' => $this->mailboxConfig['encryption'],
                'username' => $this->mailboxConfig['username'],
                'password' => $this->mailboxConfig['password'],
                'mailbox' => $this->mailboxConfig['mailbox'] ?? 'INBOX',
                'novalidate_cert' => $this->mailboxConfig['novalidate-cert'] ?? false
            ]
        ];
    }
    
    /**
     * Process a single mailbox
     */
    private function processMailbox($config) {
        $this->log("Processing mailbox: " . $config['name']);
        
        try {
            // Connect to IMAP
            $connection = $this->connectImap($config);
            
            // Search for unread messages
            $messages = imap_search($connection, 'UNSEEN');
            
            if (!$messages) {
                $this->log("No new messages found in " . $config['name']);
                imap_close($connection);
                return;
            }
            
            $processed = 0;
            $totalMessages = count($messages);
            
            $this->log("Found $totalMessages unread messages, processing all");
            
            foreach ($messages as $messageNum) {
                if ($this->processMessage($connection, $messageNum)) {
                    $processed++;
                }
            }
            
            $this->log("Processed $processed messages from " . $config['name']);
            
            // Expunge deleted/moved messages
            imap_expunge($connection);
            imap_close($connection);
            
        } catch (Exception $e) {
            $this->logError("Error processing mailbox " . $config['name'] . ": " . $e->getMessage());
        }
    }
    
    /**
     * Connect to IMAP server
     */
    private function connectImap($config) {
        $server = '{' . $config['host'] . ':' . $config['port'] . '/imap';
        
        if ($config['encryption'] === 'ssl') {
            $server .= '/ssl';
        } elseif ($config['encryption'] === 'starttls') {
            $server .= '/tls';
        }
        
        if ($config['novalidate_cert']) {
            $server .= '/novalidate-cert';
        }
        
        $server .= '}' . $config['mailbox'];
        
        $connection = imap_open($server, $config['username'], $config['password']);
        
        if (!$connection) {
            throw new Exception("Failed to connect to IMAP server: " . imap_last_error());
        }
        
        return $connection;
    }
    
    /**
     * Process a single email message
     */
    private function processMessage($connection, $messageNum) {
        try {
            $header = imap_headerinfo($connection, $messageNum);
            $subject = $header->subject ?? '';
            
            $this->log("Processing message #$messageNum: $subject");
            
            // Get message structure
            $structure = imap_fetchstructure($connection, $messageNum);
            
            // Classification step 1: DMARC forensic / failure reports (RFC 6591)
            // arrive as multipart/report messages with a message/feedback-report part.
            $forensicParts = $this->extractForensicParts($connection, $messageNum, $structure);
            if ($forensicParts !== null) {
                $rawHeader = imap_fetchheader($connection, $messageNum);
                $messageId = null;
                if (preg_match('/^Message-ID:\s*<([^>]+)>/mi', $rawHeader, $mm)) {
                    $messageId = trim($mm[1]);
                }
                $result = $this->processForensicReport($forensicParts, $messageId);
                if ($result === 'success') {
                    $this->processMessageAction($connection, $messageNum, 'when_done');
                } else {
                    $this->log("Forensic report processing failed, processing as failed");
                    $this->processMessageAction($connection, $messageNum, 'when_failed');
                }
                return true;
            }
            
            // Process attachments and inline content
            $attachments = $this->getAttachments($connection, $messageNum, $structure);
            
            // Classification step 2: SMTP TLS reports (RFC 8460) are JSON
            // (often gzipped) attachments; sniff for them before the
            // aggregate XML parser gets a chance to reject them.
            foreach ($attachments as $attachment) {
                $tlsRpt = $this->sniffTlsRptJson($attachment);
                if ($tlsRpt !== null) {
                    $result = $this->processTlsRptReport($tlsRpt);
                    if ($result === 'success') {
                        $this->processMessageAction($connection, $messageNum, 'when_done');
                    } else {
                        $this->log("TLS-RPT report processing failed, processing as failed");
                        $this->processMessageAction($connection, $messageNum, 'when_failed');
                    }
                    return true;
                }
            }
            
            $hasValidReport = false;
            foreach ($attachments as $attachment) {
                if ($this->isDmarcReport($attachment)) {
                    $result = $this->processDmarcReport($attachment);
                    if ($result === 'success') {
                        $hasValidReport = true;
                    } elseif ($result === 'domain_not_found') {
                        $this->log("Domain not found for report, processing as failed");
                        $this->processMessageAction($connection, $messageNum, 'when_failed');
                        return true;
                    }
                }
            }
            
            if ($hasValidReport) {
                // Process according to when_done setting
                $this->processMessageAction($connection, $messageNum, 'when_done');
                return true;
            } else {
                // Not a DMARC report, process according to when_failed setting
                $this->log("No valid DMARC reports found, processing as failed");
                $this->processMessageAction($connection, $messageNum, 'when_failed');
                return true;
            }
            
        } catch (Exception $e) {
            $this->logError("Error processing message #$messageNum: " . $e->getMessage());
            $this->processMessageAction($connection, $messageNum, 'when_failed');
            return false;
        }
    }
    
    /**
     * Process message according to configuration settings
     */
    private function processMessageAction($connection, $messageNum, $actionType) {
        $actionSetting = $this->fetcherConfig['mailboxes'][$actionType] ?? 'mark_seen';
        
        // Handle array of actions (multiple actions can be specified)
        if (is_array($actionSetting)) {
            foreach ($actionSetting as $action) {
                $this->executeMessageAction($connection, $messageNum, $action);
            }
        } else {
            $this->executeMessageAction($connection, $messageNum, $actionSetting);
        }
    }
    
    /**
     * Execute individual message action
     */
    private function executeMessageAction($connection, $messageNum, $action) {
        switch ($action) {
            case 'mark_seen':
                $this->markMessageSeen($connection, $messageNum);
                break;
                
            case 'delete':
                $this->deleteMessage($connection, $messageNum);
                break;
                
            default:
                // Handle move_to:folder_name actions
                if (strpos($action, 'move_to:') === 0) {
                    $folderName = substr($action, 8); // Remove 'move_to:' prefix
                    $this->moveMessageToFolder($connection, $messageNum, $folderName);
                }
                break;
        }
    }
    
    /**
     * Mark message as seen
     */
    private function markMessageSeen($connection, $messageNum) {
        if (imap_setflag_full($connection, $messageNum, "\\Seen")) {
            $this->log("Marked message #$messageNum as seen");
        } else {
            $this->logError("Failed to mark message #$messageNum as seen");
        }
    }
    
    /**
     * Delete message
     */
    private function deleteMessage($connection, $messageNum) {
        if (imap_delete($connection, $messageNum)) {
            $this->log("Deleted message #$messageNum");
        } else {
            $this->logError("Failed to delete message #$messageNum");
        }
    }
    
    /**
     * Move message to specific folder
     */
    private function moveMessageToFolder($connection, $messageNum, $folderName) {
        if (empty($folderName)) {
            $this->logError("No folder name specified for move operation");
            return;
        }
        
        try {
            $mailboxInfo = imap_check($connection);
            $currentMailbox = $mailboxInfo->Mailbox;
            
            // Extract server part and create target mailbox path
            $serverPart = substr($currentMailbox, 0, strrpos($currentMailbox, '}') + 1);
            $targetMailboxPath = $serverPart . 'INBOX.' . $folderName;
            
            // Create mailbox if it doesn't exist
            if (!imap_listmailbox($connection, $serverPart, 'INBOX.' . $folderName)) {
                if (imap_createmailbox($connection, $targetMailboxPath)) {
                    $this->log("Created mailbox folder: $folderName");
                } else {
                    $this->logError("Failed to create mailbox folder: $folderName");
                    return;
                }
            }
            
            // Move message
            if (imap_mail_move($connection, $messageNum, 'INBOX.' . $folderName)) {
                $this->log("Moved message #$messageNum to folder: $folderName");
            } else {
                $this->logError("Failed to move message #$messageNum to folder: $folderName - " . imap_last_error());
            }
            
        } catch (Exception $e) {
            $this->logError("Error moving message #$messageNum to folder $folderName: " . $e->getMessage());
        }
    }
    
    /**
     * Extract attachments from email
     */
    private function getAttachments($connection, $messageNum, $structure) {
        $attachments = [];
        
        if (isset($structure->parts)) {
            foreach ($structure->parts as $partNum => $part) {
                $this->extractPart($connection, $messageNum, $part, $partNum + 1, $attachments);
            }
        } else {
            // Single part message
            $this->extractPart($connection, $messageNum, $structure, 1, $attachments);
        }
        
        return $attachments;
    }
    
    /**
     * Extract a part of the email message
     */
    private function extractPart($connection, $messageNum, $part, $partNum, &$attachments) {
        $data = imap_fetchbody($connection, $messageNum, $partNum);
        
        // Decode based on encoding
        if ($part->encoding == 3) { // BASE64
            $data = base64_decode($data);
        } elseif ($part->encoding == 4) { // QUOTED-PRINTABLE
            $data = quoted_printable_decode($data);
        }
        
        // Check if this is an attachment
        $filename = '';
        if (isset($part->dparameters)) {
            foreach ($part->dparameters as $param) {
                if (strtolower($param->attribute) === 'filename') {
                    $filename = $param->value;
                    break;
                }
            }
        }
        
        if (!$filename && isset($part->parameters)) {
            foreach ($part->parameters as $param) {
                if (strtolower($param->attribute) === 'name') {
                    $filename = $param->value;
                    break;
                }
            }
        }
        
        if ($filename || $this->isDmarcContentType($part)) {
            $attachments[] = [
                'filename' => $filename,
                'data' => $data,
                'type' => $part->subtype ?? '',
                'size' => strlen($data)
            ];
        }
        
        // Process nested parts
        if (isset($part->parts)) {
            foreach ($part->parts as $subPartNum => $subPart) {
                $this->extractPart($connection, $messageNum, $subPart, $partNum . '.' . ($subPartNum + 1), $attachments);
            }
        }
    }
    
    /**
     * Check if content type suggests DMARC report
     */
    private function isDmarcContentType($part) {
        $subtype = strtolower($part->subtype ?? '');
        return in_array($subtype, ['xml', 'zip', 'gzip']);
    }
    
    /**
     * Check if attachment is a DMARC report
     */
    private function isDmarcReport($attachment) {
        $filename = strtolower($attachment['filename']);
        $type = strtolower($attachment['type']);
        
        // Check file extension or content type
        return (
            strpos($filename, '.xml') !== false ||
            strpos($filename, '.zip') !== false ||
            strpos($filename, '.gz') !== false ||
            in_array($type, ['xml', 'zip', 'gzip']) ||
            strpos($attachment['data'], '<feedback>') !== false
        );
    }
    
    /**
     * Process DMARC report data
     */
    private function processDmarcReport($attachment) {
        try {
            $data = $attachment['data'];
            
            // Handle compressed files
            if (strpos($attachment['filename'], '.zip') !== false || $attachment['type'] === 'zip') {
                $data = $this->extractFromZip($data);
            } elseif (strpos($attachment['filename'], '.gz') !== false || $attachment['type'] === 'gzip') {
                $data = gzdecode($data);
            }
            
            // Parse XML
            $xml = simplexml_load_string($data);
            if (!$xml) {
                throw new Exception("Failed to parse XML report");
            }
            
            // Extract report metadata
            $reportMetadata = [
                'org_name' => (string)$xml->report_metadata->org_name,
                'email' => (string)$xml->report_metadata->email,
                'report_id' => (string)$xml->report_metadata->report_id,
                'date_begin' => (int)$xml->report_metadata->date_range->begin,
                'date_end' => (int)$xml->report_metadata->date_range->end,
                'domain' => (string)$xml->policy_published->domain
            ];
            
            // Check if domain exists in database (don't create new ones)
            $domainId = $this->getDomainId($reportMetadata['domain']);
            if (!$domainId) {
                $this->log("Domain not found in database: " . $reportMetadata['domain']);
                return 'domain_not_found';
            }
            
            // Check if report already exists
            if ($this->reportExists($reportMetadata['report_id'], $reportMetadata['org_name'])) {
                $this->log("Report already exists: " . $reportMetadata['report_id']);
                return 'success'; // Still consider it successful since domain exists
            }
            
            // Save report to database
            $this->saveReport($xml, $reportMetadata, $domainId);
            
            $this->log("Successfully processed DMARC report: " . $reportMetadata['report_id']);
            return 'success';
            
        } catch (Exception $e) {
            $this->logError("Error processing DMARC report: " . $e->getMessage());
            return 'error';
        }
    }
    
    /**
     * Fetch and decode a single MIME part body
     */
    private function fetchPartBody($connection, $messageNum, $part, $section) {
        $data = imap_fetchbody($connection, $messageNum, $section);
        if ($data === false) {
            return '';
        }
        if ($part->encoding == 3) { // BASE64
            $data = base64_decode($data);
        } elseif ($part->encoding == 4) { // QUOTED-PRINTABLE
            $data = quoted_printable_decode($data);
        }
        return $data;
    }
    
    /**
     * Walk a MIME structure collecting every part node with its
     * IMAP section number and content type (e.g. message/feedback-report)
     */
    private function walkParts($part, $section, &$nodes) {
        $typeNames = [0 => 'text', 1 => 'message', 2 => 'application', 3 => 'audio',
                      4 => 'image', 5 => 'video', 6 => 'model', 7 => 'other'];
        $typeName = $typeNames[$part->type] ?? 'other';
        $contentType = $typeName . '/' . strtolower($part->subtype ?? '');
        
        $nodes[] = [
            'section' => $section === '' ? '1' : $section,
            'content_type' => $contentType,
            'subtype' => strtolower($part->subtype ?? ''),
            'part' => $part
        ];
        
        if (isset($part->parts)) {
            foreach ($part->parts as $i => $subPart) {
                $subSection = ($section === '') ? (string)($i + 1) : $section . '.' . ($i + 1);
                $this->walkParts($subPart, $subSection, $nodes);
            }
        }
    }
    
    /**
     * Detect a DMARC forensic/failure report (RFC 6591) in a message.
     * Returns ['feedback_raw' => ..., 'headers_raw' => ...] or null when
     * the message is not a feedback report.
     */
    private function extractForensicParts($connection, $messageNum, $structure) {
        $nodes = [];
        $this->walkParts($structure, '', $nodes);
        
        $feedbackNode = null;
        $originalNode = null;
        foreach ($nodes as $node) {
            // Note: c-client reports message/feedback-report with maintype
            // APPLICATION, so match on the subtype, not the full media type.
            if ($node['subtype'] === 'feedback-report') {
                $feedbackNode = $node;
            }
            if ($node['content_type'] === 'message/rfc822' || $node['content_type'] === 'text/rfc822-headers') {
                $originalNode = $node;
            }
        }
        
        $feedbackRaw = null;
        if ($feedbackNode !== null) {
            $feedbackRaw = $this->fetchPartBody($connection, $messageNum, $feedbackNode['part'], $feedbackNode['section']);
        } else {
            // Fallback: some senders ship the machine-readable block as a
            // plain text part instead of message/feedback-report.
            foreach ($nodes as $node) {
                if ($node['content_type'] === 'text/plain') {
                    $body = $this->fetchPartBody($connection, $messageNum, $node['part'], $node['section']);
                    if (preg_match('/^Feedback-Type:/mi', $body)) {
                        $feedbackRaw = $body;
                        break;
                    }
                }
            }
        }
        
        if ($feedbackRaw === null || trim($feedbackRaw) === '') {
            return null;
        }
        
        $headersRaw = null;
        if ($originalNode !== null) {
            $raw = $this->fetchPartBody($connection, $messageNum, $originalNode['part'], $originalNode['section']);
            if ($originalNode['content_type'] === 'message/rfc822') {
                // Keep only the embedded message's header block
                $split = preg_split("/\r\n\r\n|\n\n/", $raw, 2);
                $headersRaw = $split[0];
            } else {
                $headersRaw = $raw;
            }
        }
        
        return ['feedback_raw' => $feedbackRaw, 'headers_raw' => $headersRaw];
    }
    
    /**
     * Parse a header-style field block (the message/feedback-report body)
     * into a lowercase-keyed associative array, unfolding continuation lines.
     */
    private function parseFeedbackFields($raw) {
        $fields = [];
        $unfolded = preg_replace("/\r?\n[ \t]+/", ' ', $raw);
        foreach (preg_split('/\r\n|\r|\n/', $unfolded) as $line) {
            if (preg_match('/^([A-Za-z0-9-]+):\s*(.*)$/', $line, $m)) {
                $fields[strtolower($m[1])] = trim($m[2]);
            }
        }
        return $fields;
    }
    
    /**
     * Store a DMARC forensic/failure report (RFC 6591).
     * Unlike aggregate reports, reports for unmonitored domains are still
     * stored (domain_id NULL) - a spoofing report is exactly the case where
     * the domain may not be one of ours to begin with.
     */
    private function processForensicReport($parts, $messageId) {
        try {
            $fields = $this->parseFeedbackFields($parts['feedback_raw']);
            
            $feedbackType = $fields['feedback-type'] ?? '';
            if ($feedbackType === '') {
                throw new Exception("Feedback report is missing the Feedback-Type field");
            }
            
            // Dedupe on the outer message's Message-ID: the same mail must
            // never be inserted twice if it is re-run through the fetcher.
            if (!empty($messageId)) {
                $stmt = $this->db->prepare("SELECT COUNT(*) FROM forensic_reports WHERE message_id = ?");
                $stmt->bind_param("s", $messageId);
                $stmt->execute();
                $count = $stmt->get_result()->fetch_row()[0];
                $stmt->close();
                if ($count > 0) {
                    $this->log("Forensic report already stored (Message-ID: $messageId), skipping");
                    return 'success';
                }
            }
            
            $reportedDomain = isset($fields['reported-domain']) ? trim($fields['reported-domain']) : null;
            $domainId = null;
            if ($reportedDomain) {
                $domainId = $this->getDomainId($reportedDomain); // null when unmonitored - still stored
            }
            
            $arrivalDate = null;
            if (!empty($fields['arrival-date'])) {
                $ts = strtotime($fields['arrival-date']);
                if ($ts !== false) {
                    $arrivalDate = date('Y-m-d H:i:s', $ts);
                }
            }
            
            $cleanAddr = function($v) {
                if ($v === null) return null;
                $v = trim($v);
                if (strlen($v) >= 2 && $v[0] === '<' && substr($v, -1) === '>') {
                    $v = substr($v, 1, -1);
                }
                return $v === '' ? null : $v;
            };
            
            $sourceIp = isset($fields['source-ip']) ? trim($fields['source-ip'], " \t[]") : null;
            if ($sourceIp === '') $sourceIp = null;
            $originalMailFrom = $cleanAddr($fields['original-mail-from'] ?? null);
            $originalRcptTo = $cleanAddr($fields['original-rcpt-to'] ?? null);
            
            // Subject of the original message, from its header block
            $subject = null;
            if (!empty($parts['headers_raw'])) {
                $headerFields = $this->parseFeedbackFields($parts['headers_raw']);
                if (!empty($headerFields['subject'])) {
                    $subject = function_exists('mb_decode_mimeheader')
                        ? mb_decode_mimeheader($headerFields['subject'])
                        : $headerFields['subject'];
                }
            }
            
            $authResults = $fields['authentication-results'] ?? null;
            $authFailure = $fields['auth-failure'] ?? null;
            $userAgent = $fields['user-agent'] ?? null;
            $deliveryResult = $fields['delivery-result'] ?? null;
            $rawHeaders = $parts['headers_raw'];
            $rawFeedback = $parts['feedback_raw'];
            
            $stmt = $this->db->prepare("
                INSERT INTO forensic_reports (
                    domain_id, message_id, loaded_time, arrival_date, source_ip,
                    reported_domain, original_mail_from, original_rcpt_to, subject,
                    auth_results, auth_failure, feedback_type, user_agent,
                    delivery_result, raw_headers, raw_feedback
                ) VALUES (?, ?, NOW(), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->bind_param("issssssssssssss",
                $domainId, $messageId, $arrivalDate, $sourceIp,
                $reportedDomain, $originalMailFrom, $originalRcptTo, $subject,
                $authResults, $authFailure, $feedbackType, $userAgent,
                $deliveryResult, $rawHeaders, $rawFeedback
            );
            $stmt->execute();
            $stmt->close();
            
            $this->log("Successfully processed forensic report for " . ($reportedDomain ?? 'unknown domain') .
                       " from " . ($sourceIp ?? 'unknown IP'));
            return 'success';
            
        } catch (Exception $e) {
            $this->logError("Error processing forensic report: " . $e->getMessage());
            return 'error';
        }
    }
    
    /**
     * Sniff an attachment for an SMTP TLS report (RFC 8460): JSON with
     * organization-name and a policies array, possibly gzipped or zipped.
     * Returns ['json' => array, 'raw' => string] or null.
     */
    private function sniffTlsRptJson($attachment) {
        $data = $attachment['data'];
        $filename = strtolower($attachment['filename'] ?? '');
        $type = strtolower($attachment['type'] ?? '');
        
        try {
            if (strpos($filename, '.zip') !== false || $type === 'zip') {
                $data = $this->extractFromZip($data);
            } elseif (strpos($filename, '.gz') !== false || in_array($type, ['gzip', 'x-gzip'])) {
                $decoded = @gzdecode($data);
                if ($decoded === false) {
                    return null;
                }
                $data = $decoded;
            }
        } catch (Exception $e) {
            return null;
        }
        
        if (!is_string($data)) {
            return null;
        }
        $trimmed = ltrim($data);
        if ($trimmed === '' || $trimmed[0] !== '{') {
            return null;
        }
        
        $json = json_decode($data, true);
        if (!is_array($json)) {
            return null;
        }
        if (!isset($json['organization-name']) || !isset($json['policies']) || !is_array($json['policies'])) {
            return null;
        }
        
        return ['json' => $json, 'raw' => $data];
    }
    
    /**
     * Check if a TLS-RPT report is already stored (dedupe on org + report-id,
     * mirroring the aggregate path).
     */
    private function tlsRptReportExists($orgName, $reportId) {
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM tlsrpt_reports WHERE org_name = ? AND report_id = ?");
        $stmt->bind_param("ss", $orgName, $reportId);
        $stmt->execute();
        $result = $stmt->get_result()->fetch_row();
        $stmt->close();
        return $result[0] > 0;
    }
    
    /**
     * Store an SMTP TLS report (RFC 8460) and its policy summaries.
     * Reports for unmonitored domains are stored with domain_id NULL.
     */
    private function processTlsRptReport($tlsRpt) {
        try {
            $json = $tlsRpt['json'];
            $raw = $tlsRpt['raw'];
            
            $orgName = (string)($json['organization-name'] ?? '');
            $reportId = (string)($json['report-id'] ?? '');
            if ($reportId === '') {
                // RFC 8460 requires report-id; fall back to a content hash so
                // dedupe still works for non-conforming senders.
                $reportId = 'no-id-' . substr(sha1($raw), 0, 16);
            }
            
            $contactEmail = $json['contact-info'] ?? null;
            if (is_string($contactEmail)) {
                $contactEmail = preg_replace('/^mailto:/i', '', trim($contactEmail));
            } else {
                $contactEmail = null;
            }
            
            $beginTs = isset($json['date-range']['start-datetime']) ? strtotime($json['date-range']['start-datetime']) : false;
            $endTs = isset($json['date-range']['end-datetime']) ? strtotime($json['date-range']['end-datetime']) : false;
            if ($beginTs === false || $endTs === false) {
                throw new Exception("TLS-RPT report is missing a valid date-range");
            }
            $beginTime = date('Y-m-d H:i:s', $beginTs);
            $endTime = date('Y-m-d H:i:s', $endTs);
            
            // Report-level domain: the first policy's policy-domain
            $domain = '';
            foreach ($json['policies'] as $policySummary) {
                if (!empty($policySummary['policy']['policy-domain'])) {
                    $domain = (string)$policySummary['policy']['policy-domain'];
                    break;
                }
            }
            
            if ($this->tlsRptReportExists($orgName, $reportId)) {
                $this->log("TLS-RPT report already exists: $reportId from $orgName");
                return 'success';
            }
            
            $domainId = ($domain !== '') ? $this->getDomainId($domain) : null;
            
            $this->db->begin_transaction();
            try {
                $stmt = $this->db->prepare("
                    INSERT INTO tlsrpt_reports (
                        domain_id, domain, org_name, report_id, contact_email,
                        begin_time, end_time, loaded_time, raw_json
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), ?)
                ");
                $stmt->bind_param("isssssss",
                    $domainId, $domain, $orgName, $reportId, $contactEmail,
                    $beginTime, $endTime, $raw
                );
                $stmt->execute();
                $reportDbId = $this->db->insert_id;
                $stmt->close();
                
                $policyStmt = $this->db->prepare("
                    INSERT INTO tlsrpt_policies (
                        report_id, policy_type, policy_domain, mx_host, sending_mta_ip,
                        successful_session_count, failed_session_count,
                        failure_details_count, failure_details
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
                
                foreach ($json['policies'] as $policySummary) {
                    $policy = $policySummary['policy'] ?? [];
                    $summary = $policySummary['summary'] ?? [];
                    $failureDetails = $policySummary['failure-details'] ?? [];
                    if (!is_array($failureDetails)) {
                        $failureDetails = [];
                    }
                    
                    $policyType = (string)($policy['policy-type'] ?? 'unknown');
                    $policyDomain = (string)($policy['policy-domain'] ?? $domain);
                    
                    $mxHost = $policy['mx-host'] ?? null;
                    if (is_array($mxHost)) {
                        $mxHost = implode(', ', $mxHost);
                    }
                    if ($mxHost !== null) {
                        $mxHost = substr((string)$mxHost, 0, 255);
                    }
                    
                    $sendingMtaIp = null;
                    foreach ($failureDetails as $detail) {
                        if (!empty($detail['sending-mta-ip'])) {
                            $sendingMtaIp = (string)$detail['sending-mta-ip'];
                            break;
                        }
                    }
                    
                    $successCount = (int)($summary['total-successful-session-count'] ?? 0);
                    $failureCount = (int)($summary['total-failure-session-count'] ?? 0);
                    $failureDetailsCount = count($failureDetails);
                    $failureDetailsJson = $failureDetailsCount > 0 ? json_encode($failureDetails) : null;
                    
                    $policyStmt->bind_param("issssiiis",
                        $reportDbId, $policyType, $policyDomain, $mxHost, $sendingMtaIp,
                        $successCount, $failureCount, $failureDetailsCount, $failureDetailsJson
                    );
                    $policyStmt->execute();
                }
                $policyStmt->close();
                
                $this->db->commit();
            } catch (Exception $e) {
                $this->db->rollback();
                throw $e;
            }
            
            $this->log("Successfully processed TLS-RPT report: $reportId from $orgName");
            return 'success';
            
        } catch (Exception $e) {
            $this->logError("Error processing TLS-RPT report: " . $e->getMessage());
            return 'error';
        }
    }
    
    /**
     * Extract XML from ZIP file
     */
    private function extractFromZip($zipData) {
        $tempFile = tempnam(sys_get_temp_dir(), 'dmarc_zip_');
        file_put_contents($tempFile, $zipData);
        
        $zip = new ZipArchive();
        if ($zip->open($tempFile) === TRUE) {
            $xmlContent = $zip->getFromIndex(0);
            $zip->close();
            unlink($tempFile);
            return $xmlContent;
        }
        
        unlink($tempFile);
        throw new Exception("Failed to extract ZIP file");
    }
    
    /**
     * Get domain ID if it exists (don't create new domains)
     */
    private function getDomainId($domain) {
        $stmt = $this->db->prepare("SELECT id FROM dmarc_domains WHERE fqdn = ? AND active = 1");
        $stmt->bind_param("s", $domain);
        $stmt->execute();
        $result = $stmt->get_result();
        
        if ($row = $result->fetch_assoc()) {
            $stmt->close();
            return $row['id'];
        }
        $stmt->close();
        
        return null; // Domain not found
    }
    
    /**
     * Check if report already exists in database
     */
    private function reportExists($reportId, $orgName) {
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM dmarc_reports WHERE external_id = ? AND org = ?");
        $stmt->bind_param("ss", $reportId, $orgName);
        $stmt->execute();
        $result = $stmt->get_result()->fetch_row();
        $stmt->close();
        
        return $result[0] > 0;
    }
    
    /**
     * Save report and records to database
     */
    private function saveReport($xml, $metadata, $domainId) {
        $this->db->begin_transaction();
        
        try {
            // Convert timestamps to datetime format
            $beginTime = date('Y-m-d H:i:s', $metadata['date_begin']);
            $endTime = date('Y-m-d H:i:s', $metadata['date_end']);
            
            // Extract policy values into variables for bind_param
            $extraContactInfo = (string)$xml->report_metadata->extra_contact_info;
            $policyAdkim = (string)$xml->policy_published->adkim;
            $policyAspf = (string)$xml->policy_published->aspf;
            $policyP = (string)$xml->policy_published->p;
            $policySp = (string)$xml->policy_published->sp;
            $policyPct = (int)$xml->policy_published->pct;
            $policyFo = (string)$xml->policy_published->fo;
            
            // Insert report using correct column names
            $stmt = $this->db->prepare("
                INSERT INTO dmarc_reports (
                    domain_id, external_id, org, email, extra_contact_info,
                    begin_time, end_time, loaded_time,
                    policy_adkim, policy_aspf, policy_p, policy_sp, policy_pct, policy_fo
                ) VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), ?, ?, ?, ?, ?, ?)
            ");
            
            $stmt->bind_param("issssssssssis",
                $domainId,
                $metadata['report_id'],
                $metadata['org_name'],
                $metadata['email'],
                $extraContactInfo,
                $beginTime,
                $endTime,
                $policyAdkim,
                $policyAspf,
                $policyP,
                $policySp,
                $policyPct,
                $policyFo
            );
            
            $stmt->execute();
            $reportDbId = $this->db->insert_id;
            $stmt->close();
            
            // Insert records
            foreach ($xml->record as $record) {
                $this->saveReportRecord($reportDbId, $record);
            }
            
            $this->db->commit();
            
        } catch (Exception $e) {
            $this->db->rollback();
            throw $e;
        }
    }
    
    /**
     * Save individual report record
     */
    private function saveReportRecord($reportId, $record) {
        $stmt = $this->db->prepare("
            INSERT INTO dmarc_rptrecords (
                report_id, ip, rcount, disposition, reason, dkim_auth, dkim_auth_all, spf_auth, spf_auth_all,
                dkim_align, spf_align, envelope_to, envelope_from, header_from
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        
        $ip = (string)$record->row->source_ip;
        $count = (int)$record->row->count;
        
        // Ensure count is not empty/zero
        if ($count <= 0) {
            $count = 1; // Default to 1 if no count specified
        }
        
        // Convert disposition string to number (0=none, 1=quarantine, 2=reject)
        $dispositionStr = (string)$record->row->policy_evaluated->disposition;
        $disposition = 0; // default to none
        if ($dispositionStr === 'quarantine') $disposition = 1;
        elseif ($dispositionStr === 'reject') $disposition = 2;
        
        $reason = isset($record->row->policy_evaluated->reason) ? 
                 (string)$record->row->policy_evaluated->reason->type : '';
        
        // Build DKIM auth data. The legacy dkim_auth column keeps its
        // historical meaning — the FIRST auth entry packed as
        // "domain:result:selector" — while dkim_auth_all (Phase 2.7)
        // preserves EVERY DKIM entry as JSON, since reports can carry
        // several signatures and the extra ones are often the sending
        // service's own identity.
        $dkimAuth = '';
        $dkimAuthAll = null;
        if (isset($record->auth_results->dkim)) {
            $dkimEntries = [];
            foreach ($record->auth_results->dkim as $dkimEntry) {
                $dkimEntries[] = [
                    'domain' => (string)$dkimEntry->domain,
                    'result' => (string)$dkimEntry->result,
                    'selector' => isset($dkimEntry->selector) ?
                                  (string)$dkimEntry->selector : ''
                ];
            }
            if (!empty($dkimEntries)) {
                $first = $dkimEntries[0];
                $dkimAuth = "{$first['domain']}:{$first['result']}:{$first['selector']}";
                $dkimAuthAll = json_encode($dkimEntries);
            }
        }

        // Build SPF auth data — same pattern: legacy column = first
        // entry packed as "domain:result"; spf_auth_all = every entry
        // as JSON (including the scope element when the reporter sent it).
        $spfAuth = '';
        $spfAuthAll = null;
        if (isset($record->auth_results->spf)) {
            $spfEntries = [];
            foreach ($record->auth_results->spf as $spfEntry) {
                $entry = [
                    'domain' => (string)$spfEntry->domain,
                    'result' => (string)$spfEntry->result
                ];
                if (isset($spfEntry->scope)) {
                    $entry['scope'] = (string)$spfEntry->scope;
                }
                $spfEntries[] = $entry;
            }
            if (!empty($spfEntries)) {
                $first = $spfEntries[0];
                $spfAuth = "{$first['domain']}:{$first['result']}";
                $spfAuthAll = json_encode($spfEntries);
            }
        }
        
        // Convert alignment results to numbers (0=fail, 1=pass)
        $dkimAlign = isset($record->row->policy_evaluated->dkim) && 
                    (string)$record->row->policy_evaluated->dkim === 'pass' ? 1 : 0;
        $spfAlign = isset($record->row->policy_evaluated->spf) && 
                   (string)$record->row->policy_evaluated->spf === 'pass' ? 1 : 0;
        
        $envelopeTo = isset($record->identifiers->envelope_to) ? 
                     (string)$record->identifiers->envelope_to : '';
        $envelopeFrom = isset($record->identifiers->envelope_from) ? 
                       (string)$record->identifiers->envelope_from : '';
        $headerFrom = (string)$record->identifiers->header_from;
        
        // Convert IP to binary format for storage
        $ipBinary = inet_pton($ip);
        
        $stmt->bind_param("isiisssssiisss",
            $reportId, $ipBinary, $count, $disposition, $reason, $dkimAuth, $dkimAuthAll, $spfAuth, $spfAuthAll,
            $dkimAlign, $spfAlign, $envelopeTo, $envelopeFrom, $headerFrom
        );
        
        $stmt->execute();
        $stmt->close();
    }
    
    /**
     * Log message with timestamp
     */
    private function log($message) {
        $logMessage = "[" . date('Y-m-d H:i:s') . "] [DMARC Fetcher] $message";
        
        if ($this->debug) {
            echo "$logMessage\n";
        }
        
        // Log to dedicated file if configured, otherwise use error_log
        if ($this->logFile) {
            file_put_contents($this->logFile, "$logMessage\n", FILE_APPEND | LOCK_EX);
        } else {
            error_log("[DMARC Fetcher] $message");
        }
    }
    
    /**
     * Log error message
     */
    private function logError($message) {
        $logMessage = "[ERROR " . date('Y-m-d H:i:s') . "] [DMARC Fetcher] $message";
        
        echo "$logMessage\n";
        
        // Log to dedicated file if configured, otherwise use error_log
        if ($this->logFile) {
            file_put_contents($this->logFile, "$logMessage\n", FILE_APPEND | LOCK_EX);
        } else {
            error_log("[DMARC Fetcher ERROR] $message");
        }
    }
}

// Run the fetcher
try {
    $fetcher = new DmarcReportFetcher();
    $fetcher->run();
} catch (Exception $e) {
    echo "Fatal error: " . $e->getMessage() . "\n";
    exit(1);
}
