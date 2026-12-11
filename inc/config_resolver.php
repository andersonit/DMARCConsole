<?php
/**
 * DMARCConsole instance-configuration resolver (Phase 3.3).
 *
 * Instance configuration lives in the admin_settings table and is edited
 * through the Settings page. This helper resolves every migrated value
 * with a single precedence rule:
 *
 *     environment variable  >  admin_settings (database)  >  file/default
 *
 * The environment name for a setting key is DMARC_<KEY> in upper case
 * (e.g. report_retention_days -> DMARC_REPORT_RETENTION_DAYS), which is how a Docker
 * deployment injects values without touching files or the database.
 * Bootstrap database credentials are NOT resolved here (they are needed
 * before the database can be read); they live in config/conf.php and
 * admin/inc/config.php with their own DMARC_DB_* environment overrides.
 *
 * Consumers keep the shapes they already use: backend scripts keep their
 * $database/$debug/$mailboxes/$fetcher/$mailer/$summary/$cleaner globals
 * (dmarc_apply_backend_config() overlays the resolved values onto them),
 * and the admin panel keeps its APP_* and SMTP_* constants
 * (dmarc_define_instance_constants() defines them from resolved values).
 */

/**
 * The migration map: setting_key => where the value lands.
 *
 * 'section'/'path' locate the value inside the backend config sections
 * (null section = standalone value, e.g. app_url also feeds the admin
 * APP_URL constant and the summary section's app_url). 'default' is the
 * last-resort value used when neither the environment, the database, nor
 * a legacy file value provides one. 'secret' marks values the Settings
 * page must never echo back.
 */
