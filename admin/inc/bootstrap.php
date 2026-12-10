<?php
/**
 * Admin Bootstrap
 * Initialize admin panel environment
 */

// Start session if not already started
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Include the admin panel configuration (instance-specific, gitignored)
require_once __DIR__ . '/config.php';

// Load Composer autoloader for PHPMailer and other dependencies
$autoloadPath = __DIR__ . '/../../vendor/autoload.php';
if (file_exists($autoloadPath)) {
    require_once $autoloadPath;
} else {
    error_log('Composer autoloader not found at ' . $autoloadPath);
}

// Make PHPMailer classes available
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as PHPMailerException;

// Create database connection (same as main bootstrap)
try {
    $conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, DB_PORT);
    if ($conn->connect_error) {
        throw new Exception("Database connection failed: " . $conn->connect_error);
    }
    $conn->set_charset("utf8mb4");
} catch (Exception $e) {
    error_log("Admin panel database connection error: " . $e->getMessage());
    die("Database connection failed. Please check your configuration.");
}

// Create PDO connection for new features
try {
    $dsn = "mysql:host=" . DB_HOST . ";port=" . DB_PORT . ";dbname=" . DB_NAME . ";charset=utf8mb4";
    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false
    ]);
} catch (PDOException $e) {
    error_log("Admin panel PDO connection error: " . $e->getMessage());
    // Don't die here, fall back to mysqli
}

// Instance configuration (Phase 3.3): the APP_*/SMTP_* constants are no
// longer hardcoded in admin/inc/config.php — they are resolved here from
// admin_settings (precedence: environment > database > default) now that
// the database connections exist.
require_once __DIR__ . '/../../inc/config_resolver.php';
dmarc_define_instance_constants($pdo ?? $conn);

// Include admin-specific files
require_once __DIR__ . '/admin_auth.php';
require_once __DIR__ . '/admin_functions.php';
require_once __DIR__ . '/mfa_functions.php';

// CSRF token field helper (uses function from admin_auth.php)
function csrfTokenField() {
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(generateCSRFToken()) . '">';
}

// Alert message handling
function setAdminAlert($message, $type = 'info') {
    $_SESSION['admin_alert'] = [
        'message' => $message,
        'type' => $type
    ];
}

function getAdminAlert() {
    if (isset($_SESSION['admin_alert'])) {
        $alert = $_SESSION['admin_alert'];
        unset($_SESSION['admin_alert']);
        return $alert;
    }
    return null;
}

function renderAdminAlert() {
    $alert = getAdminAlert();
    if ($alert) {
        $typeClass = [
            'success' => 'alert-success',
            'error' => 'alert-danger',
            'warning' => 'alert-warning',
            'info' => 'alert-info'
        ][$alert['type']] ?? 'alert-info';
        
        return '<div class="alert ' . $typeClass . ' alert-dismissible fade show alert-auto-dismiss" role="alert">' .
               htmlspecialchars($alert['message']) .
               '<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>' .
               '</div>';
    }
    return '';
}

// Admin breadcrumb helper
function renderBreadcrumb($items) {
    if (empty($items)) {
        return '';
    }
    
    $html = '<nav aria-label="breadcrumb"><ol class="breadcrumb">';
    
    foreach ($items as $item) {
        if (isset($item['url'])) {
            $html .= '<li class="breadcrumb-item"><a href="' . htmlspecialchars($item['url']) . '">' . htmlspecialchars($item['title']) . '</a></li>';
        } else {
            $html .= '<li class="breadcrumb-item active" aria-current="page">' . htmlspecialchars($item['title']) . '</li>';
        }
    }
    
    $html .= '</ol></nav>';
    
    return $html;
}

// Format bytes for display
function formatBytes($bytes, $precision = 2) {
    $units = array("B", "KB", "MB", "GB", "TB");
    
    for ($i = 0; $bytes >= 1024 && $i < count($units) - 1; $i++) {
        $bytes /= 1024;
    }
    
    return round($bytes, $precision) . " " . $units[$i];
}

// Format number with commas
function formatNumber($number) {
    return number_format($number);
}

// Truncate text with ellipsis
function truncateText($text, $length = 50, $suffix = '...') {
    if (strlen($text) <= $length) {
        return $text;
    }
    
    return substr($text, 0, $length - strlen($suffix)) . $suffix;
}

