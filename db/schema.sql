-- ============================================================================
-- DMARCConsole -- full installation schema
--
-- DMARCConsole is free software licensed under the GNU Affero General
-- Public License v3.0 (AGPLv3). See the LICENSE file in this repository.
--
-- This file creates the complete DMARCConsole database structure for a
-- fresh install. Create an empty database and a user with full rights on
-- it first, then apply this file followed by seed.sql:
--
--   mysql -u <user> -p <database> < db/schema.sql
--   mysql -u <user> -p <database> < db/seed.sql
--
-- Upgrades between releases do not use this file; they apply the numbered
-- migrations in db/migrations/ in order.
-- ============================================================================

/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;
/*!40103 SET @OLD_TIME_ZONE=@@TIME_ZONE */;
/*!40103 SET TIME_ZONE='+00:00' */;
/*!40014 SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0 */;
/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;
/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;
/*!40111 SET @OLD_SQL_NOTES=@@SQL_NOTES, SQL_NOTES=0 */;

--
-- Table structure for table `admin_activity_log`
--

DROP TABLE IF EXISTS `admin_activity_log`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `admin_activity_log` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `admin_id` int(11) NOT NULL,
  `action` varchar(100) NOT NULL,
  `target_type` enum('domain','recipient','admin','system','report') NOT NULL,
  `target_id` int(11) DEFAULT NULL,
  `target_identifier` varchar(255) DEFAULT NULL,
  `details` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`details`)),
  `ip_address` varchar(45) DEFAULT NULL,
  `user_agent` text DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_admin_id` (`admin_id`),
  KEY `idx_action` (`action`),
  KEY `idx_target` (`target_type`,`target_id`),
  KEY `idx_created_at` (`created_at`),
  CONSTRAINT `admin_activity_log_ibfk_1` FOREIGN KEY (`admin_id`) REFERENCES `admin_users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `admin_notifications`
--

DROP TABLE IF EXISTS `admin_notifications`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `admin_notifications` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `admin_id` int(11) NOT NULL,
  `title` varchar(255) NOT NULL,
  `message` text NOT NULL,
  `type` enum('info','success','warning','error','system') DEFAULT 'info',
  `action_url` varchar(255) DEFAULT NULL,
  `action_text` varchar(100) DEFAULT NULL,
  `is_read` tinyint(1) DEFAULT 0,
  `read_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_admin_id` (`admin_id`),
  KEY `idx_is_read` (`is_read`),
  KEY `idx_created_at` (`created_at`),
  CONSTRAINT `admin_notifications_ibfk_1` FOREIGN KEY (`admin_id`) REFERENCES `admin_users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `admin_settings`
--

DROP TABLE IF EXISTS `admin_settings`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `admin_settings` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `setting_key` varchar(100) NOT NULL,
  `setting_value` text DEFAULT NULL,
  `setting_type` enum('string','integer','boolean','json') DEFAULT 'string',
  `description` text DEFAULT NULL,
  `is_editable` tinyint(1) DEFAULT 1,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `setting_key` (`setting_key`),
  KEY `idx_key` (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `admin_users`
--

DROP TABLE IF EXISTS `admin_users`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `admin_users` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `username` varchar(50) NOT NULL,
  `email` varchar(255) NOT NULL,
  `password_hash` varchar(255) NOT NULL,
  `mfa_secret` varchar(32) DEFAULT NULL,
  `mfa_enabled` tinyint(1) DEFAULT 0,
  `mfa_backup_codes` text DEFAULT NULL,
  `role` enum('super_admin','admin','reporter') DEFAULT 'admin',
  `permissions` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`permissions`)),
  `first_name` varchar(100) DEFAULT NULL,
  `last_name` varchar(100) DEFAULT NULL,
  `is_active` tinyint(1) DEFAULT 1,
  `must_change_password` tinyint(1) NOT NULL DEFAULT 0,
  `session_version` int(11) NOT NULL DEFAULT 0,
  `deleted_at` datetime DEFAULT NULL,
  `last_login` timestamp NULL DEFAULT NULL,
  `last_login_ip` varchar(45) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `notification_preferences` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`notification_preferences`)),
  PRIMARY KEY (`id`),
  UNIQUE KEY `username` (`username`),
  UNIQUE KEY `email` (`email`),
  KEY `idx_username` (`username`),
  KEY `idx_email` (`email`),
  KEY `idx_active` (`is_active`),
  KEY `idx_deleted_at` (`deleted_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `dmarc_dns_status`
--

