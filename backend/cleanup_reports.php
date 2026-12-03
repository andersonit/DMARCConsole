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
     * Clean mailboxes based on the mailbox_retention_days setting
     * ($cleaner['mailboxes']['days_old']): SEEN messages older than the
     * retention are deleted; the failed folder follows
     * cleaner_mailbox_failed ('none' = never cleaned).
     */
    private function cleanMailboxes() {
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
        
        $daysOld = $this->cleanerConfig['mailboxes']['days_old'] ?? 14;
        
        $cutoffDate = date('d-M-Y', time() - ($daysOld * 24 * 60 * 60));
        
        // Search for old messages
        $searchCriteria = "BEFORE \"$cutoffDate\"";
        
        // Determine folder type and appropriate search criteria
        if (strpos($folderName, 'INBOX') === 0 && $folderName !== 'INBOX') {
            // This is a subfolder (processed/failed messages)
            $folderType = $this->getFolderType($folderName);
            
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