function dmarc_config_map() {
    return [
        // Application identity (admin constants + summary app_url)
        'app_url'   => ['section' => null, 'type' => 'string', 'default' => ''],
        // DMARC reporting (rua/ruf) address — standalone; the DNS
        // checker resolves it through here so an environment-pinned
        // value (hosted provisioning) wins over the stored copy.
        'dmarc_report_email' => ['section' => null, 'type' => 'string', 'default' => ''],
        'app_name'  => ['section' => null, 'type' => 'string', 'default' => 'DMARC Reporting Service'],
        'site_name'  => ['section' => null, 'type' => 'string', 'default' => 'DMARCConsole'],
        'site_logo_url' => ['section' => null, 'type' => 'string', 'default' => ''],

        // Outgoing mail (SMTP) — backend $mailer + admin SMTP_* constants
        'smtp_host'            => ['section' => 'mailer', 'path' => ['host'],            'type' => 'string',  'default' => 'localhost'],
        'smtp_port'            => ['section' => 'mailer', 'path' => ['port'],            'type' => 'integer', 'default' => 587],
        'smtp_encryption'      => ['section' => 'mailer', 'path' => ['encryption'],      'type' => 'string',  'default' => 'starttls'],
        'smtp_novalidate_cert' => ['section' => 'mailer', 'path' => ['novalidate-cert'], 'type' => 'boolean', 'default' => false],
        'smtp_username'        => ['section' => 'mailer', 'path' => ['username'],        'type' => 'string',  'default' => ''],
        'smtp_password'        => ['section' => 'mailer', 'path' => ['password'],        'type' => 'string',  'default' => '', 'secret' => true],
        'smtp_from_email'      => ['section' => 'mailer', 'path' => ['from'],            'type' => 'string',  'default' => ''],
        'smtp_from_name'       => ['section' => 'mailer', 'path' => ['from_name'],       'type' => 'string',  'default' => 'DMARCConsole'],
        'smtp_reply_to'        => ['section' => 'mailer', 'path' => ['default'],         'type' => 'string',  'default' => ''],

        // Report fetching (IMAP) — backend $mailboxes
        'imap_name'            => ['section' => 'mailboxes', 'path' => ['name'],            'type' => 'string',  'default' => 'DMARC Reports Mailbox'],
        'imap_host'            => ['section' => 'mailboxes', 'path' => ['host'],            'type' => 'string',  'default' => ''],
        'imap_encryption'      => ['section' => 'mailboxes', 'path' => ['encryption'],      'type' => 'string',  'default' => 'ssl'],
        'imap_novalidate_cert' => ['section' => 'mailboxes', 'path' => ['novalidate-cert'], 'type' => 'boolean', 'default' => false],
        'imap_username'        => ['section' => 'mailboxes', 'path' => ['username'],        'type' => 'string',  'default' => ''],
        'imap_password'        => ['section' => 'mailboxes', 'path' => ['password'],        'type' => 'string',  'default' => '', 'secret' => true],
        'imap_mailbox'         => ['section' => 'mailboxes', 'path' => ['mailbox'],         'type' => 'string',  'default' => 'INBOX'],

        // Ingestion source (Phase 3.37): which mailbox world the report
        // fetcher reads. 'imap' (default) uses the $mailboxes settings
        // above; 'microsoft' uses the Graph settings below; 'gmail'
        // (Phase 3.38) uses the Google settings. Standalone keys: the
        // fetcher resolves them directly, no section global.
        'ingestion_source' => ['section' => null, 'type' => 'string', 'default' => 'imap'],

        // Microsoft 365 (Graph API) ingestion — backend fetch_reports.php
        'ms_tenant_id'       => ['section' => null, 'type' => 'string',  'default' => ''],
        'ms_client_id'       => ['section' => null, 'type' => 'string',  'default' => ''],
        'ms_client_secret'   => ['section' => null, 'type' => 'string',  'default' => '', 'secret' => true],
        'ms_refresh_token'   => ['section' => null, 'type' => 'string',  'default' => '', 'secret' => true],
        'ms_access_token'    => ['section' => null, 'type' => 'string',  'default' => '', 'secret' => true],
        'ms_token_expires'   => ['section' => null, 'type' => 'integer', 'default' => 0],
        'ms_account'         => ['section' => null, 'type' => 'string',  'default' => ''],
        'ms_mailbox_address' => ['section' => null, 'type' => 'string',  'default' => ''],

        // Gmail (Google API) ingestion — Phase 3.38 (keys reserved now so
        // the settings schema lands once; behaviour arrives with 3.38)
        'google_client_id'     => ['section' => null, 'type' => 'string',  'default' => ''],
        'google_client_secret' => ['section' => null, 'type' => 'string',  'default' => '', 'secret' => true],
        'google_refresh_token' => ['section' => null, 'type' => 'string',  'default' => '', 'secret' => true],
        'google_access_token'  => ['section' => null, 'type' => 'string',  'default' => '', 'secret' => true],
        'google_token_expires' => ['section' => null, 'type' => 'integer', 'default' => 0],
        'google_account'       => ['section' => null, 'type' => 'string',  'default' => ''],

        // Fetcher behaviour — backend $fetcher
        'fetcher_when_done'   => ['section' => 'fetcher', 'path' => ['mailboxes', 'when_done'],   'type' => 'string', 'default' => 'move_to:processed'],
        'fetcher_when_failed' => ['section' => 'fetcher', 'path' => ['mailboxes', 'when_failed'], 'type' => 'string', 'default' => 'move_to:failed'],

        // Summary emails — backend $summary (app_url comes from 'app_url')
        'summary_subject'                      => ['section' => 'summary', 'path' => ['subject'],                      'type' => 'string',  'default' => 'DMARCConsole Report - {period} ({start_date} to {end_date})'],
        'summary_no_reports_subject'           => ['section' => 'summary', 'path' => ['no_reports_subject'],           'type' => 'string',  'default' => 'DMARC Report - No Data Available for {period} ({start_date} to {end_date})'],
        'summary_send_no_reports_notification' => ['section' => 'summary', 'path' => ['send_no_reports_notification'], 'type' => 'boolean', 'default' => true],

        // Retention & mailbox cleanup — backend $cleaner. Two independent
        // policies: report_retention_days prunes the database report
        // history (0 = keep forever, the default); mailbox_retention_days
        // prunes processed report emails from the mailbox.
        'report_retention_days'  => ['section' => 'cleaner', 'path' => ['report_retention_days'],   'type' => 'integer', 'default' => 0],
        'mailbox_retention_days' => ['section' => 'cleaner', 'path' => ['mailboxes', 'days_old'], 'type' => 'integer', 'default' => 14],
        // Failed-folder retention split: 0 (default) = fall back to
        // mailbox_retention_days, preserving pre-split behavior on
        // existing installs. Hosted provisioning pins 30.
        'mailbox_failed_retention_days' => ['section' => 'cleaner', 'path' => ['mailboxes', 'failed_days_old'], 'type' => 'integer', 'default' => 0],
        'cleaner_mailbox_failed'   => ['section' => 'cleaner', 'path' => ['mailboxes', 'failed'],   'type' => 'string',  'default' => 'none'],

        // Hosted-tier plan cap: the maximum number of monitored
        // domains this instance may hold. 0 (the default) = unlimited,
        // which is every self-hosted install. Hosted provisioning sets
        // DMARC_HOSTED_DOMAIN_LIMIT per plan tier; the add-domain
        // paths (panel + API) enforce it via dmarc_domain_cap_status().
        'hosted_domain_limit' => ['section' => null, 'type' => 'integer', 'default' => 0],

        // Cloudflare Turnstile — admin login
        'turnstile_enabled'    => ['section' => 'turnstile', 'path' => ['enabled'],    'type' => 'boolean', 'default' => false],
        'turnstile_site_key'   => ['section' => 'turnstile', 'path' => ['site_key'],   'type' => 'string',  'default' => ''],
        'turnstile_secret_key' => ['section' => 'turnstile', 'path' => ['secret_key'], 'type' => 'string',  'default' => '', 'secret' => true],

        // Login CAPTCHA provider (Phase 3.39): 'turnstile' or
        // 'recaptcha'. The turnstile_enabled toggle above is the
        // master switch for whichever provider is selected.
        'captcha_provider'     => ['section' => 'turnstile', 'path' => ['provider'],            'type' => 'string', 'default' => 'turnstile'],
        'recaptcha_site_key'   => ['section' => 'turnstile', 'path' => ['recaptcha_site_key'],   'type' => 'string', 'default' => ''],
        'recaptcha_secret_key' => ['section' => 'turnstile', 'path' => ['recaptcha_secret_key'], 'type' => 'string', 'default' => '', 'secret' => true],

        // GeoIP database downloads — backend update_geoip_databases.php
        'geoip_download_base' => ['section' => null, 'type' => 'string', 'default' => 'https://github.com/P3TERX/GeoLite.mmdb/raw/download'],

        // Backend debug logging — backend $debug
        'debug_fetch_reports'   => ['section' => 'debug', 'path' => ['fetch_reports'],   'type' => 'boolean', 'default' => false],
        'debug_summary_report'  => ['section' => 'debug', 'path' => ['summary_report'],  'type' => 'boolean', 'default' => false],
        'debug_cleanup_reports' => ['section' => 'debug', 'path' => ['cleanup_reports'], 'type' => 'boolean', 'default' => false],
    ];
}

