<?php
/**
 * DMARCConsole Report Cleanup Script
 *
 * Two independent retention policies, both configured under Settings
 * (admin_settings) and resolved via inc/config_resolver.php:
 *
 *   - report_retention_days (database): how long aggregate, TLS-RPT and
 *     forensic reports are kept in the database. 0 (the default) keeps
 *     ALL report history forever — database cleanup is disabled.
 *   - mailbox_retention_days (mailbox): processed report emails older
 *     than this many days are deleted from the mailbox over IMAP. The
 *     fetcher's failed folder follows cleaner_mailbox_failed ('none',
 *     the default, means it is never cleaned).
 *
 * Designed to be run via cron job.
 * 
 * Usage: php backend/cleanup_reports.php [OPTIONS]
 * 
 * Options:
 *   --reports-only    Only clean database reports, skip mailbox cleanup
 *   --mailbox-only    Only clean mailboxes, skip database cleanup
 *   (no options)      Clean both database reports and mailboxes (default)
 * 
 * Debug mode can be enabled in config/conf.php by setting $debug['cleanup_reports'] = true;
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
// Phase 3.37: the mailbox half of the cleanup follows the active
// ingestion source; a Microsoft 365 source is cleaned through Graph.
require_once __DIR__ . '/../inc/graph_client.php';
require_once __DIR__ . '/../inc/gmail_client.php';

class DmarcReportCleaner {
    private $db;
    private $debug = false;
    private $reportsOnly = false;
    private $mailboxOnly = false;
    private $mailboxConfig;
    private $cleanerConfig;
    private $logFile;
    
    public function __construct($reportsOnly = false, $mailboxOnly = false) {
        global $mailboxes, $cleaner, $logging, $debug;
        
        // Use debug setting from configuration
        $this->debug = $debug['cleanup_reports'] ?? false;
        $this->reportsOnly = $reportsOnly;
        $this->mailboxOnly = $mailboxOnly;
        $this->mailboxConfig = $mailboxes;
        $this->cleanerConfig = $cleaner;
        
        // Set up log file path
        if (isset($logging) && $logging['enabled']) {
            $logDir = $logging['log_dir'];
            if (!is_dir($logDir)) {
                mkdir($logDir, 0755, true);
            }
            $this->logFile = $logDir . '/' . $logging['cleanup_log'];
        }
        
        $this->connectDatabase();
    }
    
    private function connectDatabase() {
        global $database;
        
        $this->db = new mysqli($database['host'], $database['user'], $database['password'], $database['name']);
        if ($this->db->connect_error) {
            $errorMsg = "Database connection failed: " . $this->db->connect_error;
            
            // Always output error to console
            echo "[ERROR " . date('Y-m-d H:i:s') . "] [DMARC Cleaner] $errorMsg\n";
            
            // Try to log to file if logging is configured
            if ($this->logFile) {
                $logMessage = "[ERROR " . date('Y-m-d H:i:s') . "] [DMARC Cleaner] $errorMsg";
                file_put_contents($this->logFile, "$logMessage\n", FILE_APPEND | LOCK_EX);
            } else {
                // Fallback to error_log
                error_log("[DMARC Cleaner ERROR] $errorMsg");
            }
            
            exit(1);
        }
        $this->db->set_charset("utf8mb4");
    }
    
    /**
     * Main execution function
     */
    public function run() {
        $this->log("Starting DMARC report and mailbox cleanup...");
        
        if (!$this->mailboxOnly) {
            $this->cleanDatabaseReports();
            $this->cleanNewReportTables();
        }
        
        if (!$this->reportsOnly) {
            $this->cleanMailboxes();
        }
        
        $this->log("DMARC cleanup completed.");
    }
    
    /**
     * Clean database reports based on the report_retention_days setting
     * ($cleaner['report_retention_days']). A value of 0 disables database
     * cleanup entirely: all report history is kept.
     */
    private function cleanDatabaseReports() {
        $retentionDays = (int)($this->cleanerConfig['report_retention_days'] ?? 0);
        if ($retentionDays <= 0) {
            $this->log("Database retention disabled (report_retention_days=0) — keeping all report history");
            return;
        }

        $this->log("Starting database reports cleanup...");
        $cutoffDate = time() - ($retentionDays * 24 * 60 * 60);
        
        $this->log("Retention: {$retentionDays} days (cutoff: " . date('Y-m-d', $cutoffDate) . ")");
        
        // Get reports to delete (older than retention period, all domains)
        $reportsStmt = $this->db->prepare("
            SELECT id, external_id, org, begin_time
            FROM dmarc_reports 
            WHERE UNIX_TIMESTAMP(begin_time) < ?
            ORDER BY begin_time ASC
        ");
        $reportsStmt->bind_param("i", $cutoffDate);
        $reportsStmt->execute();
        $reportsResult = $reportsStmt->get_result();
        
        $reportsToDelete = [];
        while ($row = $reportsResult->fetch_assoc()) {
            $reportsToDelete[] = $row;
        }
        $reportsStmt->close();
        
        if (empty($reportsToDelete)) {
            $this->log("No old reports found");
            $this->log("Database cleanup completed. Total reports deleted: 0");
            return;
        }
        
        $deletedCount = 0;
        foreach ($reportsToDelete as $report) {
            if ($this->deleteReport($report['id'])) {
                $deletedCount++;
                $this->log("Deleted report: " . $report['external_id'] . " from " . $report['org'] . 
                          " (date: " . date('Y-m-d', strtotime($report['begin_time'])) . ")");
            }
        }
        
        $this->log("Database cleanup completed. Total reports deleted: $deletedCount");
    }
    
    /**
     * Delete a report and its associated records
     * (restored verbatim from the pre-conversion codebase - the Phase 2
     * rewrite of cleanDatabaseReports() dropped this helper while keeping
     * its call site, which fatals as soon as any report ages out)
     */
    private function deleteReport($reportId) {
        $this->db->begin_transaction();
        
        try {
            // Delete report records first
            $recordsStmt = $this->db->prepare("DELETE FROM dmarc_rptrecords WHERE report_id = ?");
            $recordsStmt->bind_param("i", $reportId);
            $recordsStmt->execute();
            $recordsStmt->close();
            
            // Delete the report
            $reportStmt = $this->db->prepare("DELETE FROM dmarc_reports WHERE id = ?");
            $reportStmt->bind_param("i", $reportId);
            $reportStmt->execute();
            $reportStmt->close();
            
            $this->db->commit();
            return true;
            
        } catch (Exception $e) {
            $this->db->rollback();
            $this->logError("Failed to delete report ID $reportId: " . $e->getMessage());
            return false;
        }
    }
    
    /**
     * Apply the same retention setting to the TLS-RPT and forensic
     * report tables. TLS-RPT reports age by begin_time (like aggregate
     * reports); forensic reports age by loaded_time (they carry no
     * report window). Policy rows cascade from tlsrpt_reports.
     */
    private function cleanNewReportTables() {
        $retentionDays = (int)($this->cleanerConfig['report_retention_days'] ?? 0);
        if ($retentionDays <= 0) {
            $this->log("Database retention disabled (report_retention_days=0) — keeping all TLS-RPT and forensic history");
            return;
        }

        $cutoffDate = time() - ($retentionDays * 24 * 60 * 60);
        $cutoff = date('Y-m-d H:i:s', $cutoffDate);
        
        $stmt = $this->db->prepare("DELETE FROM tlsrpt_reports WHERE begin_time < ?");
        $stmt->bind_param("s", $cutoff);
        $stmt->execute();
        $tlsDeleted = $stmt->affected_rows;
        $stmt->close();
        $this->log("TLS-RPT retention: deleted $tlsDeleted report(s) older than $retentionDays days");
        
        $stmt = $this->db->prepare("DELETE FROM forensic_reports WHERE loaded_time < ?");
        $stmt->bind_param("s", $cutoff);
        $stmt->execute();
        $forensicDeleted = $stmt->affected_rows;
        $stmt->close();
        $this->log("Forensic retention: deleted $forensicDeleted report(s) older than $retentionDays days");
    }
    
    /**
     * Effective failed-folder retention in days: the split setting
     * (mailbox_failed_retention_days) when positive, otherwise the
     * processed-mail retention — so installs that never set the split
     * keep their previous behavior exactly.
     */
    private function failedRetentionDays() {
        $failed = (int)($this->cleanerConfig['mailboxes']['failed_days_old'] ?? 0);
        if ($failed > 0) {
            return $failed;
        }
        return (int)($this->cleanerConfig['mailboxes']['days_old'] ?? 14);
    }

    /**
     * Clean mailboxes based on the mailbox_retention_days setting
     * ($cleaner['mailboxes']['days_old']): SEEN messages older than the
     * retention are deleted; the failed folder follows
     * cleaner_mailbox_failed ('none' = never cleaned). The mailbox
     * half follows the active ingestion source: IMAP mailboxes are
     * cleaned over IMAP; a Microsoft 365 source is cleaned through
     * Graph with the same rules (cleanMicrosoftMailbox()).
     */
    private function cleanMailboxes() {
        $db_settings = dmarc_load_db_settings($this->db);
        $source = (string)(dmarc_resolve_key('ingestion_source', $db_settings) ?? 'imap');
        if ($source === 'microsoft') {
            $this->cleanMicrosoftMailbox($db_settings);
            return;
        }
        if ($source === 'gmail') {
            $this->cleanGmailMailbox($db_settings);
            return;
        }
        $this->cleanImapMailboxes();
    }

    private function cleanImapMailboxes() {
        $this->log("Starting mailbox cleanup...");
        
        if (empty($this->mailboxConfig)) {
            $this->log("No mailbox configuration found, skipping mailbox cleanup");
            return;
        }
        
        try {
            $connection = $this->connectImap();
            $this->cleanInboxFolders($connection);
            imap_close($connection);
            
        } catch (Exception $e) {
            $this->logError("Error during mailbox cleanup: " . $e->getMessage());
        }
    }
    

    /**
     * Microsoft 365 mailbox cleanup: the Graph counterpart of the IMAP
     * cleaner — messages older than mailbox_retention_days are
     * permanently deleted from the filing subfolders under the Inbox
     * and from Deleted Items (by age), and from the Inbox itself
     * (read messages only, never unread) when a mark_seen filing
     * action leaves mail there; the failed folder follows
     * cleaner_mailbox_failed ('none' = never cleaned).
     */
    private function cleanMicrosoftMailbox(array $db_settings) {
        $this->log("Starting Microsoft 365 mailbox cleanup...");
        $tenant = (string)(dmarc_resolve_key('ms_tenant_id', $db_settings) ?? '');
        $client_id = (string)(dmarc_resolve_key('ms_client_id', $db_settings) ?? '');
        $client_secret = (string)(dmarc_resolve_key('ms_client_secret', $db_settings) ?? '');
        if ($tenant === '' || $client_id === '' || $client_secret === '') {
            $this->logError("Microsoft 365 cleanup: tenant ID, client ID and client secret are not all configured in Settings, skipping");
            return;
        }
        $store = dmarc_ms_token_store_mysqli($this->db);
        $tokens = $store['load']();
        if (empty($tokens['refresh_token'])) {
            $this->logError("Microsoft 365 cleanup: no mailbox is connected, skipping");
            return;
        }
        $mailbox_address = (string)(dmarc_resolve_key('ms_mailbox_address', $db_settings) ?? '');
        $client = new DmarcGraphClient($tenant, $client_id, $client_secret, $store, $mailbox_address);

        $days_old = $this->cleanerConfig['mailboxes']['days_old'] ?? 14;
        $cutoff = gmdate('Y-m-d\TH:i:s\Z', time() - ($days_old * 24 * 60 * 60));
        $failed_cutoff = gmdate('Y-m-d\TH:i:s\Z', time() - ($this->failedRetentionDays() * 24 * 60 * 60));

        try {
            $client->access_token(); // fail fast on an expired/revoked grant

            // Inbox itself: only when a filing action leaves mail
            // in it (mark_seen). With move_to filing nothing
            // accumulates there — and unlike the dedicated IMAP
            // report mailbox, the connected Microsoft mailbox may be
            // a user's own, so its old read mail is left alone.
            $done_action = (string)(dmarc_resolve_key('fetcher_when_done', $db_settings) ?? 'move_to:processed');
            $failed_action = (string)(dmarc_resolve_key('fetcher_when_failed', $db_settings) ?? 'move_to:failed');
            if ($done_action === 'mark_seen' || $failed_action === 'mark_seen') {
                $this->cleanMicrosoftFolder($client, 'inbox', 'Inbox', $cutoff, true);
            }

            // Filing subfolders, derived from the filing actions.
            if (strpos($done_action, 'move_to:') === 0) {
                $name = trim(substr($done_action, 8));
                $folder_id = $client->find_child_folder_id('inbox', $name);
                if ($folder_id !== null) {
                    $this->cleanMicrosoftFolder($client, $folder_id, 'Inbox/' . $name, $cutoff, true);
                }
            }
            if (strpos($failed_action, 'move_to:') === 0) {
                $failed_mode = $this->cleanerConfig['mailboxes']['failed'] ?? 'none';
                if ($failed_mode === 'none') {
                    $this->log("Skipping failed folder cleanup (configured as 'none')");
                } else {
                    $name = trim(substr($failed_action, 8));
                    $folder_id = $client->find_child_folder_id('inbox', $name);
                    if ($folder_id !== null) {
                        $this->cleanMicrosoftFolder($client, $folder_id, 'Inbox/' . $name, $failed_cutoff, $failed_mode === 'seen');
                    }
                }
            }

            // Deleted Items last: purged by age, read state is
            // meaningless in the trash.
            $this->cleanMicrosoftFolder($client, 'deleteditems', 'Deleted Items', $cutoff, false);
        } catch (Exception $e) {
            $this->logError("Error during Microsoft 365 mailbox cleanup: " . $e->getMessage());
        }
    }

    /**
     * Permanently delete every message in a Microsoft folder older
     * than the cutoff. Deleting shifts the result set, so each pass
     * re-reads the first page of remaining matches; capped at 50
     * pages (5,000 messages) per folder per run.
     */
    private function cleanMicrosoftFolder($client, $folder_ref, $label, $cutoff, $seen_only) {
        $deleted = 0;
        for ($page = 0; $page < 50; $page++) {
            $messages = $client->list_old_messages($folder_ref, $cutoff, $seen_only, 100);
            if (empty($messages)) {
                break;
            }
            foreach ($messages as $message) {
                $client->permanent_delete_message($message['id']);
                $deleted++;
            }
            if (count($messages) < 100) {
                break;
            }
        }
        $this->log("Deleted $deleted old messages from Microsoft folder: $label");
    }


    /**
     * Gmail mailbox cleanup (Phase 3.38): the Gmail counterpart of the
     * IMAP/Graph cleaners — messages older than mailbox_retention_days
     * are moved to Gmail's trash from the filing labels, and from the
     * Inbox itself (read messages only) when a mark_seen filing action
     * leaves mail there; the failed label follows
     * cleaner_mailbox_failed. gmail.modify grants no permanent delete,
     * so the trash is the end of the line here — Google empties it
     * automatically after 30 days.
     */
    private function cleanGmailMailbox(array $db_settings) {
        $this->log("Starting Gmail mailbox cleanup...");
        $client_id = (string)(dmarc_resolve_key('google_client_id', $db_settings) ?? '');
        $client_secret = (string)(dmarc_resolve_key('google_client_secret', $db_settings) ?? '');
        if ($client_id === '' || $client_secret === '') {
            $this->logError("Gmail cleanup: client ID and client secret are not both configured in Settings, skipping");
            return;
        }
        $store = dmarc_google_token_store_mysqli($this->db);
        $tokens = $store['load']();
        if (empty($tokens['refresh_token'])) {
            $this->logError("Gmail cleanup: no mailbox is connected, skipping");
            return;
        }
        $client = new DmarcGmailClient($client_id, $client_secret, $store);

        $days_old = $this->cleanerConfig['mailboxes']['days_old'] ?? 14;
        $cutoff = gmdate('Y/m/d', time() - ($days_old * 24 * 60 * 60));
        $failed_cutoff = gmdate('Y/m/d', time() - ($this->failedRetentionDays() * 24 * 60 * 60));

        try {
            $client->access_token(); // fail fast on an expired/revoked grant

            $done_action = (string)(dmarc_resolve_key('fetcher_when_done', $db_settings) ?? 'move_to:processed');
            $failed_action = (string)(dmarc_resolve_key('fetcher_when_failed', $db_settings) ?? 'move_to:failed');
            if ($done_action === 'mark_seen' || $failed_action === 'mark_seen') {
                $this->cleanGmailLabel($client, 'INBOX', 'Inbox', $cutoff, true);
            }

            // Filing labels, derived from the filing actions.
            if (strpos($done_action, 'move_to:') === 0) {
                $name = DmarcGmailClient::LABEL_PREFIX . trim(substr($done_action, 8));
                $label_id = $client->find_label_id($name);
                if ($label_id !== null) {
                    $this->cleanGmailLabel($client, $label_id, $name, $cutoff, true);
                }
            }
            if (strpos($failed_action, 'move_to:') === 0) {
                $failed_mode = $this->cleanerConfig['mailboxes']['failed'] ?? 'none';
                if ($failed_mode === 'none') {
                    $this->log("Skipping failed label cleanup (configured as 'none')");
                } else {
                    $name = DmarcGmailClient::LABEL_PREFIX . trim(substr($failed_action, 8));
                    $label_id = $client->find_label_id($name);
                    if ($label_id !== null) {
                        $this->cleanGmailLabel($client, $label_id, $name, $failed_cutoff, $failed_mode === 'seen');
                    }
                }
            }

            $this->log("Gmail trash is emptied by Google after 30 days; no trash sweep needed");
        } catch (Exception $e) {
            $this->logError("Error during Gmail mailbox cleanup: " . $e->getMessage());
        }
    }

    /**
     * Trash every message carrying a Gmail label that was received
     * before the cutoff date. Trashing shifts the result set, so each
     * pass re-reads the first page of remaining matches; capped at 50
     * pages (5,000 messages) per label per run.
     */
    private function cleanGmailLabel($client, $label_id, $label, $cutoff, $seen_only) {
        $trashed = 0;
        for ($page = 0; $page < 50; $page++) {
            $ids = $client->list_old_messages($label_id, $cutoff, $seen_only, 100);
            if (empty($ids)) {
                break;
            }
            foreach ($ids as $id) {
                $client->trash_message($id);
                $trashed++;
            }
            if (count($ids) < 100) {
                break;
            }
        }
        $this->log("Moved $trashed old messages to trash from Gmail label: $label");
    }

    /**
     * Connect to IMAP server
     */
    private function connectImap() {
        $config = $this->mailboxConfig;
        $port = ($config['encryption'] === 'ssl') ? 993 : 143;
        
        $server = '{' . $config['host'] . ':' . $port . '/imap';
        
        if ($config['encryption'] === 'ssl') {
            $server .= '/ssl';
        } elseif ($config['encryption'] === 'starttls') {
            $server .= '/tls';
        }
        
        if ($config['novalidate-cert'] ?? false) {
            $server .= '/novalidate-cert';
        }
        
        $server .= '}' . ($config['mailbox'] ?? 'INBOX');
        
        $connection = imap_open($server, $config['username'], $config['password']);
        
        if (!$connection) {
            throw new Exception("Failed to connect to IMAP server: " . imap_last_error());
        }
        
        return $connection;
    }
    
    /**
     * Clean INBOX and its subfolders
     */
    private function cleanInboxFolders($connection) {
        $mailboxInfo = imap_check($connection);
        $currentMailbox = $mailboxInfo->Mailbox;
        $serverPart = substr($currentMailbox, 0, strrpos($currentMailbox, '}') + 1);
        
        // Get list of all mailboxes
        $mailboxes = imap_listmailbox($connection, $serverPart, '*');
        
        if (!$mailboxes) {
            $this->log("No mailboxes found to clean");
            return;
        }
        
        foreach ($mailboxes as $mailbox) {
            $folderName = str_replace($serverPart, '', $mailbox);
            $this->cleanMailboxFolder($connection, $folderName, $serverPart);
        }
    }
    
    /**
     * Clean specific mailbox folder
     */
    private function cleanMailboxFolder($connection, $folderName, $serverPart) {
        $this->log("Cleaning mailbox folder: $folderName");
        
        // Switch to the folder
        if (!imap_reopen($connection, $serverPart . $folderName)) {
            $this->logError("Failed to open folder: $folderName");
            return;
        }
        
        // Determine folder type first: the failed folder follows its
        // own retention split (mailbox_failed_retention_days, falling
        // back to the processed-mail retention when unset).
        $isSubfolder = (strpos($folderName, 'INBOX') === 0 && $folderName !== 'INBOX');
        $folderType = $isSubfolder ? $this->getFolderType($folderName) : 'inbox';
        $daysOld = ($folderType === 'failed')
            ? $this->failedRetentionDays()
            : ($this->cleanerConfig['mailboxes']['days_old'] ?? 14);

        $cutoffDate = date('d-M-Y', time() - ($daysOld * 24 * 60 * 60));

        // Search for old messages
        $searchCriteria = "BEFORE \"$cutoffDate\"";

        // Appropriate search criteria per folder type
        if ($isSubfolder) {
            // This is a subfolder (processed/failed messages)
            
            if ($folderType === 'done') {
                $searchCriteria .= ' SEEN'; // Only delete seen messages from done folder
            } elseif ($folderType === 'failed') {
                // For failed folder, use 'none' setting (don't delete by default)
                $failedAction = $this->cleanerConfig['mailboxes']['failed'] ?? 'none';
                if ($failedAction === 'none') {
                    $this->log("Skipping failed folder cleanup (configured as 'none')");
                    return;
                } elseif ($failedAction === 'seen') {
                    $searchCriteria .= ' SEEN';
                }
                // 'any' means delete all old messages (no additional criteria)
            }
        } else {
            // Main INBOX - never delete unseen messages
            $searchCriteria .= ' SEEN';
        }
        
        $oldMessages = imap_search($connection, $searchCriteria);
        
        if (!$oldMessages) {
            $this->log("No old messages found in folder: $folderName");
            return;
        }
        
        // Delete all old messages (no limits)
        $deletedCount = 0;
        foreach ($oldMessages as $messageNum) {
            if (imap_delete($connection, $messageNum)) {
                $deletedCount++;
            }
        }
        
        // Expunge deleted messages
        imap_expunge($connection);
        
        $this->log("Deleted $deletedCount old messages from folder: $folderName");
    }
    
    /**
     * Determine folder type based on name
     */
    private function getFolderType($folderName) {
        $folderName = strtolower($folderName);
        
        if (strpos($folderName, 'failed') !== false) {
            return 'failed';
        } elseif (strpos($folderName, 'done') !== false || 
                  strpos($folderName, 'processed') !== false || 
                  strpos($folderName, 'mark_seen') !== false) {
            return 'done';
        }
        
        return 'unknown';
    }
    
    /**
     * Log message with timestamp
     */
    private function log($message) {
        $logMessage = "[" . date('Y-m-d H:i:s') . "] [DMARC Cleaner] $message";
        
        if ($this->debug) {
            echo "$logMessage\n";
        }
        
        // Log to dedicated file if configured, otherwise use error_log
        if ($this->logFile) {
            file_put_contents($this->logFile, "$logMessage\n", FILE_APPEND | LOCK_EX);
        } else {
            error_log("[DMARC Cleaner] $message");
        }
    }
    
    /**
     * Log error message
     */
    private function logError($message) {
        $logMessage = "[ERROR " . date('Y-m-d H:i:s') . "] [DMARC Cleaner] $message";
        
        echo "$logMessage\n";
        
        // Log to dedicated file if configured, otherwise use error_log
        if ($this->logFile) {
            file_put_contents($this->logFile, "$logMessage\n", FILE_APPEND | LOCK_EX);
        } else {
            error_log("[DMARC Cleaner ERROR] $message");
        }
    }
}

// Parse command line arguments
$reportsOnly = false;
$mailboxOnly = false;

for ($i = 1; $i < $argc; $i++) {
    if ($argv[$i] === '--reports-only') {
        $reportsOnly = true;
    } elseif ($argv[$i] === '--mailbox-only') {
        $mailboxOnly = true;
    }
}

// Run the cleaner
try {
    $cleaner = new DmarcReportCleaner($reportsOnly, $mailboxOnly);
    $cleaner->run();
} catch (Exception $e) {
    echo "Fatal error: " . $e->getMessage() . "\n";
    exit(1);
}
