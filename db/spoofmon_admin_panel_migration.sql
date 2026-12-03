-- =====================================================
-- SpoofMon Admin Panel Database Migration
-- =====================================================
-- This migration adds all admin functionality to an existing SpoofMon database
-- Run this on production servers that have the basic schema but need admin features
-- Created: August 1, 2025
-- Version: 1.0

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";

/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

-- =====================================================
-- ADMIN TABLES
-- =====================================================
-- These tables provide the complete admin panel functionality

-- Admin Users Table
-- Manages admin accounts with role-based permissions
CREATE TABLE IF NOT EXISTS `admin_users` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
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
  `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `username` (`username`),
  UNIQUE KEY `email` (`email`),
  KEY `idx_username` (`username`),
  KEY `idx_email` (`email`),
  KEY `idx_active` (`is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Admin Sessions Table
-- Manages admin session security and tracking
CREATE TABLE IF NOT EXISTS `admin_sessions` (
  `session_id` varchar(128) NOT NULL,
  `admin_id` int(11) NOT NULL,
  `ip_address` varchar(45) NOT NULL,
  `user_agent` text DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  `expires_at` timestamp NOT NULL,
  `is_active` tinyint(1) DEFAULT 1,
  PRIMARY KEY (`session_id`),
  KEY `idx_admin_id` (`admin_id`),
  KEY `idx_expires` (`expires_at`),
  KEY `idx_active` (`is_active`),
  CONSTRAINT `admin_sessions_ibfk_1` FOREIGN KEY (`admin_id`) REFERENCES `admin_users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Admin Activity Log Table
-- Comprehensive audit trail for all admin actions
CREATE TABLE IF NOT EXISTS `admin_activity_log` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `admin_id` int(11) NOT NULL,
  `action` varchar(100) NOT NULL,
  `target_type` enum('customer','domain','recipient','package','admin','system') NOT NULL,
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

-- Admin Settings Table
-- System-wide configuration settings
CREATE TABLE IF NOT EXISTS `admin_settings` (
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

-- Admin Quick Actions Table
-- Dashboard shortcuts and personalized actions
CREATE TABLE IF NOT EXISTS `admin_quick_actions` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `admin_id` int(11) NOT NULL,
  `action_type` varchar(50) NOT NULL,
  `action_data` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`action_data`)),
  `label` varchar(100) NOT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_admin_id` (`admin_id`),
  CONSTRAINT `admin_quick_actions_ibfk_1` FOREIGN KEY (`admin_id`) REFERENCES `admin_users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Admin Stripe Log Table
-- Track all Stripe API interactions for audit and debugging
CREATE TABLE IF NOT EXISTS `admin_stripe_log` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `admin_id` int(11) DEFAULT NULL,
  `action` varchar(100) NOT NULL,
  `stripe_object_type` varchar(50) NOT NULL,
  `stripe_object_id` varchar(255) DEFAULT NULL,
  `local_object_id` int(11) DEFAULT NULL,
  `request_data` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`request_data`)),
  `response_data` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`response_data`)),
  `success` tinyint(1) DEFAULT 0,
  `error_message` text DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_admin_id` (`admin_id`),
  KEY `idx_action` (`action`),
  KEY `idx_stripe_object` (`stripe_object_type`,`stripe_object_id`),
  KEY `idx_success` (`success`),
  KEY `idx_created_at` (`created_at`),
  CONSTRAINT `admin_stripe_log_ibfk_1` FOREIGN KEY (`admin_id`) REFERENCES `admin_users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Admin Notifications Table
-- System notifications and alerts for administrators
CREATE TABLE IF NOT EXISTS `admin_notifications` (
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

-- =====================================================
-- EXISTING TABLE MODIFICATIONS
-- =====================================================
-- These modifications add admin-related fields to existing tables

-- Add admin-only package flag (if not exists)
SET @sql = (SELECT IF(
    (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS 
     WHERE table_name = 'dmarc_packages' 
     AND column_name = 'admin_only' 
     AND table_schema = DATABASE()) > 0,
    'SELECT "Column admin_only already exists in dmarc_packages";',
    'ALTER TABLE dmarc_packages ADD COLUMN admin_only TINYINT(1) DEFAULT 0 AFTER active, ADD INDEX idx_admin_only (admin_only);'
));
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Add Stripe synchronization tracking to packages (if not exists)
SET @sql = (SELECT IF(
    (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS 
     WHERE table_name = 'dmarc_packages' 
     AND column_name = 'stripe_last_sync' 
     AND table_schema = DATABASE()) > 0,
    'SELECT "Column stripe_last_sync already exists in dmarc_packages";',
    'ALTER TABLE dmarc_packages 
     ADD COLUMN stripe_last_sync TIMESTAMP NULL DEFAULT NULL AFTER stripe_yearly_price_id,
     ADD COLUMN stripe_sync_status ENUM(''pending'', ''synced'', ''error'') DEFAULT ''pending'' AFTER stripe_last_sync,
     ADD INDEX idx_stripe_sync_status (stripe_sync_status);'
));
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Add admin tracking fields to customers (if not exists)
-- Note: manually_managed should already exist, but we'll check for admin fields
SET @sql = (SELECT IF(
    (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS 
     WHERE table_name = 'dmarc_customers' 
     AND column_name = 'admin_notes' 
     AND table_schema = DATABASE()) > 0,
    'SELECT "Admin fields already exist in dmarc_customers";',
    'ALTER TABLE dmarc_customers 
     ADD COLUMN admin_notes TEXT DEFAULT NULL AFTER manually_managed,
     ADD COLUMN last_admin_action TIMESTAMP NULL DEFAULT NULL AFTER admin_notes,
     ADD COLUMN last_admin_id INT DEFAULT NULL AFTER last_admin_action;'
));
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Add missing manually_managed field if it doesn't exist
SET @sql = (SELECT IF(
    (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS 
     WHERE table_name = 'dmarc_customers' 
     AND column_name = 'manually_managed' 
     AND table_schema = DATABASE()) > 0,
    'SELECT "Column manually_managed already exists in dmarc_customers";',
    'ALTER TABLE dmarc_customers 
     ADD COLUMN manually_managed TINYINT(1) DEFAULT 0 AFTER subscription_status,
     ADD INDEX idx_manually_managed (manually_managed, status);'
));
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- =====================================================
-- INITIAL ADMIN SETTINGS
-- =====================================================
-- Insert default admin settings

INSERT IGNORE INTO admin_settings (setting_key, setting_value, setting_type, description, is_editable) VALUES
('maintenance_mode', 'false', 'boolean', 'Enable maintenance mode to prevent new signups', 1),
('maintenance_message', 'We are currently performing system maintenance. New account registrations are temporarily disabled. Please check back soon!', 'string', 'Message shown during maintenance mode', 1),
('admin_session_timeout', '28800', 'integer', 'Admin session timeout in seconds (8 hours)', 1),
('activity_log_retention_days', '365', 'integer', 'Days to keep admin activity logs', 1),
('notification_retention_days', '90', 'integer', 'Days to keep admin notifications', 1),
('system_email', 'admin@example.com', 'string', 'System administrator email address', 1),
('site_name', 'DMARCConsole Admin Panel', 'string', 'Admin panel site name', 1),
('default_timezone', 'UTC', 'string', 'Default timezone for admin panel', 1),
('max_failed_login_attempts', '5', 'integer', 'Maximum failed login attempts before lockout', 1),
('login_lockout_duration', '900', 'integer', 'Login lockout duration in seconds (15 minutes)', 1);

-- =====================================================
-- COMPLETION MESSAGE
-- =====================================================

SELECT 
'✅ Admin Panel Migration Complete!' as 'STATUS',
'All admin tables and modifications have been applied successfully.' as 'MESSAGE',
'Next steps: Create admin users, configure settings, and test functionality.' as 'NEXT_STEPS';

COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