/**
 * Structural section defaults: keys that are install/code shape rather
 * than instance policy and therefore stay out of admin_settings. The
 * resolver starts from these, then overlays legacy file values, then
 * database settings, then environment overrides.
 */
function dmarc_section_defaults() {
    return [
        'debug' => [
            'fetch_reports' => false,
            'summary_report' => false,
            'cleanup_reports' => false,
        ],
        'mailboxes' => [
            'name' => 'DMARC Reports Mailbox',
            'host' => '',
            'encryption' => 'ssl',
            'novalidate-cert' => false,
            'username' => '',
            'password' => '',
            'mailbox' => 'INBOX',
            'auth_exclude' => [], // recognised by the fetcher config shape; not consumed by current code
        ],
        'fetcher' => [
            'mailboxes' => [
                'messages_maximum' => 25, // config-shape value; not consumed by current code
                'when_done' => 'move_to:processed',
                'when_failed' => 'move_to:failed',
            ],
        ],
        'mailer' => [
            'method' => 'smtp',
            'from' => '',
            'from_name' => 'DMARCConsole',
            'default' => '',
            'host' => 'localhost',
            'port' => 587,
            'encryption' => 'starttls',
            'novalidate-cert' => false,
            'username' => '',
            'password' => '',
        ],
        'summary' => [
            'subject' => 'DMARCConsole Report - {period} ({start_date} to {end_date})',
            'no_reports_subject' => 'DMARC Report - No Data Available for {period} ({start_date} to {end_date})',
            'send_no_reports_notification' => true,
            'app_url' => '',
        ],
        'cleaner' => [
            'report_retention_days' => 0,
            'mailboxes' => [
                'days_old' => 14,
                'failed_days_old' => 0, // 0 = same as days_old
                'done' => 'seen', // config-shape value; the done-folder rule is fixed in code
                'failed' => 'none',
            ],
        ],
        'turnstile' => [
            'enabled' => false,
            'site_key' => '',
            'secret_key' => '',
        ],
    ];
}

