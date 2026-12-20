<?php
/**
 * DMARCConsole DMARC Report Fetcher - Simplified CLI Script
 * 
 * This script fetches DMARC reports from IMAP mailboxes and processes them into the database.
 * Designed to be run via cron job.
 * 
 * Usage: php backend/fetch_reports.php [--file <report.xml>] [--dir <directory>]
 * 
 * Options:
 *   (none)          Fetch from the configured ingestion source (IMAP,
 *                   Microsoft 365 or Gmail), as run from cron.
 *   --file <path>   Import a single DMARC aggregate report file instead
 *                   of fetching. Repeatable.
 *   --dir <path>    Import every supported report file in a directory
 *                   (bulk import of historical reports, e.g. when
 *                   migrating from another DMARC tool). Repeatable.
 *   --help          Show usage and exit.
 *
 * Imported files go through the exact same processing as mailbox-fetched
 * attachments — same decompression (.xml, .gz, .zip), same domain check,
 * same duplicate detection — so re-importing a report that is already in
 * the database is a no-op, exactly like re-fetching the same email.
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
// Phase 3.37: raw-MIME parsing + Microsoft Graph client for the API
// ingestion sources (the IMAP path below does not use them).
require_once __DIR__ . '/../inc/mime_parser.php';
require_once __DIR__ . '/../inc/graph_client.php';
require_once __DIR__ . '/../inc/gmail_client.php';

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

        // Ingestion source dispatch (Phases 3.37/3.38). IMAP remains
        // the default; 'microsoft' reads the connected Microsoft 365
        // mailbox through the Graph API, 'gmail' the connected Gmail
        // mailbox through the Gmail API.
        $db_settings = dmarc_load_db_settings($this->db);
        $source = (string)(dmarc_resolve_key('ingestion_source', $db_settings) ?? 'imap');
        if ($source === 'microsoft') {
            $this->processMicrosoftMailbox($db_settings);
            $this->log("DMARC report fetcher completed.");
            return;
        }
        if ($source === 'gmail') {
            $this->processGmailMailbox($db_settings);
            $this->log("DMARC report fetcher completed.");
            return;
        }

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
     * Parse the file-import command-line options.
     *
     * Returns null when no arguments were given (the caller then runs
     * the normal mailbox fetch, exactly as cron does). Otherwise returns
     * ['files' => [...], 'dirs' => [...], 'help' => bool]. Throws
     * InvalidArgumentException on an unknown option or a missing value,
     * so a typo can never silently turn into a mailbox fetch.
     */
    public static function parseImportArgs(array $args) {
        if (empty($args)) {
            return null;
        }
        $options = ['files' => [], 'dirs' => [], 'help' => false];
        $count = count($args);
        for ($i = 0; $i < $count; $i++) {
            $arg = $args[$i];
            if ($arg === '--help' || $arg === '-h') {
                $options['help'] = true;
            } elseif ($arg === '--file' || $arg === '--dir') {
                if ($i + 1 >= $count) {
                    throw new InvalidArgumentException("Option $arg requires a path argument.");
                }
                $options[$arg === '--file' ? 'files' : 'dirs'][] = $args[++$i];
            } elseif (strpos($arg, '--file=') === 0) {
                $options['files'][] = substr($arg, 7);
            } elseif (strpos($arg, '--dir=') === 0) {
                $options['dirs'][] = substr($arg, 6);
            } else {
                throw new InvalidArgumentException("Unknown option: $arg");
            }
        }
        return $options;
    }

    /**
     * Usage text for the command-line modes.
     */
    public static function importUsage() {
        return "Usage: php backend/fetch_reports.php [--file <report.xml>] [--dir <directory>]\n"
            . "\n"
            . "With no options, fetches DMARC reports from the configured ingestion\n"
            . "source (IMAP, Microsoft 365 or Gmail), as run from cron.\n"
            . "\n"
            . "Options:\n"
            . "  --file <path>   Import a single DMARC aggregate report file (.xml, .gz or .zip). Repeatable.\n"
            . "  --dir <path>    Import every supported report file in a directory. Repeatable.\n"
            . "  --help          Show this usage text.\n";
    }

    /**
     * File import mode: feed local DMARC aggregate report files through
     * the same processing path as mailbox-fetched attachments.
     *
     * Prints one result line per file plus a summary, and returns the
     * process exit code: 1 when nothing could be imported at all (no
     * files found, or every file failed), 0 otherwise — a batch that
     * imported some reports, or found only duplicates, did its job.
     */
    public function runImport(array $options) {
        $this->log("Starting DMARC report file import...");

        $files = $options['files'];
        foreach ($options['dirs'] as $dir) {
            if (!is_dir($dir)) {
                $this->logError("Import directory not found: $dir");
                continue;
            }
            $entries = scandir($dir);
            if ($entries === false) {
                $this->logError("Cannot read import directory: $dir");
                continue;
            }
            sort($entries);
            foreach ($entries as $entry) {
                $path = $dir . DIRECTORY_SEPARATOR . $entry;
                if (is_file($path) && preg_match('/\.(xml|gz|gzip|zip)$/i', $entry)) {
                    $files[] = $path;
                }
            }
        }

        if (empty($files)) {
            $this->logError("No report files found to import.");
            return 1;
        }

        $imported = 0;
        $duplicates = 0;
        $failed = 0;
        foreach ($files as $file) {
            $outcome = $this->importReportFile($file);
            $name = basename($file);
            if ($outcome['status'] === 'imported') {
                $imported++;
                echo "$name: imported\n";
                $this->log("File import: $file -> imported");
            } elseif ($outcome['status'] === 'duplicate') {
                $duplicates++;
                echo "$name: duplicate-skipped (report already in database)\n";
                $this->log("File import: $file -> duplicate, skipped");
            } else {
                $failed++;
                echo "$name: FAILED ({$outcome['reason']})\n";
                $this->log("File import: $file -> failed ({$outcome['reason']})");
            }
        }

        $total = count($files);
        echo "Import complete: $imported imported, $duplicates duplicate-skipped, $failed failed (of $total files).\n";
        $this->log("File import completed: $imported imported, $duplicates duplicate-skipped, $failed failed (of $total files).");

        return ($failed === $total) ? 1 : 0;
    }

    /**
     * Import one report file through the shared processing path.
     *
     * Builds the same attachment array the mailbox extractors produce
     * (filename / data / type / size) and hands it to
     * processDmarcReport(), so decompression, the domain check and
     * duplicate detection behave exactly as they do for a fetched
     * email. Stored reports carry no mailbox attribution in the schema
     * — a report is identified by its own org name and report ID — so
     * imported reports need (and get) no separate source marker; the
     * import itself is recorded in the fetch log by runImport().
     *
     * Returns ['status' => 'imported'|'duplicate'|'failed',
     *           'reason' => string] ('reason' only for 'failed').
     */
    private function importReportFile($path) {
        if (!is_file($path) || !is_readable($path)) {
            return ['status' => 'failed', 'reason' => 'file not found or not readable'];
        }
        $data = file_get_contents($path);
        if ($data === false) {
            return ['status' => 'failed', 'reason' => 'could not read file'];
        }

        // MIME-style subtype from the extension, matching the values
        // the IMAP extractor and the MIME parser put in 'type'.
        $typeByExtension = ['xml' => 'xml', 'zip' => 'zip', 'gz' => 'gzip', 'gzip' => 'gzip'];
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $attachment = [
            'filename' => basename($path),
            'data' => $data,
            'type' => $typeByExtension[$extension] ?? '',
            'size' => strlen($data)
        ];

        if (!$this->isDmarcReport($attachment)) {
            return ['status' => 'failed', 'reason' => 'not a DMARC aggregate report file'];
        }

        $result = $this->processDmarcReport($attachment);
        if ($result === 'success') {
            return ['status' => 'imported'];
        }
        if ($result === 'duplicate') {
            return ['status' => 'duplicate'];
        }
        if ($result === 'domain_not_found') {
            return ['status' => 'failed', 'reason' => 'domain not found in database'];
        }
        return ['status' => 'failed', 'reason' => 'processing failed (see log for details)'];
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
            
            // Process from the highest message number downwards.
            //
            // processMessageAction() moves or deletes each message while we
            // iterate, which renumbers every higher message number. With the
            // ascending order that the search returns, the not-yet-processed
            // messages drift and later iterations hit 'Bad message number' or
            // copy the wrong message. Descending order keeps the remaining
            // (lower) numbers stable.
            rsort($messages);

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
                    if ($result === 'success' || $result === 'duplicate') {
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
     * Classify and process one already-parsed message (API sources).
     *
     * Mirrors processMessage()'s classification order exactly —
     * forensic (RFC 6591) first, then TLS-RPT (RFC 8460), then
     * aggregate XML — but works on the parts produced by
     * dmarc_parse_mime_message() and files the message through the
     * caller's action callback ('when_done' / 'when_failed') instead of
     * IMAP operations. The IMAP path is deliberately left untouched:
     * it is the production-proven one.
     */
    private function processParsedMessage(array $parsed, callable $applyAction) {
        try {
            $this->log("Processing message: " . ($parsed['subject'] ?? ''));

            // Classification step 1: forensic / failure reports. Mirrors
            // extractForensicParts(): a feedback-report part wins; a
            // text/plain part carrying a Feedback-Type field is the
            // fallback; the original message's headers ride along when
            // present.
            $feedbackRaw = null;
            $headersRaw = null;
            foreach ($parsed['parts'] as $part) {
                if ($part['subtype'] === 'feedback-report') {
                    $feedbackRaw = $part['body'];
                }
                if ($part['content_type'] === 'message/rfc822') {
                    $split = preg_split("/\r\n\r\n|\n\n/", $part['body'], 2);
                    $headersRaw = $split[0];
                } elseif ($part['content_type'] === 'text/rfc822-headers') {
                    $headersRaw = $part['body'];
                }
            }
            if ($feedbackRaw === null) {
                foreach ($parsed['parts'] as $part) {
                    if ($part['content_type'] === 'text/plain' && preg_match('/^Feedback-Type:/mi', $part['body'])) {
                        $feedbackRaw = $part['body'];
                        break;
                    }
                }
            }
            if ($feedbackRaw !== null && trim($feedbackRaw) !== '') {
                $result = $this->processForensicReport(
                    ['feedback_raw' => $feedbackRaw, 'headers_raw' => $headersRaw],
                    $parsed['message_id'] ?? null
                );
                if ($result === 'success') {
                    $applyAction('when_done');
                } else {
                    $this->log("Forensic report processing failed, processing as failed");
                    $applyAction('when_failed');
                }
                return true;
            }

            // Attachments, in the shape the IMAP extractor produces:
            // a part counts when it has a filename or a report-ish
            // content subtype (cf. extractPart + isDmarcContentType).
            $attachments = [];
            foreach ($parsed['parts'] as $part) {
                if ($part['filename'] !== '' || in_array($part['subtype'], ['xml', 'zip', 'gzip'], true)) {
                    $attachments[] = [
                        'filename' => $part['filename'],
                        'data' => $part['body'],
                        'type' => $part['subtype'],
                        'size' => strlen($part['body'])
                    ];
                }
            }

            // Classification step 2: TLS-RPT JSON attachments.
            foreach ($attachments as $attachment) {
                $tlsRpt = $this->sniffTlsRptJson($attachment);
                if ($tlsRpt !== null) {
                    $result = $this->processTlsRptReport($tlsRpt);
                    if ($result === 'success') {
                        $applyAction('when_done');
                    } else {
                        $this->log("TLS-RPT report processing failed, processing as failed");
                        $applyAction('when_failed');
                    }
                    return true;
                }
            }

            $hasValidReport = false;
            foreach ($attachments as $attachment) {
                if ($this->isDmarcReport($attachment)) {
                    $result = $this->processDmarcReport($attachment);
                    if ($result === 'success' || $result === 'duplicate') {
                        $hasValidReport = true;
                    } elseif ($result === 'domain_not_found') {
                        $this->log("Domain not found for report, processing as failed");
                        $applyAction('when_failed');
                        return true;
                    }
                }
            }

            if ($hasValidReport) {
                $applyAction('when_done');
                return true;
            }
            $this->log("No valid DMARC reports found, processing as failed");
            $applyAction('when_failed');
            return true;

        } catch (Exception $e) {
            $this->logError("Error processing parsed message: " . $e->getMessage());
            $applyAction('when_failed');
            return false;
        }
    }

    /**
     * Microsoft 365 ingestion source (Phase 3.37): read unread messages
     * from the connected mailbox's Inbox through Microsoft Graph, run
     * each through the shared classification, and file it according to
     * the same when_done / when_failed actions the IMAP source uses
     * (move_to:<folder> files into a subfolder of the Inbox with that
     * name, created on first use — the same layout the IMAP source's
     * INBOX.processed / INBOX.failed filing produces).
     */
    private function processMicrosoftMailbox(array $db_settings) {
        $tenant = (string)(dmarc_resolve_key('ms_tenant_id', $db_settings) ?? '');
        $client_id = (string)(dmarc_resolve_key('ms_client_id', $db_settings) ?? '');
        $client_secret = (string)(dmarc_resolve_key('ms_client_secret', $db_settings) ?? '');
        if ($tenant === '' || $client_id === '' || $client_secret === '') {
            $this->logError("Microsoft 365 ingestion is selected but the tenant ID, client ID and client secret are not all configured in Settings.");
            return;
        }
        $store = dmarc_ms_token_store_mysqli($this->db);
        $tokens = $store['load']();
        if (empty($tokens['refresh_token'])) {
            $this->logError("Microsoft 365 ingestion is selected but no mailbox is connected. Use the Connect button in Settings.");
            return;
        }

        $mailbox_address = (string)(dmarc_resolve_key('ms_mailbox_address', $db_settings) ?? '');
        $client = new DmarcGraphClient($tenant, $client_id, $client_secret, $store, $mailbox_address);
        $account = (string)(dmarc_resolve_key('ms_account', $db_settings) ?? '');
        $target = $mailbox_address !== '' ? $mailbox_address . ($account !== '' ? " (via $account)" : '') : $account;
        $this->log("Processing Microsoft 365 mailbox" . ($target !== '' ? ": $target" : ''));

        try {
            $client->access_token(); // fail fast on an expired/revoked grant
            $messages = $client->list_unread('inbox', 50);
            if (empty($messages)) {
                $this->log("No new messages found in Microsoft 365 mailbox");
                return;
            }
            $this->log("Found " . count($messages) . " unread messages, processing all");

            $folder_ids = [];
            $processed = 0;
            foreach ($messages as $message) {
                $message_id = $message['id'];
                $raw = $client->get_message_mime($message_id);
                $parsed = dmarc_parse_mime_message($raw);
                $applyAction = function ($which) use ($client, $message_id, &$folder_ids) {
                    $action_setting = $this->fetcherConfig['mailboxes'][$which] ?? 'mark_seen';
                    foreach ((array)$action_setting as $action) {
                        $this->applyMicrosoftAction($client, $message_id, $action, $folder_ids);
                    }
                };
                if ($this->processParsedMessage($parsed, $applyAction)) {
                    $processed++;
                }
            }
            $this->log("Processed $processed messages from Microsoft 365 mailbox");
        } catch (Exception $e) {
            $this->logError("Error processing Microsoft 365 mailbox: " . $e->getMessage());
        }
    }

    /** Execute one fetcher action against a Graph message. */
    private function applyMicrosoftAction($client, $message_id, $action, array &$folder_ids) {
        try {
            if ($action === 'mark_seen') {
                $client->mark_read($message_id);
                $this->log("Marked Microsoft message as read");
            } elseif ($action === 'delete') {
                // The 'delete' filing action means move to trash:
                // the message lands in Deleted Items, recoverable —
                // never an immediate permanent delete.
                $client->move_message($message_id, 'deleteditems');
                $this->log("Moved Microsoft message to Deleted Items (trash)");
            } elseif (strpos($action, 'move_to:') === 0) {
                // The action's target names a subfolder of the Inbox
                // (created on first use) — the same layout the IMAP
                // source produces with INBOX.<folder>.
                $folder_name = substr($action, 8);
                if (!isset($folder_ids[$folder_name])) {
                    $folder_ids[$folder_name] = $client->ensure_child_folder_id('inbox', $folder_name);
                }
                $client->move_message($message_id, $folder_ids[$folder_name]);
                $this->log("Moved Microsoft message to Inbox subfolder: $folder_name");
            }
        } catch (Exception $e) {
            $this->logError("Failed to apply action '$action' to Microsoft message: " . $e->getMessage());
        }
    }


    /**
     * Gmail ingestion source (Phase 3.38): read unread messages from
     * the connected account's Inbox through the Gmail API, run each
     * through the shared classification, and file it according to the
     * same when_done / when_failed actions the other sources use
     * (Gmail files with labels: move_to:<name> applies the label
     * DMARCConsole/<name> and removes the message from the Inbox;
     * 'delete' moves it to Gmail's trash).
     */
    private function processGmailMailbox(array $db_settings) {
        $client_id = (string)(dmarc_resolve_key('google_client_id', $db_settings) ?? '');
        $client_secret = (string)(dmarc_resolve_key('google_client_secret', $db_settings) ?? '');
        if ($client_id === '' || $client_secret === '') {
            $this->logError("Gmail ingestion is selected but the client ID and client secret are not both configured in Settings.");
            return;
        }
        $store = dmarc_google_token_store_mysqli($this->db);
        $tokens = $store['load']();
        if (empty($tokens['refresh_token'])) {
            $this->logError("Gmail ingestion is selected but no mailbox is connected. Use the Connect button in Settings.");
            return;
        }

        $client = new DmarcGmailClient($client_id, $client_secret, $store);
        $account = (string)(dmarc_resolve_key('google_account', $db_settings) ?? '');
        $this->log("Processing Gmail mailbox" . ($account !== '' ? ": $account" : ''));

        try {
            $client->access_token(); // fail fast on an expired/revoked grant
            $message_ids = $client->list_unread(50);
            if (empty($message_ids)) {
                $this->log("No new messages found in Gmail mailbox");
                return;
            }
            $this->log("Found " . count($message_ids) . " unread messages, processing all");

            $label_ids = [];
            $processed = 0;
            foreach ($message_ids as $message_id) {
                $raw = $client->get_message_mime($message_id);
                $parsed = dmarc_parse_mime_message($raw);
                $applyAction = function ($which) use ($client, $message_id, &$label_ids) {
                    $action_setting = $this->fetcherConfig['mailboxes'][$which] ?? 'mark_seen';
                    foreach ((array)$action_setting as $action) {
                        $this->applyGmailAction($client, $message_id, $action, $label_ids);
                    }
                };
                if ($this->processParsedMessage($parsed, $applyAction)) {
                    $processed++;
                }
            }
            $this->log("Processed $processed messages from Gmail mailbox");
        } catch (Exception $e) {
            $this->logError("Error processing Gmail mailbox: " . $e->getMessage());
        }
    }

    /** Execute one fetcher action against a Gmail message. */
    private function applyGmailAction($client, $message_id, $action, array &$label_ids) {
        try {
            if ($action === 'mark_seen') {
                $client->mark_read($message_id);
                $this->log("Marked Gmail message as read");
            } elseif ($action === 'delete') {
                // The 'delete' filing action means move to trash on
                // every source; Google empties Gmail's trash after
                // 30 days.
                $client->trash_message($message_id);
                $this->log("Moved Gmail message to trash");
            } elseif (strpos($action, 'move_to:') === 0) {
                $label_name = DmarcGmailClient::LABEL_PREFIX . substr($action, 8);
                if (!isset($label_ids[$label_name])) {
                    $label_ids[$label_name] = $client->ensure_label_id($label_name);
                }
                $client->modify_labels($message_id, [$label_ids[$label_name]], ['INBOX', 'UNREAD']);
                $this->log("Filed Gmail message under label: $label_name");
            }
        } catch (Exception $e) {
            $this->logError("Failed to apply action '$action' to Gmail message: " . $e->getMessage());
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
                $this->trashMessage($connection, $messageNum);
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
     * Trash message (the 'delete' filing action): move it to the
     * Trash folder instead of expunging it, so a mis-filed report
     * stays recoverable. INBOX.Trash is created on first use by the
     * shared move helper.
     */
    private function trashMessage($connection, $messageNum) {
        $this->moveMessageToFolder($connection, $messageNum, 'Trash');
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
            
            // Handle compressed files.
            //
            // Decide by the magic bytes of the payload rather than by the
            // filename or the MIME subtype. Several providers deliver the
            // report as a base64 attachment whose RFC 2047 encoded filename
            // contains no literal '.gz' (web.de: '=2Exml=2Egz') and whose
            // IMAP subtype is upper-cased ('GZIP'), so both strict string
            // comparisons below miss it and the raw binary reaches the XML
            // parser. The magic bytes are unambiguous.
            if (strncmp($data, "\x1f\x8b", 2) === 0) {
                $data = gzdecode($data);
            } elseif (strncmp($data, "PK\x03\x04", 4) === 0 || strncmp($data, "PK\x05\x06", 4) === 0) {
                $data = $this->extractFromZip($data);
            } elseif (strpos($attachment['filename'], '.zip') !== false || strtolower($attachment['type'] ?? '') === 'zip') {
                $data = $this->extractFromZip($data);
            } elseif (strpos($attachment['filename'], '.gz') !== false || strtolower($attachment['type'] ?? '') === 'gzip') {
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
                // 'duplicate' is success-equivalent for the mailbox
                // callers (the message is filed as done, exactly as
                // before); the distinct value exists so the file-import
                // mode can report the file as duplicate-skipped.
                return 'duplicate';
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
    // File import mode (--file / --dir) bypasses the mailbox sources
    // and feeds local report files through the same processing path.
    // With no options the script behaves exactly as before.
    $importOptions = DmarcReportFetcher::parseImportArgs(array_slice($argv ?? [], 1));
    if ($importOptions !== null && !empty($importOptions['help'])) {
        echo DmarcReportFetcher::importUsage();
        exit(0);
    }
    $fetcher = new DmarcReportFetcher();
    if ($importOptions !== null) {
        exit($fetcher->runImport($importOptions));
    }
    $fetcher->run();
} catch (InvalidArgumentException $e) {
    echo "Error: " . $e->getMessage() . "\n\n" . DmarcReportFetcher::importUsage();
    exit(1);
} catch (Exception $e) {
    echo "Fatal error: " . $e->getMessage() . "\n";
    exit(1);
}
