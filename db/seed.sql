-- ============================================================================
-- DMARCConsole -- default settings seed
--
-- DMARCConsole is free software licensed under the GNU Affero General
-- Public License v3.0 (AGPLv3). See the LICENSE file in this repository.
--
-- Apply AFTER schema.sql on a fresh install:
--
--   mysql -u <user> -p <database> < db/seed.sql
--
-- This inserts the default admin_settings rows the application needs.
-- Values that are specific to your installation (email addresses, hosts,
-- URLs) are example.com placeholders, and all credential fields are empty:
-- sign in and set the real values under System Settings before use.
-- The Turnstile site key placeholder must be replaced with your own
-- Cloudflare Turnstile site key if you enable Turnstile.
--
-- No admin user is seeded. See the installation documentation for how the
-- first super_admin account is created.
-- ============================================================================

INSERT INTO `admin_settings` (`setting_key`, `setting_value`, `setting_type`, `description`, `is_editable`) VALUES
  ('site_name', 'DMARCConsole', 'string', 'Brand name shown in the panel, on the login page, and in emails.', 1),
  ('site_logo_url', '', 'string', 'Full URL to a custom logo image (empty = built-in logo).', 1),
  ('session_timeout', '7200', 'integer', 'Admin session timeout in seconds', 1),
  ('max_login_attempts', '5', 'integer', 'Maximum login attempts before lockout', 1),
  ('lockout_duration', '900', 'integer', 'Lockout duration in seconds', 1),
  ('email_notifications', '1', 'boolean', 'Enable email notifications for admin actions', 1),
  ('activity_log_retention', '90', 'integer', 'Days to keep activity logs', 1),
  ('auto_logout_warning', '300', 'integer', 'Seconds before auto-logout warning', 1),
  ('default_customer_status', '0', 'boolean', 'Default status for new customers (0=inactive, 1=active)', 1),
  ('require_email_verification', '1', 'boolean', 'Require email verification for new customers', 1),
  ('admin_email', 'admin@example.com', 'string', NULL, 1),
  ('items_per_page', '25', 'integer', NULL, 1),
  ('enable_email_notifications', '1', 'boolean', NULL, 1),
  ('enable_activity_logging', '1', 'boolean', NULL, 1),
  ('global_notification_email', 'admin@example.com', 'string', NULL, 1),
  ('notifications_system_errors', '1', 'boolean', NULL, 1),
  ('notifications_security_events', '1', 'boolean', NULL, 1),
  ('notifications_daily_summaries', '1', 'boolean', NULL, 1),
  ('last_daily_summary_watermark', '', 'string', 'Internal: loaded_time watermark for the scheduled daily summary', 0),
  ('dmarc_report_email', 'dmarc@example.com', 'string', 'DMARC reporting email address - the address monitored domains should send aggregate (rua) and forensic (ruf) DMARC reports to. The domain DNS checker validates each domain\'s DMARC record against this address.', 1),
  ('app_url', 'https://example.com', 'string', 'Public URL of the admin panel; used for links in emails.', 1),
  ('app_fqdn', 'example.com', 'string', 'Primary domain name of this instance.', 1),
  ('app_name', 'DMARC Reporting Service', 'string', 'Application name shown where the panel identifies itself.', 1),
  ('smtp_host', 'mail.example.com', 'string', 'Outgoing SMTP server hostname.', 1),
  ('smtp_port', '587', 'integer', 'Outgoing SMTP server port.', 1),
  ('smtp_encryption', 'starttls', 'string', 'Outgoing SMTP encryption: starttls, ssl or none.', 1),
  ('smtp_novalidate_cert', '0', 'boolean', 'Skip SMTP server certificate validation.', 1),
  ('smtp_username', '', 'string', 'Outgoing SMTP authentication username.', 1),
  ('smtp_password', '', 'string', 'Outgoing SMTP authentication password. Set under Settings.', 1),
  ('smtp_from_email', 'noreply@example.com', 'string', 'From address for summary and notification emails.', 1),
  ('smtp_from_name', 'DMARCConsole', 'string', 'From display name for outgoing emails.', 1),
  ('smtp_reply_to', 'admin@example.com', 'string', 'Reply-To address for summary emails (empty = From address).', 1),
  ('imap_name', 'dmarc@example.com', 'string', 'Display label for the report mailbox in fetcher logs.', 1),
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
  ('report_retention_days', '0', 'integer', 'Days to keep DMARC/TLS-RPT/forensic reports in the database. 0 = keep all history forever.', 1),
  ('mailbox_retention_days', '14', 'integer', 'Age in days after which processed report emails are deleted from the mailbox.', 1),
  ('cleaner_mailbox_failed', 'none', 'string', 'Failed-folder cleanup mode: none, seen or any.', 1),
  ('turnstile_enabled', '1', 'boolean', 'Require Cloudflare Turnstile on the admin login form.', 1),
  ('turnstile_site_key', 'YOUR_TURNSTILE_SITE_KEY', 'string', 'Cloudflare Turnstile site key.', 1),
  ('turnstile_secret_key', '', 'string', 'Cloudflare Turnstile secret key. Set under Settings.', 1),
  ('geoip_download_base', 'https://github.com/P3TERX/GeoLite.mmdb/raw/download', 'string', 'Base URL the GeoLite2 databases are downloaded from.', 1),
  ('debug_fetch_reports', '1', 'boolean', 'Verbose logging for the report fetcher.', 1),
  ('debug_summary_report', '1', 'boolean', 'Verbose logging for the summary generator.', 1),
  ('debug_cleanup_reports', '1', 'boolean', 'Verbose logging for the cleanup job.', 1);
