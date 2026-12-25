CREATE TABLE IF NOT EXISTS `#__kwtsms_settings` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `setting_key` VARCHAR(100) NOT NULL,
  `setting_value` TEXT NOT NULL DEFAULT (''),
  `autoload` TINYINT(1) NOT NULL DEFAULT 0,
  `modified` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_setting_key` (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `#__kwtsms_settings` (`setting_key`, `setting_value`, `autoload`) VALUES
('gateway_enabled', '0', 1),
('gateway_configured', '0', 1),
('test_mode', '1', 1),
('debug_logging', '0', 1),
('log_retention_days', '30', 1),
('balance', '0', 1),
('senderids', '[]', 1),
('coverage', '[]', 0),
('last_sync', '', 0),
('api_username', '', 0),
('api_password', '', 0),
('sender_id', '', 0);

CREATE TABLE IF NOT EXISTS `#__kwtsms_messages` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `event_type` VARCHAR(50) NOT NULL DEFAULT '',
  `recipient` VARCHAR(20) NOT NULL DEFAULT '',
  `message` TEXT NOT NULL,
  `sender_id` VARCHAR(11) NOT NULL DEFAULT '',
  `test_mode` TINYINT(1) NOT NULL DEFAULT 0,
  `api_response` TEXT NOT NULL DEFAULT (''),
  `msg_id` VARCHAR(64) NOT NULL DEFAULT '',
  `points_charged` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `balance_after` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `status` VARCHAR(20) NOT NULL DEFAULT '',
  `created` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_event_type` (`event_type`),
  KEY `idx_created` (`created`),
  KEY `idx_msg_id` (`msg_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `#__kwtsms_logs` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `level` ENUM('debug','info','warning','error') NOT NULL DEFAULT 'info',
  `context` VARCHAR(50) NOT NULL DEFAULT '',
  `message` TEXT NOT NULL,
  `data` TEXT NOT NULL DEFAULT (''),
  `created` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_level` (`level`),
  KEY `idx_created` (`created`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `#__kwtsms_templates` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `template_key` VARCHAR(50) NOT NULL DEFAULT '',
  `lang` VARCHAR(5) NOT NULL DEFAULT 'en',
  `title` VARCHAR(100) NOT NULL DEFAULT '',
  `body` TEXT NOT NULL,
  `placeholders` TEXT NOT NULL DEFAULT (''),
  `enabled` TINYINT(1) NOT NULL DEFAULT 1,
  `modified` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_template_lang` (`template_key`, `lang`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `#__kwtsms_templates` (`template_key`, `lang`, `title`, `body`, `placeholders`, `enabled`) VALUES
('order_new', 'en', 'New Order (English)', 'Hi {customer_name}, your order #{order_id} for {order_total} has been received. Thank you for shopping at {shop_name}.', '{customer_name},{order_id},{order_total},{shop_name}', 1),
('order_new', 'ar', 'New Order (Arabic)', 'مرحبا {customer_name}، تم استلام طلبك رقم #{order_id} بقيمة {order_total}. شكرا للتسوق في {shop_name}.', '{customer_name},{order_id},{order_total},{shop_name}', 1),
('order_status_update', 'en', 'Order Status Update (English)', 'Hi {customer_name}, your order #{order_id} status has been updated to: {order_status}. {shop_name}', '{customer_name},{order_id},{order_status},{shop_name}', 1),
('order_status_update', 'ar', 'Order Status Update (Arabic)', 'مرحبا {customer_name}، تم تحديث حالة طلبك رقم #{order_id} الى: {order_status}. {shop_name}', '{customer_name},{order_id},{order_status},{shop_name}', 1),
('user_registration', 'en', 'User Registration (English)', 'Welcome {customer_name}! Your account has been created at {shop_name}. Thank you for joining us.', '{customer_name},{shop_name}', 1),
('user_registration', 'ar', 'User Registration (Arabic)', 'مرحبا {customer_name}! تم إنشاء حسابك في {shop_name}. شكرا لانضمامك إلينا.', '{customer_name},{shop_name}', 1);

-- 1.4.0 SMS login codes, admin alert templates. Same block as updates/mysql/1.4.0.sql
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
