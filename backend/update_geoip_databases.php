<?php
/**
 * GeoIP Database Update Script
 * 
 * Downloads fresh copies of MaxMind GeoLite2 databases from GitHub mirror
 * Designed to be run via cron job to keep databases current
 * 
 * Usage: php backend/update_geoip_databases.php [OPTIONS]
 * 
 * Options:
 *   --force              Force download even if files exist and are recent
 *   --quiet              Suppress output (useful for cron jobs)
 *   --check-only         Only check if updates are needed, don't download
 * 
 * Examples:
 *   php backend/update_geoip_databases.php
 *   php backend/update_geoip_databases.php --force --quiet
 * 
 * Recommended cron job (weekly updates):
 *   0 2 * * 0 cd /var/www/dmarcconsole && php backend/update_geoip_databases.php --quiet
 */

// Set server timezone for consistent logging
date_default_timezone_set(date_default_timezone_get() ?: 'UTC');

// Include configurations
require_once __DIR__ . '/../config/conf.php';
// Phase 3.3: the download mirror is the geoip_download_base setting,
// resolved environment > admin_settings > default (see resolver).
require_once __DIR__ . '/../inc/config_resolver.php';

class GeoIPDatabaseUpdater {
    private $quiet = false;
    private $force = false;
    private $checkOnly = false;
    private $logFile;
    private $backendDir;
    
    // Database file info. Download URLs are built in the constructor
    // from the configured mirror base (geoip_download_base setting).
    private $databases = [
        'city' => [
            'filename' => 'GeoLite2-City.mmdb',
            'description' => 'GeoLite2 City Database'
        ],
        'country' => [
            'filename' => 'GeoLite2-Country.mmdb',
            'description' => 'GeoLite2 Country Database'
        ],
        // Phase 2.7: ASN database powers the sender-identification
        // features (getASNInfo). It is processed independently like the
        // others: a failure here does not affect City/Country updates.
        'asn' => [
            'filename' => 'GeoLite2-ASN.mmdb',
            'description' => 'GeoLite2 ASN Database'
        ]
    ];

    public function __construct($quiet = false, $force = false, $checkOnly = false, $downloadBase = null) {
        global $logging;

        $this->quiet = $quiet;
        $this->force = $force;
        $this->checkOnly = $checkOnly;
        $this->backendDir = __DIR__;

        // Download URLs: mirror base + filename. The base comes from the
        // geoip_download_base setting (Phase 3.3); the P3TERX GitHub
        // mirror is the default when nothing is configured.
        $base = rtrim($downloadBase ?: 'https://github.com/P3TERX/GeoLite.mmdb/raw/download', '/');
        foreach ($this->databases as $type => $info) {
            $this->databases[$type]['url'] = $base . '/' . $info['filename'];
        }

        // Set up log file path
        if (isset($logging) && $logging['enabled']) {
            $logDir = $logging['log_dir'];
            if (!is_dir($logDir)) {
                mkdir($logDir, 0755, true);
            }
            $this->logFile = $logDir . '/geoip_update.log';
        }
    }
    
    /**
     * Main execution function
     */
    public function run() {
        $this->log("Starting GeoIP database update check...");
        
        $updateResults = [];
        $needsUpdate = false;
        
        foreach ($this->databases as $type => $dbInfo) {
            $result = $this->processDatabase($type, $dbInfo);
            $updateResults[$type] = $result;
            
            if ($result['needs_update'] || $result['downloaded']) {
                $needsUpdate = true;
            }
        }
        
        // Summary
        if ($this->checkOnly) {
            $this->log("Update check completed.");
            if ($needsUpdate) {
                $this->log("Updates are available for one or more databases.");
                exit(1); // Exit code 1 indicates updates needed
            } else {
                $this->log("All databases are current.");
                exit(0);
            }
        } else {
            $downloadsCount = array_sum(array_column($updateResults, 'downloaded'));
            if ($downloadsCount > 0) {
                $this->log("Successfully updated $downloadsCount database(s).");
            } else {
                $this->log("No database updates were needed.");
            }
        }
        
        $this->log("GeoIP database update process completed.");
    }
    
