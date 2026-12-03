-- DMARCConsole Phase 3.3 — instance configuration moves to admin_settings
--
-- Every instance-configurable value that used to be hand-edited in
-- config/conf.php / admin/inc/config.php is now an admin_settings row,
-- edited in the admin panel under Settings and resolved by
-- inc/config_resolver.php with precedence:
--   environment (DMARC_<KEY>) > admin_settings > built-in default
--
-- The values below are example values for a fresh install;
-- self-hosters change them under Settings after install. Secret values (imap_password, smtp_password,
-- turnstile_secret_key) are seeded EMPTY on purpose — real secrets are
-- never committed; set them under Settings. On the live instance they
-- were copied from the existing config files by the phase seeder.
--
-- INSERT IGNORE: re-running this file never overwrites a value that
-- has since been changed under Settings.

INSERT IGNORE INTO admin_settings (setting_key, setting_value, setting_type, description, is_editable) VALUES
('app_url', 'https://admin.example.com', 'string', 'Public URL of the admin panel; used for links in emails.', 1),
('app_fqdn', 'example.com', 'string', 'Primary domain name of this instance.', 1),
('app_name', 'DMARC Reporting Service', 'string', 'Application name shown where the panel identifies itself.', 1),
('smtp_host', 'mail.example.com', 'string', 'Outgoing SMTP server hostname.', 1),
('smtp_port', '587', 'integer', 'Outgoing SMTP server port.', 1),
('smtp_encryption', 'starttls', 'string', 'Outgoing SMTP encryption: starttls, ssl or none.', 1),
('smtp_novalidate_cert', '0', 'boolean', 'Skip SMTP server certificate validation.', 1),
('smtp_username', 'YOUR_SMTP_USERNAME', 'string', 'Outgoing SMTP authentication username.', 1),
('smtp_password', '', 'string', 'Outgoing SMTP authentication password. Set under Settings.', 1),
('smtp_from_email', 'dmarc@example.com', 'string', 'From address for summary and notification emails.', 1),
('smtp_from_name', 'DMARCConsole', 'string', 'From display name for outgoing emails.', 1),
('smtp_reply_to', 'admin@example.com', 'string', 'Reply-To address for summary emails (empty = From address).', 1),
('imap_name', 'DMARC@example.com', 'string', 'Display label for the report mailbox in fetcher logs.', 1),
('imap_host', 'mail.example.com', 'string', 'IMAP server the report fetcher reads from.', 1),
('imap_encryption', 'ssl', 'string', 'IMAP encryption: ssl, starttls or none.', 1),
('imap_novalidate_cert', '0', 'boolean', 'Skip IMAP server certificate validation.', 1),
('imap_username', 'dmarc@example.com', 'string', 'IMAP mailbox username receiving DMARC reports.', 1),
('imap_password', '', 'string', 'IMAP mailbox password. Set under Settings.', 1),
('imap_mailbox', 'INBOX', 'string', 'IMAP folder scanned for new reports.', 1),
('fetcher_when_done', 'move_to:processed', 'string', 'Fetcher action after successful processing (move_to:<folder>, mark_seen, delete).', 1),
('fetcher_when_failed', 'move_to:failed', 'string', 'Fetcher action after failed processing (move_to:<folder>, mark_seen, delete).', 1),
('summary_subject', 'DMARCConsole Report - {period} ({start_date} to {end_date})', 'string', 'Summary email subject template.', 1),
('summary_no_reports_subject', 'DMARC Report - No Data Available for {period} ({start_date} to {end_date})', 'string', 'Summary email subject template when no reports were found.', 1),
('summary_send_no_reports_notification', '1', 'boolean', 'Send a notification email when a summary window has no reports.', 1),
('retention_days', '365', 'integer', 'Days to keep DMARC/TLS-RPT/forensic reports.', 1),
('cleaner_mailbox_days_old', '30', 'integer', 'Age in days after which processed mailbox messages are deleted.', 1),
('cleaner_mailbox_failed', 'none', 'string', 'Failed-folder cleanup mode: none, seen or any.', 1),
('turnstile_enabled', '1', 'boolean', 'Require Cloudflare Turnstile on the admin login form.', 1),
('turnstile_site_key', 'YOUR_TURNSTILE_SITE_KEY', 'string', 'Cloudflare Turnstile site key (your own widget; set under Settings).', 1),
('turnstile_secret_key', '', 'string', 'Cloudflare Turnstile secret key. Set under Settings.', 1),
('geoip_download_base', 'https://github.com/P3TERX/GeoLite.mmdb/raw/download', 'string', 'Base URL the GeoLite2 databases are downloaded from.', 1),
('debug_fetch_reports', '1', 'boolean', 'Verbose logging for the report fetcher.', 1),
('debug_summary_report', '1', 'boolean', 'Verbose logging for the summary generator.', 1),
('debug_cleanup_reports', '1', 'boolean', 'Verbose logging for the cleanup job.', 1);