/** Environment variable name for a setting key: DMARC_<KEY>. */
function dmarc_env_name($setting_key) {
    return 'DMARC_' . strtoupper($setting_key);
}

/**
 * Whether a setting key's effective value is provided by the
 * environment (DMARC_<KEY> is present). Environment-provided values
 * always win over the database, so consumers that present a setting
 * for editing (the Settings page) use this to render such fields
 * read-only with their resolved values instead of offering an edit
 * that would silently never take effect.
 */
function dmarc_is_env_overridden($setting_key) {
    if (!isset(dmarc_config_map()[$setting_key])) {
        return false;
    }
    return getenv(dmarc_env_name($setting_key)) !== false;
}

/** Coerce a raw (string) value to the setting's declared type. */
function dmarc_coerce_value($value, $type) {
    switch ($type) {
        case 'integer':
            return intval($value);
        case 'boolean':
            if (is_bool($value)) {
                return $value;
            }
            return filter_var($value, FILTER_VALIDATE_BOOLEAN);
        case 'json':
            $decoded = is_string($value) ? json_decode($value, true) : $value;
            return $decoded ?? $value;
        default:
            return $value === null ? null : (string)$value;
    }
}

/**
 * Load all admin_settings as key => raw value. Accepts a mysqli or PDO
 * handle; returns [] when no usable handle is given or the read fails
 * (callers then fall back to file/default values).
 */
function dmarc_load_db_settings($db) {
    $settings = [];
    if ($db instanceof PDO) {
        try {
            $stmt = $db->query("SELECT setting_key, setting_value FROM admin_settings");
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $settings[$row['setting_key']] = $row['setting_value'];
            }
        } catch (Exception $e) {
            error_log('DMARCConsole config resolver: failed to read admin_settings (PDO): ' . $e->getMessage());
        }
    } elseif ($db instanceof mysqli) {
        try {
            $result = $db->query("SELECT setting_key, setting_value FROM admin_settings");
            if ($result) {
                while ($row = $result->fetch_assoc()) {
                    $settings[$row['setting_key']] = $row['setting_value'];
                }
            }
        } catch (Exception $e) {
            error_log('DMARCConsole config resolver: failed to read admin_settings (mysqli): ' . $e->getMessage());
        }
    }
    return $settings;
}

/**
 * Resolve one setting key: environment > database > map default.
 * $db_settings is the array from dmarc_load_db_settings() (may be []).
 */
