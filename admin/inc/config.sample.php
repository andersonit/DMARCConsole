<?php
/**
 * DMARCConsole - Admin Panel Bootstrap Configuration
 *
 * Copy this file to config.php (same directory) and set your database
 * credentials. The real config.php is instance-specific and gitignored
 * — never commit it.
 *
 * This file holds ONLY the database credentials and code-level policy
 * constants. Every other instance setting lives in the admin_settings
 * table, is edited in the panel under Settings, and is defined as
 * constants by admin/inc/bootstrap.php via inc/config_resolver.php
 * (precedence: environment > database > default; environment names are
 * DMARC_<SETTING_KEY>, e.g. DMARC_APP_URL, DMARC_SMTP_PASSWORD).
 */

// == DATABASE CONFIGURATION ==
// Bootstrap credentials: needed before admin_settings can be read.
// Each value can be injected through the environment (Docker).
define('DB_HOST', getenv('DMARC_DB_HOST') ?: '127.0.0.1');
define('DB_NAME', getenv('DMARC_DB_NAME') ?: 'dmarcconsole');
define('DB_USER', getenv('DMARC_DB_USER') ?: 'dmarcconsole');
define('DB_PASS', getenv('DMARC_DB_PASS') ?: 'YOUR_DATABASE_PASSWORD');
define('DB_PORT', intval(getenv('DMARC_DB_PORT') ?: 3306));

// == MFA CONFIGURATION ==
// Protocol parameters and the authenticator issuer label. The issuer is
// baked into enrolments' otpauth URLs, and digits/period are TOTP
// protocol constants, so these stay as code-level constants.
define('MFA_ISSUER', 'DMARCConsole');
define('MFA_DIGITS', 6);
define('MFA_PERIOD', 30);

// == SESSION CONFIGURATION ==
define('SESSION_LIFETIME', 7200); // 2 hours in seconds
define('SESSION_NAME', 'DMARC_SESSION');

// == SECURITY SETTINGS ==
define('CSRF_TOKEN_LIFETIME', 3600); // 1 hour
define('PASSWORD_RESET_LIFETIME', 3600); // 1 hour
define('EMAIL_VERIFICATION_LIFETIME', 86400); // 24 hours

// == DEBUG SETTINGS ==
// Error display must be decided before the database can be read, so
// this stays in the file; DMARC_DEBUG_MODE overrides it (Docker).
$dmarc_debug_env = getenv('DMARC_DEBUG_MODE');
define('DEBUG_MODE', $dmarc_debug_env === false ? true : filter_var($dmarc_debug_env, FILTER_VALIDATE_BOOLEAN));
unset($dmarc_debug_env);
define('LOG_ERRORS', true);

// == PHP ERROR LOGGING ==
ini_set('log_errors', 1);
ini_set('error_log', __DIR__ . '/../../logs/php_errors.log');
if (DEBUG_MODE) {
    ini_set('display_errors', 1);
    error_reporting(E_ALL);
} else {
    ini_set('display_errors', 0);
    error_reporting(E_ALL & ~E_NOTICE & ~E_DEPRECATED & ~E_STRICT);
}

// == RATE LIMITING ==
define('MAX_LOGIN_ATTEMPTS', 5);
define('LOGIN_LOCKOUT_TIME', 900); // 15 minutes

// == FILE UPLOAD SETTINGS ==
define('MAX_UPLOAD_SIZE', 5242880); // 5MB in bytes
define('ALLOWED_UPLOAD_TYPES', ['jpg', 'jpeg', 'png', 'gif', 'pdf']);

// == TIMEZONE ==
date_default_timezone_set('UTC');
