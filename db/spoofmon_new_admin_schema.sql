-- phpMyAdmin SQL Dump
-- version 5.2.2
-- https://www.phpmyadmin.net/
--
-- Host: localhost
-- Generation Time: Aug 01, 2025 at 08:25 PM
-- Server version: 10.11.13-MariaDB-0ubuntu0.24.04.1
-- PHP Version: 8.3.6

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Database: `spoofmon`
--
CREATE DATABASE IF NOT EXISTS `spoofmon` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
USE `spoofmon`;

-- --------------------------------------------------------

--
-- Table structure for table `admin_activity_log`
--

CREATE TABLE `admin_activity_log` (
  `id` int(11) NOT NULL,
  `admin_id` int(11) NOT NULL,
  `action` varchar(100) NOT NULL,
  `target_type` enum('customer','domain','recipient','package','admin','system') NOT NULL,
  `target_id` int(11) DEFAULT NULL,
  `target_identifier` varchar(255) DEFAULT NULL,
  `details` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`details`)),
  `ip_address` varchar(45) DEFAULT NULL,
  `user_agent` text DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `admin_notifications`
--

CREATE TABLE `admin_notifications` (
  `id` int(11) NOT NULL,
  `admin_id` int(11) NOT NULL,
  `title` varchar(255) NOT NULL,
  `message` text NOT NULL,
  `type` enum('info','success','warning','error','system') DEFAULT 'info',
  `action_url` varchar(255) DEFAULT NULL,
  `action_text` varchar(100) DEFAULT NULL,
  `is_read` tinyint(1) DEFAULT 0,
  `read_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `admin_quick_actions`
--

CREATE TABLE `admin_quick_actions` (
  `id` int(11) NOT NULL,
  `admin_id` int(11) NOT NULL,
  `action_type` varchar(50) NOT NULL,
  `action_data` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`action_data`)),
  `label` varchar(100) NOT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `admin_sessions`
--

CREATE TABLE `admin_sessions` (
  `session_id` varchar(128) NOT NULL,
  `admin_id` int(11) NOT NULL,
  `ip_address` varchar(45) NOT NULL,
  `user_agent` text DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  `expires_at` timestamp NOT NULL,
  `is_active` tinyint(1) DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `admin_settings`
--

CREATE TABLE `admin_settings` (
  `id` int(11) NOT NULL,
  `setting_key` varchar(100) NOT NULL,
  `setting_value` text DEFAULT NULL,
  `setting_type` enum('string','integer','boolean','json') DEFAULT 'string',
  `description` text DEFAULT NULL,
  `is_editable` tinyint(1) DEFAULT 1,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `admin_stripe_log`
--

CREATE TABLE `admin_stripe_log` (
  `id` int(11) NOT NULL,
  `admin_id` int(11) DEFAULT NULL,
  `action` varchar(100) NOT NULL,
  `stripe_object_type` varchar(50) NOT NULL,
  `stripe_object_id` varchar(255) DEFAULT NULL,
  `local_object_id` int(11) DEFAULT NULL,
  `request_data` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`request_data`)),
  `response_data` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`response_data`)),
  `success` tinyint(1) DEFAULT 0,
  `error_message` text DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `admin_users`
--

CREATE TABLE `admin_users` (
  `id` int(11) NOT NULL,
  `username` varchar(50) NOT NULL,
  `email` varchar(255) NOT NULL,
  `password_hash` varchar(255) NOT NULL,
  `role` enum('super_admin','admin','support','readonly') DEFAULT 'admin',
  `permissions` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`permissions`)),
  `first_name` varchar(100) DEFAULT NULL,
  `last_name` varchar(100) DEFAULT NULL,
  `is_active` tinyint(1) DEFAULT 1,
  `last_login` timestamp NULL DEFAULT NULL,
  `last_login_ip` varchar(45) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `dmarc_billing_history`
--

CREATE TABLE `dmarc_billing_history` (
  `id` int(10) UNSIGNED NOT NULL,
  `cust_id` int(10) UNSIGNED NOT NULL,
  `package_id` int(10) UNSIGNED DEFAULT NULL,
  `transaction_id` varchar(255) DEFAULT NULL,
  `amount` decimal(10,2) DEFAULT NULL,
  `billing_date` datetime DEFAULT NULL,
  `status` varchar(50) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `dmarc_customers`
--

CREATE TABLE `dmarc_customers` (
  `id` int(10) UNSIGNED NOT NULL,
  `firstname` varchar(255) NOT NULL,
  `lastname` varchar(255) NOT NULL,
  `company` varchar(255) NOT NULL,
  `email` varchar(255) NOT NULL,
  `password` varchar(255) NOT NULL,
  `pkgID` int(10) UNSIGNED DEFAULT NULL,
  `stripe_customer_id` varchar(255) DEFAULT NULL,
  `status` tinyint(1) NOT NULL DEFAULT 0,
  `email_verification_link` varchar(255) DEFAULT NULL,
  `email_verified_at` datetime DEFAULT NULL,
  `email_new` varchar(255) DEFAULT NULL,
  `password_reset_token` varchar(255) DEFAULT NULL,
  `password_reset_expires_at` datetime DEFAULT NULL,
  `mfa_secret` text DEFAULT NULL,
  `mfa_enabled` tinyint(1) NOT NULL DEFAULT 0,
  `mfa_backup_codes` text DEFAULT NULL,
  `last_report_date` datetime DEFAULT NULL,
  `subscription_expires_at` datetime DEFAULT NULL,
  `subscription_status` enum('active','canceled','past_due','unpaid','expired') DEFAULT 'active',
  `manually_managed` tinyint(1) DEFAULT 0,
  `admin_notes` text DEFAULT NULL,
  `last_admin_action` timestamp NULL DEFAULT NULL,
  `last_admin_id` int(11) DEFAULT NULL,
  `last_subscription_check` datetime DEFAULT NULL,
  `created_time` datetime NOT NULL,
  `updated_time` datetime NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `dmarc_dns_status`
--

CREATE TABLE `dmarc_dns_status` (
  `dom_id` int(10) UNSIGNED NOT NULL,
  `cust_id` int(10) UNSIGNED NOT NULL,
  `spf_rec` text DEFAULT NULL,
  `spf_status` tinyint(1) DEFAULT NULL,
  `dkim_rec` text DEFAULT NULL,
  `dkim_status` tinyint(1) DEFAULT NULL,
  `dmarc_rec` text DEFAULT NULL,
  `dmarc_policy` varchar(50) DEFAULT NULL,
  `dmarc_status` tinyint(1) DEFAULT NULL,
  `dns_status` tinyint(1) DEFAULT NULL,
  `dns_last_checked` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `dmarc_domains`
--

CREATE TABLE `dmarc_domains` (
  `id` int(10) UNSIGNED NOT NULL,
  `cust_id` int(10) UNSIGNED DEFAULT NULL,
  `fqdn` varchar(255) NOT NULL,
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `created_time` datetime NOT NULL,
  `updated_time` datetime NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `dmarc_packages`
--

CREATE TABLE `dmarc_packages` (
  `id` int(10) UNSIGNED NOT NULL,
  `name` varchar(255) NOT NULL,
  `description` text DEFAULT NULL,
  `cost` decimal(10,2) NOT NULL,
  `yearly_cost` decimal(10,2) DEFAULT 0.00,
  `stripe_product_id` varchar(255) DEFAULT NULL,
  `stripe_price_id` varchar(255) DEFAULT NULL,
  `stripe_yearly_price_id` varchar(255) DEFAULT NULL,
  `stripe_last_sync` timestamp NULL DEFAULT NULL,
  `stripe_sync_status` enum('pending','synced','error') DEFAULT 'pending',
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `admin_only` tinyint(1) DEFAULT 0,
  `retention_days` int(11) NOT NULL DEFAULT 30,
  `max_domains` int(11) NOT NULL DEFAULT 1,
  `max_recipients` int(11) NOT NULL DEFAULT 1,
  `report_frequency` varchar(50) NOT NULL DEFAULT 'weekly',
  `on_demand` tinyint(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `dmarc_reports`
--

CREATE TABLE `dmarc_reports` (
  `id` int(10) UNSIGNED NOT NULL,
  `domain_id` int(10) UNSIGNED NOT NULL,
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
  `seen` tinyint(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `dmarc_rptrecords`
--

CREATE TABLE `dmarc_rptrecords` (
  `id` int(10) UNSIGNED NOT NULL,
  `report_id` int(10) UNSIGNED NOT NULL,
  `ip` varbinary(16) NOT NULL,
  `rcount` int(10) UNSIGNED NOT NULL,
  `disposition` tinyint(3) UNSIGNED NOT NULL,
  `reason` text DEFAULT NULL,
  `dkim_auth` text DEFAULT NULL,
  `spf_auth` text DEFAULT NULL,
  `dkim_align` tinyint(3) UNSIGNED NOT NULL,
  `spf_align` tinyint(3) UNSIGNED NOT NULL,
  `envelope_to` varchar(255) DEFAULT NULL,
  `envelope_from` varchar(255) DEFAULT NULL,
  `header_from` varchar(255) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `dmarc_sessions`
--

CREATE TABLE `dmarc_sessions` (
  `session_id` varchar(255) NOT NULL,
  `session_data` mediumtext DEFAULT NULL,
  `last_accessed` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `dmarc_subscriptions`
--

CREATE TABLE `dmarc_subscriptions` (
  `id` int(10) UNSIGNED NOT NULL,
  `cust_id` int(10) UNSIGNED NOT NULL,
  `stripe_subscription_id` varchar(255) NOT NULL,
  `stripe_customer_id` varchar(255) DEFAULT NULL,
  `status` varchar(50) DEFAULT NULL,
  `current_period_start` datetime DEFAULT NULL,
  `current_period_end` datetime DEFAULT NULL,
  `cancel_at_period_end` tinyint(1) DEFAULT NULL,
  `trial_end` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `dmarc_subscription_log`
--

CREATE TABLE `dmarc_subscription_log` (
  `id` int(11) NOT NULL,
  `customer_id` int(10) UNSIGNED NOT NULL,
  `old_status` varchar(50) DEFAULT NULL,
  `new_status` varchar(50) DEFAULT NULL,
  `action_taken` varchar(255) DEFAULT NULL,
  `stripe_subscription_id` varchar(255) DEFAULT NULL,
  `expires_at` datetime DEFAULT NULL,
  `processed_by` enum('webhook','cron','manual') DEFAULT 'webhook',
  `created_at` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `dmarc_userdomains`
--

CREATE TABLE `dmarc_userdomains` (
  `domain_id` int(10) UNSIGNED NOT NULL,
  `user_id` int(10) UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `dmarc_users`
--

CREATE TABLE `dmarc_users` (
  `id` int(10) UNSIGNED NOT NULL,
  `cust_id` int(10) UNSIGNED NOT NULL,
  `level` smallint(5) UNSIGNED NOT NULL DEFAULT 10,
  `enabled` tinyint(1) NOT NULL DEFAULT 1,
  `password` varchar(255) DEFAULT NULL,
  `email` varchar(64) DEFAULT NULL,
  `recipient_name` varchar(255) DEFAULT NULL,
  `report_frequency` enum('daily','weekly') DEFAULT 'weekly',
  `email_verification_token` varchar(255) DEFAULT NULL,
  `email_verification_expires_at` datetime DEFAULT NULL,
  `email_verified_at` datetime DEFAULT NULL,
  `verified` tinyint(1) NOT NULL DEFAULT 0,
  `key` varchar(64) DEFAULT NULL,
  `session` int(10) UNSIGNED NOT NULL DEFAULT 0,
  `created_time` datetime NOT NULL,
  `updated_time` datetime NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Indexes for dumped tables
--

--
-- Indexes for table `admin_activity_log`
--
ALTER TABLE `admin_activity_log`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_admin_id` (`admin_id`),
  ADD KEY `idx_action` (`action`),
  ADD KEY `idx_target` (`target_type`,`target_id`),
  ADD KEY `idx_created_at` (`created_at`);

--
-- Indexes for table `admin_notifications`
--
ALTER TABLE `admin_notifications`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_admin_id` (`admin_id`),
  ADD KEY `idx_is_read` (`is_read`),
  ADD KEY `idx_created_at` (`created_at`);

--
-- Indexes for table `admin_quick_actions`
--
ALTER TABLE `admin_quick_actions`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_admin_id` (`admin_id`);

--
-- Indexes for table `admin_sessions`
--
ALTER TABLE `admin_sessions`
  ADD PRIMARY KEY (`session_id`),
  ADD KEY `idx_admin_id` (`admin_id`),
  ADD KEY `idx_expires` (`expires_at`),
  ADD KEY `idx_active` (`is_active`);

--
-- Indexes for table `admin_settings`
--
ALTER TABLE `admin_settings`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `setting_key` (`setting_key`),
  ADD KEY `idx_key` (`setting_key`);

--
-- Indexes for table `admin_stripe_log`
--
ALTER TABLE `admin_stripe_log`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_admin_id` (`admin_id`),
  ADD KEY `idx_action` (`action`),
  ADD KEY `idx_stripe_object` (`stripe_object_type`,`stripe_object_id`),
  ADD KEY `idx_success` (`success`),
  ADD KEY `idx_created_at` (`created_at`);

--
-- Indexes for table `admin_users`
--
ALTER TABLE `admin_users`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `username` (`username`),
  ADD UNIQUE KEY `email` (`email`),
  ADD KEY `idx_username` (`username`),
  ADD KEY `idx_email` (`email`),
  ADD KEY `idx_active` (`is_active`);

--
-- Indexes for table `dmarc_billing_history`
--
ALTER TABLE `dmarc_billing_history`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `transaction_id` (`transaction_id`),
  ADD KEY `idx_cust_id` (`cust_id`),
  ADD KEY `idx_package_id` (`package_id`),
  ADD KEY `idx_billing_date` (`billing_date`),
  ADD KEY `idx_status` (`status`),
  ADD KEY `idx_cust_billing_date` (`cust_id`,`billing_date`);

--
-- Indexes for table `dmarc_customers`
--
ALTER TABLE `dmarc_customers`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `email` (`email`),
  ADD KEY `idx_email` (`email`),
  ADD KEY `idx_stripe_customer` (`stripe_customer_id`),
  ADD KEY `idx_status` (`status`),
  ADD KEY `idx_email_status` (`email`,`status`),
  ADD KEY `idx_package` (`pkgID`),
  ADD KEY `idx_subscription_check` (`last_subscription_check`,`stripe_customer_id`),
  ADD KEY `idx_subscription_expires` (`subscription_expires_at`,`subscription_status`),
  ADD KEY `idx_manually_managed` (`manually_managed`,`status`);

--
-- Indexes for table `dmarc_dns_status`
--
ALTER TABLE `dmarc_dns_status`
  ADD PRIMARY KEY (`dom_id`,`cust_id`),
  ADD KEY `idx_cust_id` (`cust_id`),
  ADD KEY `idx_dns_status` (`dns_status`),
  ADD KEY `idx_last_checked` (`dns_last_checked`),
  ADD KEY `idx_cust_dns_status` (`cust_id`,`dns_status`);

--
-- Indexes for table `dmarc_domains`
--
ALTER TABLE `dmarc_domains`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `fqdn` (`fqdn`),
  ADD KEY `idx_fqdn` (`fqdn`),
  ADD KEY `idx_active` (`active`),
  ADD KEY `idx_fqdn_active` (`fqdn`,`active`),
  ADD KEY `idx_cust_id` (`cust_id`);

--
-- Indexes for table `dmarc_packages`
--
ALTER TABLE `dmarc_packages`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_active` (`active`),
  ADD KEY `idx_stripe_price` (`stripe_price_id`),
  ADD KEY `idx_stripe_yearly_price` (`stripe_yearly_price_id`),
  ADD KEY `idx_admin_only` (`admin_only`),
  ADD KEY `idx_stripe_sync_status` (`stripe_sync_status`);

--
-- Indexes for table `dmarc_reports`
--
ALTER TABLE `dmarc_reports`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `org_time_id_u` (`domain_id`,`begin_time`,`org`,`external_id`),
  ADD KEY `begin_time` (`begin_time`),
  ADD KEY `end_time` (`end_time`),
  ADD KEY `org` (`org`,`begin_time`);

--
-- Indexes for table `dmarc_rptrecords`
--
ALTER TABLE `dmarc_rptrecords`
  ADD PRIMARY KEY (`id`),
  ADD KEY `report_id` (`report_id`),
  ADD KEY `ip` (`ip`);

--
-- Indexes for table `dmarc_sessions`
--
ALTER TABLE `dmarc_sessions`
  ADD PRIMARY KEY (`session_id`),
  ADD KEY `idx_last_accessed` (`last_accessed`);

--
-- Indexes for table `dmarc_subscriptions`
--
ALTER TABLE `dmarc_subscriptions`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `stripe_subscription_id` (`stripe_subscription_id`),
  ADD KEY `idx_cust_id` (`cust_id`),
  ADD KEY `idx_stripe_subscription` (`stripe_subscription_id`),
  ADD KEY `idx_status` (`status`),
  ADD KEY `idx_cust_status` (`cust_id`,`status`),
  ADD KEY `idx_period_end` (`current_period_end`);

--
-- Indexes for table `dmarc_subscription_log`
--
ALTER TABLE `dmarc_subscription_log`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_customer_created` (`customer_id`,`created_at`),
  ADD KEY `idx_stripe_sub` (`stripe_subscription_id`),
  ADD KEY `idx_processed_by` (`processed_by`,`created_at`);

--
-- Indexes for table `dmarc_userdomains`
--
ALTER TABLE `dmarc_userdomains`
  ADD PRIMARY KEY (`domain_id`,`user_id`),
  ADD KEY `idx_user_id` (`user_id`);

--
-- Indexes for table `dmarc_users`
--
ALTER TABLE `dmarc_users`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_cust_id` (`cust_id`),
  ADD KEY `idx_email` (`email`),
  ADD KEY `idx_cust_enabled` (`cust_id`,`enabled`),
  ADD KEY `idx_verification_token` (`email_verification_token`),
  ADD KEY `idx_verified_status` (`verified`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `admin_activity_log`
--
ALTER TABLE `admin_activity_log`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `admin_notifications`
--
ALTER TABLE `admin_notifications`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `admin_quick_actions`
--
ALTER TABLE `admin_quick_actions`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `admin_settings`
--
ALTER TABLE `admin_settings`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `admin_stripe_log`
--
ALTER TABLE `admin_stripe_log`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `admin_users`
--
ALTER TABLE `admin_users`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `dmarc_billing_history`
--
ALTER TABLE `dmarc_billing_history`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `dmarc_customers`
--
ALTER TABLE `dmarc_customers`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `dmarc_domains`
--
ALTER TABLE `dmarc_domains`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `dmarc_packages`
--
ALTER TABLE `dmarc_packages`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `dmarc_reports`
--
ALTER TABLE `dmarc_reports`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `dmarc_rptrecords`
--
ALTER TABLE `dmarc_rptrecords`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `dmarc_subscriptions`
--
ALTER TABLE `dmarc_subscriptions`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `dmarc_subscription_log`
--
ALTER TABLE `dmarc_subscription_log`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `dmarc_users`
--
ALTER TABLE `dmarc_users`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- Constraints for dumped tables
--

--
-- Constraints for table `admin_activity_log`
--
ALTER TABLE `admin_activity_log`
  ADD CONSTRAINT `admin_activity_log_ibfk_1` FOREIGN KEY (`admin_id`) REFERENCES `admin_users` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `admin_notifications`
--
ALTER TABLE `admin_notifications`
  ADD CONSTRAINT `admin_notifications_ibfk_1` FOREIGN KEY (`admin_id`) REFERENCES `admin_users` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `admin_quick_actions`
--
ALTER TABLE `admin_quick_actions`
  ADD CONSTRAINT `admin_quick_actions_ibfk_1` FOREIGN KEY (`admin_id`) REFERENCES `admin_users` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `admin_sessions`
--
ALTER TABLE `admin_sessions`
  ADD CONSTRAINT `admin_sessions_ibfk_1` FOREIGN KEY (`admin_id`) REFERENCES `admin_users` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `admin_stripe_log`
--
ALTER TABLE `admin_stripe_log`
  ADD CONSTRAINT `admin_stripe_log_ibfk_1` FOREIGN KEY (`admin_id`) REFERENCES `admin_users` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `dmarc_billing_history`
--
ALTER TABLE `dmarc_billing_history`
  ADD CONSTRAINT `fk_billing_customer` FOREIGN KEY (`cust_id`) REFERENCES `dmarc_customers` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `fk_billing_package` FOREIGN KEY (`package_id`) REFERENCES `dmarc_packages` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `dmarc_customers`
--
ALTER TABLE `dmarc_customers`
  ADD CONSTRAINT `fk_customers_package` FOREIGN KEY (`pkgID`) REFERENCES `dmarc_packages` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `dmarc_dns_status`
--
ALTER TABLE `dmarc_dns_status`
  ADD CONSTRAINT `fk_dns_status_customer` FOREIGN KEY (`cust_id`) REFERENCES `dmarc_customers` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `fk_dns_status_domain` FOREIGN KEY (`dom_id`) REFERENCES `dmarc_domains` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `dmarc_domains`
--
ALTER TABLE `dmarc_domains`
  ADD CONSTRAINT `fk_domains_customer` FOREIGN KEY (`cust_id`) REFERENCES `dmarc_customers` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `dmarc_reports`
--
ALTER TABLE `dmarc_reports`
  ADD CONSTRAINT `fk_reports_domain` FOREIGN KEY (`domain_id`) REFERENCES `dmarc_domains` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `dmarc_rptrecords`
--
ALTER TABLE `dmarc_rptrecords`
  ADD CONSTRAINT `fk_rptrecords_report` FOREIGN KEY (`report_id`) REFERENCES `dmarc_reports` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `dmarc_subscriptions`
--
ALTER TABLE `dmarc_subscriptions`
  ADD CONSTRAINT `fk_subscriptions_customer` FOREIGN KEY (`cust_id`) REFERENCES `dmarc_customers` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `dmarc_subscription_log`
--
ALTER TABLE `dmarc_subscription_log`
  ADD CONSTRAINT `dmarc_subscription_log_ibfk_1` FOREIGN KEY (`customer_id`) REFERENCES `dmarc_customers` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `dmarc_userdomains`
--
ALTER TABLE `dmarc_userdomains`
  ADD CONSTRAINT `fk_userdomains_domain` FOREIGN KEY (`domain_id`) REFERENCES `dmarc_domains` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `fk_userdomains_user` FOREIGN KEY (`user_id`) REFERENCES `dmarc_users` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `dmarc_users`
--
ALTER TABLE `dmarc_users`
  ADD CONSTRAINT `fk_users_customer` FOREIGN KEY (`cust_id`) REFERENCES `dmarc_customers` (`id`) ON DELETE CASCADE;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
