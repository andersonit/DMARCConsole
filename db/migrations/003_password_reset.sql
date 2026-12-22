-- Migration 003: self-hosted password reset.
--
-- Adds the emailed reset-token table (only SHA-256 token hashes are
-- stored; tokens are single-use and expire), the rate-limit ledger
-- for reset requests, and admin_users.session_version, which is
-- bumped on every password change/reset so existing sessions for the
-- account are signed out on their next request.
--
-- Fresh installs get all of this from schema.sql; this migration is
-- for existing installs upgrading from the previous release's
-- schema. The application also creates these lazily on first use of
-- the reset flow, so applying this migration is recommended but not
-- a hard prerequisite for the feature to work.

ALTER TABLE `admin_users`
  ADD COLUMN `session_version` int(11) NOT NULL DEFAULT 0 AFTER `must_change_password`;

CREATE TABLE IF NOT EXISTS `admin_password_resets` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `admin_id` int(11) NOT NULL,
  `token_hash` char(64) NOT NULL,
  `expires_at` datetime NOT NULL,
  `used_at` datetime DEFAULT NULL,
  `requested_ip` varchar(45) DEFAULT NULL,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `token_hash` (`token_hash`),
  KEY `idx_admin_id` (`admin_id`),
  KEY `idx_expires_at` (`expires_at`),
  CONSTRAINT `fk_password_resets_admin` FOREIGN KEY (`admin_id`) REFERENCES `admin_users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `admin_password_reset_attempts` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `identifier_hash` char(64) NOT NULL,
  `ip_address` varchar(45) NOT NULL,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_identifier_created` (`identifier_hash`, `created_at`),
  KEY `idx_ip_created` (`ip_address`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