DROP TABLE IF EXISTS `dmarc_dns_status`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `dmarc_dns_status` (
  `dom_id` int(10) unsigned NOT NULL,
  `spf_rec` text DEFAULT NULL,
  `spf_status` tinyint(1) DEFAULT NULL,
  `dkim_rec` text DEFAULT NULL,
  `dkim_status` tinyint(1) DEFAULT NULL,
  `dmarc_rec` text DEFAULT NULL,
  `dmarc_policy` varchar(50) DEFAULT NULL,
  `dmarc_status` tinyint(1) DEFAULT NULL,
  `tlsrpt_rec` text DEFAULT NULL,
  `tlsrpt_status` tinyint(1) DEFAULT NULL,
  `mtasts_rec` text DEFAULT NULL,
  `mtasts_status` tinyint(1) DEFAULT NULL,
  `dns_status` tinyint(1) DEFAULT NULL,
  `dns_last_checked` datetime DEFAULT NULL,
  PRIMARY KEY (`dom_id`),
  KEY `idx_dns_status` (`dns_status`),
  KEY `idx_last_checked` (`dns_last_checked`),
  KEY `idx_cust_dns_status` (`dns_status`),
  CONSTRAINT `fk_dns_status_domain` FOREIGN KEY (`dom_id`) REFERENCES `dmarc_domains` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `dmarc_domains`
--

DROP TABLE IF EXISTS `dmarc_domains`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `dmarc_domains` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `fqdn` varchar(255) NOT NULL,
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `created_time` datetime NOT NULL,
  `updated_time` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `fqdn` (`fqdn`),
  KEY `idx_fqdn` (`fqdn`),
  KEY `idx_active` (`active`),
  KEY `idx_fqdn_active` (`fqdn`,`active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `dmarc_recipient_domains`
--

DROP TABLE IF EXISTS `dmarc_recipient_domains`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `dmarc_recipient_domains` (
  `recipient_id` int(10) unsigned NOT NULL,
  `domain_id` int(10) unsigned NOT NULL,
  PRIMARY KEY (`recipient_id`,`domain_id`),
  KEY `idx_domain_id` (`domain_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `dmarc_recipients`
--

DROP TABLE IF EXISTS `dmarc_recipients`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `dmarc_recipients` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `enabled` tinyint(1) NOT NULL DEFAULT 1,
  `email` varchar(64) DEFAULT NULL,
  `recipient_name` varchar(255) DEFAULT NULL,
  `report_frequency` enum('daily','weekly') DEFAULT 'weekly',
  `email_verification_token` varchar(255) DEFAULT NULL,
  `email_verification_expires_at` datetime DEFAULT NULL,
  `email_verified_at` datetime DEFAULT NULL,
  `verified` tinyint(1) NOT NULL DEFAULT 0,
  `created_time` datetime NOT NULL,
  `updated_time` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_email` (`email`),
  KEY `idx_cust_enabled` (`enabled`),
  KEY `idx_verification_token` (`email_verification_token`),
  KEY `idx_verified_status` (`verified`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `dmarc_reports`
--

DROP TABLE IF EXISTS `dmarc_reports`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `dmarc_reports` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `domain_id` int(10) unsigned NOT NULL,
  `begin_time` datetime NOT NULL,
  `end_time` datetime NOT NULL,
  `loaded_time` datetime NOT NULL,
  `org` varchar(255) NOT NULL,
  `external_id` varchar(255) NOT NULL,
  `email` varchar(255) NOT NULL,
  `extra_contact_info` varchar(255) DEFAULT NULL,
  `error_string` text DEFAULT NULL,
  `policy_adkim` varchar(20) DEFAULT NULL,
  `policy_aspf` varchar(20) DEFAULT NULL,
  `policy_p` varchar(20) DEFAULT NULL,
  `policy_sp` varchar(20) DEFAULT NULL,
  `policy_np` varchar(20) DEFAULT NULL,
  `policy_pct` varchar(20) DEFAULT NULL,
  `policy_fo` varchar(20) DEFAULT NULL,
  `seen` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `org_time_id_u` (`domain_id`,`begin_time`,`org`,`external_id`),
  KEY `begin_time` (`begin_time`),
  KEY `end_time` (`end_time`),
  KEY `org` (`org`,`begin_time`),
  CONSTRAINT `fk_reports_domain` FOREIGN KEY (`domain_id`) REFERENCES `dmarc_domains` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `dmarc_rptrecords`
--

DROP TABLE IF EXISTS `dmarc_rptrecords`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `dmarc_rptrecords` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `report_id` int(10) unsigned NOT NULL,
  `ip` varbinary(16) NOT NULL,
  `rcount` int(10) unsigned NOT NULL,
  `disposition` tinyint(3) unsigned NOT NULL,
  `reason` text DEFAULT NULL,
  `dkim_auth` text DEFAULT NULL,
  `dkim_auth_all` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`dkim_auth_all`)),
  `spf_auth` text DEFAULT NULL,
  `spf_auth_all` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`spf_auth_all`)),
  `dkim_align` tinyint(3) unsigned NOT NULL,
  `spf_align` tinyint(3) unsigned NOT NULL,
  `envelope_to` varchar(255) DEFAULT NULL,
  `envelope_from` varchar(255) DEFAULT NULL,
  `header_from` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `report_id` (`report_id`),
  KEY `ip` (`ip`),
  CONSTRAINT `fk_rptrecords_report` FOREIGN KEY (`report_id`) REFERENCES `dmarc_reports` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `forensic_reports`
--

DROP TABLE IF EXISTS `forensic_reports`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `forensic_reports` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `domain_id` int(10) unsigned DEFAULT NULL,
  `message_id` varchar(255) DEFAULT NULL,
  `loaded_time` datetime NOT NULL,
  `arrival_date` datetime DEFAULT NULL,
  `source_ip` varchar(45) DEFAULT NULL,
  `reported_domain` varchar(255) DEFAULT NULL,
  `original_mail_from` varchar(255) DEFAULT NULL,
  `original_rcpt_to` varchar(255) DEFAULT NULL,
  `subject` varchar(512) DEFAULT NULL,
  `auth_results` text DEFAULT NULL,
  `auth_failure` varchar(100) DEFAULT NULL,
  `feedback_type` varchar(100) DEFAULT NULL,
  `user_agent` varchar(255) DEFAULT NULL,
  `delivery_result` varchar(100) DEFAULT NULL,
  `raw_headers` text DEFAULT NULL,
  `raw_feedback` text DEFAULT NULL,
  `seen` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `message_id_u` (`message_id`),
  KEY `domain_id` (`domain_id`),
  KEY `loaded_time` (`loaded_time`),
  CONSTRAINT `fk_forensic_domain` FOREIGN KEY (`domain_id`) REFERENCES `dmarc_domains` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `tlsrpt_policies`
--

DROP TABLE IF EXISTS `tlsrpt_policies`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `tlsrpt_policies` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `report_id` int(10) unsigned NOT NULL,
  `policy_type` varchar(50) NOT NULL,
  `policy_domain` varchar(255) NOT NULL,
  `mx_host` varchar(255) DEFAULT NULL,
  `sending_mta_ip` varchar(45) DEFAULT NULL,
  `successful_session_count` int(10) unsigned NOT NULL DEFAULT 0,
  `failed_session_count` int(10) unsigned NOT NULL DEFAULT 0,
  `failure_details_count` int(10) unsigned NOT NULL DEFAULT 0,
  `failure_details` text DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `report_id` (`report_id`),
  CONSTRAINT `fk_tlsrpt_policies_report` FOREIGN KEY (`report_id`) REFERENCES `tlsrpt_reports` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `tlsrpt_reports`
--

DROP TABLE IF EXISTS `tlsrpt_reports`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `tlsrpt_reports` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `domain_id` int(10) unsigned DEFAULT NULL,
  `domain` varchar(255) NOT NULL,
  `org_name` varchar(255) NOT NULL,
  `report_id` varchar(255) NOT NULL,
  `contact_email` varchar(255) DEFAULT NULL,
  `begin_time` datetime NOT NULL,
  `end_time` datetime NOT NULL,
  `loaded_time` datetime NOT NULL,
  `raw_json` mediumtext NOT NULL,
  `seen` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `org_report_u` (`org_name`,`report_id`),
  KEY `domain_id` (`domain_id`),
  KEY `begin_time` (`begin_time`),
  KEY `loaded_time` (`loaded_time`),
  CONSTRAINT `fk_tlsrpt_domain` FOREIGN KEY (`domain_id`) REFERENCES `dmarc_domains` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;

--
-- Table structure for table `site_assets`
--

CREATE TABLE `site_assets` (
  `asset_key` varchar(50) NOT NULL,
  `mime_type` varchar(100) NOT NULL,
  `data` mediumblob NOT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`asset_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `api_tokens` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(100) NOT NULL,
  `token_hash` char(64) NOT NULL,
  `created_at` datetime NOT NULL,
  `last_used_at` datetime DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `token_hash` (`token_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Table structure for table `admin_password_resets`
--
-- Emailed password-reset tokens (forgot-password flow). Only the
-- SHA-256 hash of each token is stored; tokens are single-use
-- (used_at) and expire after one hour by default.

CREATE TABLE `admin_password_resets` (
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

--
-- Table structure for table `admin_password_reset_attempts`
--
-- Rate-limit ledger for password-reset requests. Identifiers are
-- stored hashed and every request is recorded (matching account or
-- not), so the limiter cannot be used to enumerate accounts. Rows
-- older than a day are pruned by the application.

CREATE TABLE `admin_password_reset_attempts` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `identifier_hash` char(64) NOT NULL,
  `ip_address` varchar(45) NOT NULL,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_identifier_created` (`identifier_hash`, `created_at`),
  KEY `idx_ip_created` (`ip_address`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;
/*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;
/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
/*!40111 SET SQL_NOTES=@OLD_SQL_NOTES */;
