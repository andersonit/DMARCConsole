-- Notification System Enhancement Migration
-- Run this to add notification preferences and settings

-- Add notification preferences column to admin_users table (check if exists first)
SELECT COUNT(*) INTO @col_exists FROM INFORMATION_SCHEMA.COLUMNS 
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admin_users' AND COLUMN_NAME = 'notification_preferences';

SET @sql = IF(@col_exists = 0, 
    'ALTER TABLE admin_users ADD COLUMN notification_preferences LONGTEXT DEFAULT NULL',
    'SELECT "Column already exists" as info');

PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Insert global notification settings
INSERT INTO admin_settings (setting_key, setting_value, setting_type, description, is_editable) VALUES
('global_notification_email', 'admin@example.com', 'string', 'Global email address for system notifications', 1),
('notifications_new_customer', '1', 'boolean', 'Send notifications for new customer registrations', 1),
('notifications_subscription_changes', '1', 'boolean', 'Send notifications for subscription changes', 1),
('notifications_system_errors', '1', 'boolean', 'Send notifications for system errors', 1),
('notifications_security_events', '1', 'boolean', 'Send notifications for security events', 1),
('notifications_contact_form', '1', 'boolean', 'Send notifications for contact form submissions', 1),
('notifications_daily_summaries', '0', 'boolean', 'Send daily system summary notifications', 1),
('notifications_domain_limits', '1', 'boolean', 'Send notifications when customers approach domain limits', 1)
ON DUPLICATE KEY UPDATE 
    description = VALUES(description),
    is_editable = VALUES(is_editable);

-- Update existing settings description if they exist
UPDATE admin_settings SET description = 'Enable email notifications globally' WHERE setting_key = 'enable_email_notifications';
