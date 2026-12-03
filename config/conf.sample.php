<?php
// DMARCConsole bootstrap configuration — copy this file to conf.php.
//
// This file holds ONLY the database credentials — the one thing the
// code must know before it can read any other configuration. Every
// other instance setting (IMAP report fetching, outgoing SMTP, summary
// emails, retention, Cloudflare Turnstile, the GeoIP mirror, backend
// debug flags) lives in the admin_settings table and is edited in the
// admin panel under Settings after installation. See
// inc/config_resolver.php for the resolution rules, and
// db/phase33_config_migration.sql for the settings seed.
//
// Precedence for every resolved value:
//   environment variable > admin_settings (database) > built-in default
//
// The database credentials below can likewise be injected through the
// environment — DMARC_DB_HOST, DMARC_DB_PORT, DMARC_DB_NAME,
// DMARC_DB_USER, DMARC_DB_PASS — which is how a Docker deployment
// supplies them without editing this file.

// Database settings (bootstrap)
$database = [
    'host'     => getenv('DMARC_DB_HOST') ?: '127.0.0.1',
    'type'     => 'mysql',
    'name'     => getenv('DMARC_DB_NAME') ?: 'dmarcconsole',
    'user'     => getenv('DMARC_DB_USER') ?: 'dmarcconsoleadmin',
    'password' => getenv('DMARC_DB_PASS') ?: 'YOUR_DATABASE_PASSWORD', // Update with your actual password
    'port'     => intval(getenv('DMARC_DB_PORT') ?: 3306),
];

// Logging configuration. Log locations are install layout, and the log
// file must be known before the database can be read (every backend
// script logs its own database-connection failures here), so this
// section deliberately stays in the file.
$logging = [
    'enabled' => true,
    'log_dir' => __DIR__ . '/../logs',
    'fetch_log' => 'fetch_reports.log',
    'summary_log' => 'summary_reports.log',
    'cleanup_log' => 'cleanup_reports.log'
];