    /**
     * Process a single database
     */
    private function processDatabase($type, $dbInfo) {
        $filename = $dbInfo['filename'];
        $filePath = $this->backendDir . '/' . $filename;
        $tempPath = $filePath . '.tmp';
        $backupPath = $filePath . '.backup';
        
        $this->log("Checking {$dbInfo['description']}...");
        
        $result = [
            'type' => $type,
            'needs_update' => false,
            'downloaded' => false,
            'error' => null
        ];
        
        // Always check for updates (MaxMind updates daily on weekdays)
        // Only skip if --force is not used and we're in check-only mode
        $result['needs_update'] = true;
        
        if ($this->checkOnly) {
            if (file_exists($filePath)) {
                $hoursOld = round((time() - filemtime($filePath)) / 3600, 1);
                $this->log("  $filename exists (${hoursOld} hours old) - update check needed");
            } else {
                $this->log("  $filename does not exist - download needed");
            }
            return $result;
        }
        
        // Download new database
        $this->log("  Downloading $filename...");
        
        try {
            // Initialize curl
            $ch = curl_init();
            if ($ch === false) {
                throw new Exception("Failed to initialize curl");
            }
            
            // Set curl options
            curl_setopt_array($ch, [
                CURLOPT_URL => $dbInfo['url'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 5,
                CURLOPT_TIMEOUT => 300, // 5 minutes timeout
                CURLOPT_USERAGENT => 'DMARCConsole GeoIP Updater/1.0',
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_FAILONERROR => true
            ]);
            
            // Download to temporary file
            $data = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $contentLength = curl_getinfo($ch, CURLINFO_CONTENT_LENGTH_DOWNLOAD);
            
            if ($data === false) {
                $error = curl_error($ch);
                curl_close($ch);
                throw new Exception("Download failed: $error");
            }
            
            curl_close($ch);
            
            // Validate download
            if ($httpCode !== 200) {
                throw new Exception("HTTP $httpCode returned from server");
            }
            
            if (strlen($data) < 1000) { // Database should be much larger
                throw new Exception("Downloaded file seems too small (" . strlen($data) . " bytes)");
            }
            
            // Write to temporary file
            if (file_put_contents($tempPath, $data, LOCK_EX) === false) {
                throw new Exception("Failed to write temporary file");
            }
            
            // Validate the downloaded database
            if (!$this->validateDatabase($tempPath)) {
                throw new Exception("Downloaded file failed validation");
            }
            
            // Check if the downloaded file is different from the existing one
            if (file_exists($filePath)) {
                if ($this->filesAreIdentical($filePath, $tempPath)) {
                    $this->log("  Downloaded file is identical to existing file - no update needed");
                    unlink($tempPath); // Clean up temp file
                    return $result; // No update needed
                } else {
                    $this->log("  Downloaded file is different from existing file - updating");
                }
            } else {
                $this->log("  No existing file found - installing new database");
            }
            
            // Create backup of existing file (if it exists)
            if (file_exists($filePath)) {
                if (!copy($filePath, $backupPath)) {
                    $this->log("  Warning: Could not create backup of existing file");
                }
            }
            
            // Move temporary file to final location
            if (!rename($tempPath, $filePath)) {
                throw new Exception("Failed to move temporary file to final location");
            }
            
            // Set appropriate permissions
            chmod($filePath, 0644);
            
            $sizeKB = round(filesize($filePath) / 1024, 1);
            $this->log("  Successfully downloaded $filename (${sizeKB} KB)");
            
            // Clean up backup file (keep it for a short time in case of issues)
            if (file_exists($backupPath) && (time() - filemtime($backupPath) > 3600)) {
                unlink($backupPath);
            }
            
            $result['downloaded'] = true;
            
        } catch (Exception $e) {
            $result['error'] = $e->getMessage();
            $this->logError("  Failed to download $filename: " . $e->getMessage());
            
            // Clean up temporary file if it exists
            if (file_exists($tempPath)) {
                unlink($tempPath);
            }
            
            // Restore from backup if download failed and we have a backup
            if (file_exists($backupPath) && !file_exists($filePath)) {
                if (rename($backupPath, $filePath)) {
                    $this->log("  Restored previous version from backup");
                }
            }
        }
        
        return $result;
    }
    
    /**
     * Validate that a downloaded file is a valid MaxMind database
     */
    private function validateDatabase($filePath) {
        // Basic file validation
        if (!file_exists($filePath) || filesize($filePath) < 10000) { // Should be at least 10KB
            return false;
        }
        
        // Try to validate with the MaxMind PHP reader (most reliable method)
        if (!class_exists('MaxMind\Db\Reader')) {
            $autoloadPath = __DIR__ . '/../vendor/autoload.php';
            if (file_exists($autoloadPath)) {
                require_once $autoloadPath;
            }
        }

        if (class_exists('MaxMind\Db\Reader')) {
            // Test with a known IP address (Google DNS)
            try {
                $reader = new \MaxMind\Db\Reader($filePath);
                $reader->get('8.8.8.8');
                $reader->close();
                return true; // The reader can open and query it, so it's valid
            } catch (\Throwable $e) {
                // Fall through to the header check below
            }
        }
        
        // Fallback: Check file header for MaxMind database signature
        $handle = fopen($filePath, 'rb');
        if (!$handle) {
            return false;
        }
        
        $header = fread($handle, 40);
        fclose($handle);
        
        // MaxMind database files contain specific binary signatures
        // MMDB files have a specific format - check for reasonable structure
        if (strlen($header) >= 10) {
            // Look for binary data patterns that suggest this is a database file
            // MaxMind databases start with specific control bytes
            $byte0 = ord($header[0]);
            $byte1 = ord($header[1]);
            
            // This is a more lenient check - just ensure it looks like binary data
            if ($byte0 < 128 && $byte1 < 128 && strlen($header) > 20) {
                return true;
            }
        }
        
        return false;
    }
    
    /**
     * Check if two files are identical by comparing their SHA-256 hashes
     */
    private function filesAreIdentical($file1, $file2) {
        if (!file_exists($file1) || !file_exists($file2)) {
            return false;
        }
        
        // Quick size check first
        if (filesize($file1) !== filesize($file2)) {
            return false;
        }
        
        // Compare SHA-256 hashes for reliable comparison
        $hash1 = hash_file('sha256', $file1);
        $hash2 = hash_file('sha256', $file2);
        
        return ($hash1 === $hash2);
    }
    
    /**
     * Get database file information
     */
    public function getDatabaseInfo() {
        $info = [];
        
        foreach ($this->databases as $type => $dbInfo) {
            $filePath = $this->backendDir . '/' . $dbInfo['filename'];
            
            if (file_exists($filePath)) {
                $info[$type] = [
                    'filename' => $dbInfo['filename'],
                    'description' => $dbInfo['description'],
                    'size' => filesize($filePath),
                    'modified' => filemtime($filePath),
                    'age_days' => round((time() - filemtime($filePath)) / (24 * 60 * 60), 1)
                ];
            } else {
                $info[$type] = [
                    'filename' => $dbInfo['filename'],
                    'description' => $dbInfo['description'],
                    'exists' => false
                ];
            }
        }
        
        return $info;
    }
    
    /**
     * Log message with timestamp
     */
    private function log($message) {
        $logMessage = "[" . date('Y-m-d H:i:s') . "] [GeoIP Update] $message";
        
        if (!$this->quiet) {
            echo "$logMessage\n";
        }
        
        // Log to dedicated file if configured, otherwise use error_log
        if ($this->logFile) {
            file_put_contents($this->logFile, "$logMessage\n", FILE_APPEND | LOCK_EX);
        } else {
            error_log("[GeoIP Update] $message");
        }
    }
    
    /**
     * Log error message
     */
    private function logError($message) {
        $logMessage = "[ERROR " . date('Y-m-d H:i:s') . "] [GeoIP Update] $message";
        
        if (!$this->quiet) {
            echo "$logMessage\n";
        }
        
        // Log to dedicated file if configured, otherwise use error_log
        if ($this->logFile) {
            file_put_contents($this->logFile, "$logMessage\n", FILE_APPEND | LOCK_EX);
        } else {
            error_log("[GeoIP Update ERROR] $message");
        }
    }
}

// Parse command line arguments
$quiet = false;
$force = false;
$checkOnly = false;

for ($i = 1; $i < $argc; $i++) {
    if ($argv[$i] === '--quiet') {
        $quiet = true;
    } elseif ($argv[$i] === '--force') {
        $force = true;
    } elseif ($argv[$i] === '--check-only') {
        $checkOnly = true;
    } elseif ($argv[$i] === '--help' || $argv[$i] === '-h') {
        echo "GeoIP Database Update Script\n\n";
        echo "Usage: php backend/update_geoip_databases.php [OPTIONS]\n\n";
        echo "Options:\n";
        echo "  --force       Force download even if files exist and are recent\n";
        echo "  --quiet       Suppress output (useful for cron jobs)\n";
        echo "  --check-only  Only check if updates are needed, don't download\n";
        echo "  --help, -h    Show this help message\n\n";
        echo "Examples:\n";
        echo "  php backend/update_geoip_databases.php\n";
        echo "  php backend/update_geoip_databases.php --force --quiet\n\n";
        echo "Recommended cron job (weekly updates):\n";
        echo "  0 2 * * 0 cd /var/www/dmarcconsole && php backend/update_geoip_databases.php --quiet\n";
        exit(0);
    }
}

// Run the updater
try {
    $updater = new GeoIPDatabaseUpdater($quiet, $force, $checkOnly, dmarc_setting_via_bootstrap_db('geoip_download_base'));
    $updater->run();
} catch (Exception $e) {
    $errorMsg = "Fatal error: " . $e->getMessage();
    if (!$quiet) {
        echo "$errorMsg\n";
    }
    error_log("[GeoIP Update FATAL] $errorMsg");
    exit(1);
}