function dmarc_resolve_key($setting_key, $db_settings = []) {
    $map = dmarc_config_map();
    if (!isset($map[$setting_key])) {
        return null;
    }
    $env = getenv(dmarc_env_name($setting_key));
    if ($env !== false) {
        return dmarc_coerce_value($env, $map[$setting_key]['type']);
    }
    if (array_key_exists($setting_key, $db_settings) && $db_settings[$setting_key] !== null) {
        return dmarc_coerce_value($db_settings[$setting_key], $map[$setting_key]['type']);
    }
    return $map[$setting_key]['default'];
}

/** Set a value into a nested array by path. */
function dmarc_set_path(&$array, $path, $value) {
    $ref = &$array;
    foreach ($path as $segment) {
        if (!isset($ref[$segment]) || !is_array($ref[$segment])) {
            $ref[$segment] = [];
        }
        $ref = &$ref[$segment];
    }
    $ref = $value;
}

/** Read a value from a nested array by path; null when absent. */
function dmarc_get_path($array, $path) {
    $ref = $array;
    foreach ($path as $segment) {
        if (!is_array($ref) || !array_key_exists($segment, $ref)) {
            return null;
        }
        $ref = $ref[$segment];
    }
    return $ref;
}

/**
 * Build the resolved backend config sections.
 *
 * Merge order per value (lowest to highest precedence):
 *   structural defaults < legacy file section (when the caller passes
 *   one, i.e. a not-yet-stripped conf.php) < database < environment.
 */
function dmarc_resolve_sections($db_settings = [], $file_sections = []) {
    $sections = dmarc_section_defaults();

    // Legacy file values (migration-period fallback tier)
    foreach ($file_sections as $section => $values) {
        if (isset($sections[$section]) && is_array($values)) {
            $sections[$section] = array_replace_recursive($sections[$section], $values);
        }
    }

    // Database settings, then environment overrides, via the map
    foreach (dmarc_config_map() as $key => $meta) {
        if (empty($meta['section'])) {
            continue;
        }
        $file_value = dmarc_get_path($sections, array_merge([$meta['section']], $meta['path']));
        $env = getenv(dmarc_env_name($key));
        if ($env !== false) {
            $value = dmarc_coerce_value($env, $meta['type']);
        } elseif (array_key_exists($key, $db_settings) && $db_settings[$key] !== null) {
            $value = dmarc_coerce_value($db_settings[$key], $meta['type']);
        } else {
            continue; // keep the default/file tier value already in place
        }
        dmarc_set_path($sections, array_merge([$meta['section']], $meta['path']), $value);
        unset($file_value);
    }

    // app_url also feeds the summary section's app_url
    $sections['summary']['app_url'] = dmarc_resolve_key('app_url', $db_settings);

    // An empty smtp_reply_to must not override the mailer's own fallback
    // (sendEmail uses $mailer['default'] ?? $mailer['from']); normalise an
    // empty resolved value to null so the fallback keeps working.
    if (($sections['mailer']['default'] ?? '') === '') {
        $sections['mailer']['default'] = null;
    }

    return $sections;
}

/**
 * Open a short-lived mysqli connection using the bootstrap $database
 * global (already environment-resolved by config/conf.php). Returns
 * null when the connection cannot be made.
 */
function dmarc_open_bootstrap_db() {
    global $database;
    if (empty($database['host']) || empty($database['name'])) {
        return null;
    }
    try {
        $db = @new mysqli(
            $database['host'],
            $database['user'] ?? '',
            $database['password'] ?? '',
            $database['name'],
            isset($database['port']) ? intval($database['port']) : 3306
        );
        if ($db->connect_error) {
            error_log('DMARCConsole config resolver: bootstrap DB connection failed: ' . $db->connect_error);
            return null;
        }
        $db->set_charset('utf8mb4');
        return $db;
    } catch (Exception $e) {
        error_log('DMARCConsole config resolver: bootstrap DB connection error: ' . $e->getMessage());
        return null;
    }
}

