-- Phase 3.1: per-recipient domain selection for summary reports.
--
-- Until now every enabled, verified recipient received a summary covering
-- all active monitored domains. This join table records which domains each
-- recipient's summary covers. The backfill assigns every existing recipient
-- all currently active domains, so behaviour is unchanged until a
-- recipient's selection is edited in the admin panel.
--
-- Deliberate behaviour: a domain added to the panel later does NOT
-- automatically join any recipient's selection; an admin adds it per
-- recipient (or via Select all on the recipient edit page).

CREATE TABLE IF NOT EXISTS `dmarc_recipient_domains` (
  `recipient_id` int(10) unsigned NOT NULL,
  `domain_id` int(10) unsigned NOT NULL,
  PRIMARY KEY (`recipient_id`,`domain_id`),
  KEY `idx_domain_id` (`domain_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT IGNORE INTO `dmarc_recipient_domains` (`recipient_id`, `domain_id`)
SELECT r.id, d.id
FROM `dmarc_recipients` r
CROSS JOIN `dmarc_domains` d
WHERE d.active = 1;
