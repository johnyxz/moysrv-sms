-- 1.4.0 adds the SMS login code table, its settings and three templates (admin alerts, login code). Idempotent: same statements as the end of install.mysql.sql
CREATE TABLE IF NOT EXISTS `#__kwtsms_otp` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `purpose` VARCHAR(16) NOT NULL DEFAULT '',
  `user_id` INT UNSIGNED NOT NULL DEFAULT 0,
  `phone_hash` CHAR(64) NOT NULL DEFAULT '',
  `ip` VARCHAR(45) NOT NULL DEFAULT '',
  `code_hash` CHAR(64) NOT NULL DEFAULT '',
  `expires` DATETIME NOT NULL,
  `tries` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  `used` TINYINT(1) NOT NULL DEFAULT 0,
  `locked_until` DATETIME NULL DEFAULT NULL,
  `created` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_phone_created` (`phone_hash`, `created`),
  KEY `idx_ip_created` (`ip`, `created`),
  KEY `idx_user_purpose` (`user_id`, `purpose`, `used`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `#__kwtsms_settings` (`setting_key`, `setting_value`, `autoload`) VALUES
('otp_expiry_minutes', '5', 0),
('otp_phone_per_hour', '5', 0),
('otp_ip_per_hour', '20', 0),
('otp_resend_seconds', '60', 0),
('otp_max_tries', '5', 0),
('otp_lockout_minutes', '15', 0),
('otp_user_per_day', '10', 0),
('otp_site_per_day', '200', 0);

-- Arabic login code shortened to stay 1 SMS part
INSERT IGNORE INTO `#__kwtsms_templates` (`template_key`, `lang`, `title`, `body`, `placeholders`, `enabled`) VALUES
('admin_user_registered', 'en', 'Admin: New User (English)', 'New user registered at {shop_name}: {user_name} ({username}).', '{user_name},{username},{shop_name}', 1),
('admin_user_registered', 'ar', 'Admin: New User (Arabic)', 'مستخدم جديد في {shop_name}: {user_name} ({username}).', '{user_name},{username},{shop_name}', 1),
('admin_order_new', 'en', 'Admin: New Order (English)', 'New order #{order_id} ({order_total}) from {customer_name} at {shop_name}.', '{customer_name},{order_id},{order_total},{shop_name}', 1),
('admin_order_new', 'ar', 'Admin: New Order (Arabic)', 'طلب جديد رقم #{order_id} بقيمة {order_total} من {customer_name} في {shop_name}.', '{customer_name},{order_id},{order_total},{shop_name}', 1),
('otp_code', 'en', 'Login Code (English)', 'Your {shop_name} verification code is {code}. It is valid for {minutes} minutes. Do not share it.', '{code},{minutes},{shop_name}', 1),
('otp_code', 'ar', 'Login Code (Arabic)', 'رمز التحقق في {shop_name}: {code}. صالح لمدة {minutes} دقائق، لا تشاركه.', '{code},{minutes},{shop_name}', 1);