/**
 * Backend entry point: overlay resolved instance configuration onto the
 * section globals the backend scripts consume ($debug, $mailboxes,
 * $fetcher, $mailer, $summary, $cleaner). Call immediately after
 * requiring config/conf.php. Fails safe: when the database cannot be
 * read, the file/default values stay in effect and an error is logged.
 */
function dmarc_apply_backend_config() {
    $file_sections = [];
    foreach (['debug', 'mailboxes', 'fetcher', 'mailer', 'summary', 'cleaner', 'turnstile'] as $section) {
        if (isset($GLOBALS[$section]) && is_array($GLOBALS[$section])) {
            $file_sections[$section] = $GLOBALS[$section];
        }
    }

    $db_settings = [];
    $db = dmarc_open_bootstrap_db();
    if ($db) {
        $db_settings = dmarc_load_db_settings($db);
        $db->close();
    }

    $sections = dmarc_resolve_sections($db_settings, $file_sections);
    foreach (['debug', 'mailboxes', 'fetcher', 'mailer', 'summary', 'cleaner', 'turnstile'] as $section) {
        $GLOBALS[$section] = $sections[$section];
    }
}

/**
 * Resolve a single standalone setting using a throwaway bootstrap DB
 * connection (for CLI scripts that do not otherwise connect, e.g. the
 * GeoIP updater asking for geoip_download_base).
 */
function dmarc_setting_via_bootstrap_db($setting_key) {
    $db_settings = [];
    $db = dmarc_open_bootstrap_db();
    if ($db) {
        $db_settings = dmarc_load_db_settings($db);
        $db->close();
    }
    return dmarc_resolve_key($setting_key, $db_settings);
}

/**
 * Admin entry point: define the instance constants the panel consumes
 * (APP_URL, APP_NAME, SMTP_*) from resolved settings. Called
 * by admin/inc/bootstrap.php after the database connections exist.
 * Constants already defined (e.g. by a legacy config.php) are left
 * untouched — those act as the file tier of the precedence rule.
 */
function dmarc_define_instance_constants($db) {
    $db_settings = dmarc_load_db_settings($db);
    $constants = [
        'APP_URL' => 'app_url',
        'APP_NAME' => 'app_name',
        'SMTP_HOST' => 'smtp_host',
        'SMTP_PORT' => 'smtp_port',
        'SMTP_ENCRYPTION' => 'smtp_encryption',
        'SMTP_USER' => 'smtp_username',
        'SMTP_PASS' => 'smtp_password',
        'SMTP_FROM_EMAIL' => 'smtp_from_email',
        'SMTP_FROM_NAME' => 'smtp_from_name',
    ];
    foreach ($constants as $constant => $key) {
        if (!defined($constant)) {
            define($constant, dmarc_resolve_key($key, $db_settings));
        }
    }
}

/**
 * Resolved Turnstile configuration for the login page, in the shape
 * admin/login.php has always consumed.
 */
function dmarc_resolve_turnstile($db) {
    $db_settings = dmarc_load_db_settings($db);
    return [
        'enabled' => (bool)dmarc_resolve_key('turnstile_enabled', $db_settings),
        'site_key' => (string)dmarc_resolve_key('turnstile_site_key', $db_settings),
        'secret_key' => (string)dmarc_resolve_key('turnstile_secret_key', $db_settings),
    ];
}

/**
 * Resolved login CAPTCHA configuration (Phase 3.39): the selected
 * provider plus that provider's keys, in the shape admin/login.php
 * consumes. Unknown provider values fall back to Turnstile.
 */