// Get admin menu items based on permissions
function getAdminMenuItems() {
    $admin = getCurrentAdmin();
    if (!$admin) {
        return [];
    }
    
    $menu = [
        [
            'title' => 'Dashboard',
            'url' => '/',
            'icon' => 'bi-speedometer2',
            'permission' => null
        ],
        [
            'title' => 'Domains',
            'url' => '/domains/',
            'icon' => 'bi-globe',
            'permission' => 'manage_domains'
        ],
        [
            'title' => 'Recipients',
            'url' => '/recipients/',
            'icon' => 'bi-envelope',
            'permission' => 'manage_recipients'
        ],
        [
            'title' => 'Reports',
            'url' => '/reports/',
            'icon' => 'bi-graph-up',
            'permission' => 'view_reports',
            'submenu' => [
                ['title' => 'DMARC Reports', 'url' => '/reports/'],
                ['title' => 'TLS Reports', 'url' => '/reports/tls.php'],
                ['title' => 'Forensic Reports', 'url' => '/reports/forensic.php'],
                ['title' => 'Analytics', 'url' => '/reports/analytics.php'],
                ['title' => 'Summary Reports', 'url' => '/reports/summary.php', 'permission' => 'manage_reports']
            ]
        ],
        [
            'title' => 'System',
            'url' => '/settings/',
            'icon' => 'bi-gear',
            'permission' => 'manage_settings',
            'submenu' => [
                ['title' => 'System Settings', 'url' => '/settings/'],
                ['title' => 'Admin Users', 'url' => '/settings/admins.php', 'permission' => 'manage_admin_users'],
                ['title' => 'Notifications', 'url' => '/notifications/', 'permission' => null],
                ['title' => 'Activity Log', 'url' => '/settings/activity.php', 'permission' => 'manage_settings'],
                ['title' => 'System Logs', 'url' => '/settings/logs.php', 'permission' => 'manage_settings']
            ]
        ]
    ];
    
    // Filter menu items based on permissions. Phase 3.6: build a new
    // array — the previous array_filter() callback modified a local copy
    // of each item, so submenu filtering never actually took effect.
    // Phase 3.8: a subitem with no 'permission' key inherits the parent
    // item's gate; an explicit 'permission' => null marks a login-only
    // destination (e.g. Notifications, whose page requires only an
    // authenticated session). A parent with a submenu stays visible
    // while at least one of its subitems is visible.
    $filtered = [];
    foreach ($menu as $item) {
        $parentAllowed = !$item['permission'] || hasAdminPermission($item['permission']);
        
        if (isset($item['submenu'])) {
            $item['submenu'] = array_values(array_filter($item['submenu'], function($subitem) use ($parentAllowed) {
                if (!array_key_exists('permission', $subitem)) {
                    return $parentAllowed;
                }
                return $subitem['permission'] === null || hasAdminPermission($subitem['permission']);
            }));
            
            if (!$parentAllowed && empty($item['submenu'])) {
                continue;
            }
        } elseif (!$parentAllowed) {
            continue;
        }
        
        $filtered[] = $item;
    }
    return $filtered;
}

// Check if current page is active in menu
function isMenuItemActive($url) {
    $currentPath = $_SERVER['REQUEST_URI'] ?? '/';
    $currentPath = strtok($currentPath, '?'); // Remove query string

    // Detail pages named <stem>-view.php (e.g. /reports/tls-view.php)
    // belong to their list page (<stem>.php): also evaluate matching as
    // if the current path were the list path, so the list's menu item
    // wins over the bare directory item (/reports/) that would otherwise
    // take it by prefix.
    $currentPaths = [$currentPath];
    if (preg_match('#^(.+/)([^/]+)-view\.php$#', $currentPath, $viewMatch)) {
        $currentPaths[] = $viewMatch[1] . $viewMatch[2] . '.php';
    }

    $matchesPath = function ($candidate) use ($currentPaths) {
        foreach ($currentPaths as $path) {
            // The root URL is a prefix of every path, so it can only match exactly
            if ($candidate === '/') {
                if ($path === '/' || $path === '/index.php') {
                    return true;
                }
                continue;
            }
            if ($candidate === $path) {
                return true;
            }
            if (substr($candidate, -1) === '/') {
                if ($path === $candidate . 'index.php') {
                    return true;
                }
                if (strpos($path, $candidate) === 0) {
                    return true;
                }
            }
        }
        return false;
    };

    if (!$matchesPath($url)) {
        return false;
    }

    // Longest match wins: a directory URL that is also a sibling page's
    // directory (e.g. /settings/ is home to System Settings and to Admin
    // Users, Activity Log and System Logs) must not stay highlighted on
    // those sibling pages. If a longer menu URL also matches the current
    // path, this item is not the active one. Identical URLs (a parent
    // item and its first subitem share one, e.g. System / System
    // Settings) never suppress each other.
    static $menuUrls = null;
    if ($menuUrls === null) {
        $menuUrls = [];
        foreach (getAdminMenuItems() as $item) {
            $menuUrls[] = $item['url'];
            foreach ($item['submenu'] ?? [] as $subitem) {
                $menuUrls[] = $subitem['url'];
            }
        }
    }
    foreach ($menuUrls as $other) {
        if ($other !== $url && strlen($other) > strlen($url) && $matchesPath($other)) {
            return false;
        }
    }

    return true;
}

// Initialize admin environment
if (!defined('ADMIN_BOOTSTRAP_LOADED')) {
    define('ADMIN_BOOTSTRAP_LOADED', true);
    
    // Set admin-specific error handling
    ini_set('display_errors', 0);
    ini_set('log_errors', 1);
    ini_set('error_log', $_SERVER['DOCUMENT_ROOT'] . '/logs/admin_errors.log');
    
    // Set timezone
    date_default_timezone_set('UTC');
}
