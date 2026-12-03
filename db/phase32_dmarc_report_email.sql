-- Phase 3.2: global DMARC reporting email setting.
--
-- Until now the domain DNS checker took the address DMARC reports should
-- go to from the backend IMAP mailbox username (config/conf.php
-- $mailboxes) -- dmarc@spoofmon.com on the original instance -- so any
-- domain reporting anywhere else failed the check and the "recommended
-- record" pointed at the mailbox address. The reporting address is now a
-- first-class admin setting, editable under Settings -> DMARC Reporting
-- Email, and the DNS checker validates rua/ruf against it.
--
-- The seed value below is THIS instance's reporting address (the mailbox
-- every monitored domain publishes in rua/ruf). Self-hosters: change it
-- to your own report address after install, in the Settings page.

INSERT INTO `admin_settings` (`setting_key`, `setting_value`, `setting_type`, `description`, `is_editable`)
VALUES ('dmarc_report_email', 'dmarc@dmarcconsole.com', 'string',
        'DMARC reporting email address - the address monitored domains should send aggregate (rua) and forensic (ruf) DMARC reports to. The domain DNS checker validates each domain''s DMARC record against this address.', 1)
ON DUPLICATE KEY UPDATE
  `setting_value` = VALUES(`setting_value`),
  `description` = VALUES(`description`),
  `is_editable` = 1;