function dmarc_resolve_captcha($db) {
    $db_settings = dmarc_load_db_settings($db);
    $provider = (string)dmarc_resolve_key('captcha_provider', $db_settings);
    if ($provider !== 'recaptcha') {
        $provider = 'turnstile';
    }
    if ($provider === 'recaptcha') {
        $site_key = (string)dmarc_resolve_key('recaptcha_site_key', $db_settings);
        $secret_key = (string)dmarc_resolve_key('recaptcha_secret_key', $db_settings);
    } else {
        $site_key = (string)dmarc_resolve_key('turnstile_site_key', $db_settings);
        $secret_key = (string)dmarc_resolve_key('turnstile_secret_key', $db_settings);
    }
    return [
        'provider' => $provider,
        'enabled' => (bool)dmarc_resolve_key('turnstile_enabled', $db_settings),
        'site_key' => $site_key,
        'secret_key' => $secret_key,
    ];
}

/**
 * White-label brand identity for the panel chrome and outgoing email:
 * the site name, the long-form application name, and an optional custom
 * logo URL, resolved from admin_settings like every other key
 * (environment > database > default). $db may be PDO/mysqli or null
 * (a throwaway bootstrap connection is opened).
 */
function dmarc_brand($db = null) {
    $db_settings = [];
    $use_db = null;
    $own_db = false;
    if ($db instanceof PDO || $db instanceof mysqli) {
        $db_settings = dmarc_load_db_settings($db);
        $use_db = $db;
    } else {
        $tmp = dmarc_open_bootstrap_db();
        if ($tmp) {
            $db_settings = dmarc_load_db_settings($tmp);
            $use_db = $tmp;
            $own_db = true;
        }
    }
    $name = dmarc_resolve_key('site_name', $db_settings);
    $logo_url = (string)(dmarc_resolve_key('site_logo_url', $db_settings) ?? '');
    // An uploaded logo (site_assets table, served by /logo.php) takes
    // precedence over the URL setting.
    $has_upload = false;
    if ($use_db instanceof PDO) {
        try {
            $has_upload = (bool)$use_db->query("SELECT 1 FROM site_assets WHERE asset_key = 'logo' LIMIT 1")->fetchColumn();
        } catch (Exception $e) {
            $has_upload = false;
        }
    } elseif ($use_db instanceof mysqli) {
        try {
            $res = $use_db->query("SELECT 1 FROM site_assets WHERE asset_key = 'logo' LIMIT 1");
            $has_upload = $res && $res->num_rows > 0;
        } catch (Exception $e) {
            $has_upload = false;
        }
    }
    if ($own_db && $use_db) {
        $use_db->close();
    }
    if ($has_upload) {
        $app_url = (string)(dmarc_resolve_key('app_url', $db_settings) ?? '');
        $logo_url = ($app_url !== '' ? rtrim($app_url, '/') : '') . '/logo.php';
    }
    return [
        'name' => ($name !== null && $name !== '') ? $name : 'DMARCConsole',
        'app_name' => (string)(dmarc_resolve_key('app_name', $db_settings) ?? 'DMARC Reporting Service'),
        'logo_url' => $logo_url,
    ];
}

/**
 * Hosted-tier domain cap: resolve the configured limit and count the
 * domains this instance currently holds. Returns
 * ['limit' => int, 'count' => int, 'reached' => bool]; a limit of 0
 * means unlimited and 'reached' is then always false. Accepts a mysqli
 * or PDO handle, like the other resolver helpers.
 */
function dmarc_domain_cap_status($db) {
    $limit = (int)dmarc_resolve_key('hosted_domain_limit', dmarc_load_db_settings($db));
    $count = 0;
    if ($db instanceof PDO) {
        try {
            $count = (int)$db->query("SELECT COUNT(*) FROM dmarc_domains")->fetchColumn();
        } catch (Exception $e) {
            $count = 0;
        }
    } elseif ($db instanceof mysqli) {
        try {
            $result = $db->query("SELECT COUNT(*) AS c FROM dmarc_domains");
            if ($result) {
                $count = (int)$result->fetch_assoc()['c'];
            }
        } catch (Exception $e) {
            $count = 0;
        }
    }
    return [
        'limit'   => $limit,
        'count'   => $count,
        'reached' => $limit > 0 && $count >= $limit,
    ];
}
