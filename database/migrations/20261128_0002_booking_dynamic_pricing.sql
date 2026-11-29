SET NAMES utf8mb4;

SET @has_online_price := (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='counselor_services' AND column_name='online_price_cents');
SET @ddl := IF(@has_online_price=0, 'ALTER TABLE `counselor_services` ADD COLUMN `online_price_cents` int unsigned NULL DEFAULT NULL COMMENT ''线上/电话项目价；空=使用项目默认价'' AFTER `price_cents`', 'SELECT 1');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @has_offline_price := (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='counselor_services' AND column_name='offline_price_cents');
SET @ddl := IF(@has_offline_price=0, 'ALTER TABLE `counselor_services` ADD COLUMN `offline_price_cents` int unsigned NULL DEFAULT NULL COMMENT ''面对面项目价；空=使用项目默认价'' AFTER `online_price_cents`', 'SELECT 1');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @has_slot_price := (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='counselor_slots' AND column_name='price_cents');
SET @ddl := IF(@has_slot_price=0, 'ALTER TABLE `counselor_slots` ADD COLUMN `price_cents` int unsigned NULL DEFAULT NULL COMMENT ''该排班固定价；优先于门店和动态价'' AFTER `service_id`', 'SELECT 1');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

CREATE TABLE IF NOT EXISTS `counselor_stores` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `counselor_id` int unsigned NOT NULL,
  `store_id` int unsigned NOT NULL,
  `is_default` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_counselor_store` (`counselor_id`,`store_id`),
  KEY `k_store` (`store_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `counselor_stores` (`counselor_id`,`store_id`,`is_default`,`created_at`)
SELECT `id`,`store_id`,1,NOW() FROM `counselors` WHERE `store_id`>0;

CREATE TABLE IF NOT EXISTS `counselor_store_services` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `counselor_id` int unsigned NOT NULL,
  `store_id` int unsigned NOT NULL,
  `service_id` int unsigned NOT NULL,
  `price_cents` int unsigned NULL DEFAULT NULL,
  `created_at` datetime NULL,
  `updated_at` datetime NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_store_service` (`counselor_id`,`store_id`,`service_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `booking_calendar_days` (
  `date` date NOT NULL,
  `day_class` varchar(16) NOT NULL DEFAULT 'workday' COMMENT 'workday/weekend/holiday',
  `name` varchar(80) NULL,
  `updated_at` datetime NULL,
  PRIMARY KEY (`date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `booking_price_rules` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `counselor_id` int unsigned NOT NULL,
  `name` varchar(80) NOT NULL DEFAULT '',
  `service_id` int unsigned NOT NULL DEFAULT 0 COMMENT '0=全部已关联项目',
  `store_id` int unsigned NOT NULL DEFAULT 0 COMMENT '0=不限门店；线上固定为0',
  `method` varchar(12) NOT NULL DEFAULT 'all' COMMENT 'all/online/offline',
  `day_class` varchar(16) NOT NULL DEFAULT 'any' COMMENT 'any/workday/weekend/holiday',
  `weekday` tinyint unsigned NOT NULL DEFAULT 0 COMMENT '0=不限；1-7=周一至周日',
  `start_date` date NULL,
  `end_date` date NULL,
  `start_time` time NULL,
  `end_time` time NULL,
  `rule_type` varchar(16) NOT NULL DEFAULT 'fixed' COMMENT 'fixed/percent_off',
  `value_cents` int unsigned NOT NULL DEFAULT 0,
  `percent_off` tinyint unsigned NOT NULL DEFAULT 0 COMMENT '1-99',
  `purpose` varchar(12) NOT NULL DEFAULT 'normal' COMMENT 'normal/promo；promo仅工作日',
  `priority` int NOT NULL DEFAULT 0,
  `status` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime NULL,
  `updated_at` datetime NULL,
  PRIMARY KEY (`id`),
  KEY `k_scope` (`counselor_id`,`status`,`purpose`,`service_id`,`store_id`,`method`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `member_weekly_promos` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `member_id` int unsigned NOT NULL,
  `week_start` date NOT NULL COMMENT '服务日期所在自然周，周一',
  `booking_id` int unsigned NOT NULL,
  `status` varchar(12) NOT NULL DEFAULT 'held' COMMENT 'held/consumed',
  `hold_expires_at` datetime NULL,
  `consumed_at` datetime NULL,
  `created_at` datetime NULL,
  `updated_at` datetime NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_member_week` (`member_id`,`week_start`),
  KEY `k_booking` (`booking_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @has_member_id := (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='bookings' AND column_name='member_id');
SET @ddl := IF(@has_member_id=0, 'ALTER TABLE `bookings` ADD COLUMN `member_id` int unsigned NULL AFTER `counselor_id`', 'SELECT 1');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @has_slot_store := (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='bookings' AND column_name='slot_store_id');
SET @ddl := IF(@has_slot_store=0, 'ALTER TABLE `bookings` ADD COLUMN `slot_store_id` int unsigned NOT NULL DEFAULT 0 AFTER `prefer_slot`', 'SELECT 1');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @has_hold_expiry := (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='bookings' AND column_name='hold_expires_at');
SET @ddl := IF(@has_hold_expiry=0, 'ALTER TABLE `bookings` ADD COLUMN `hold_expires_at` datetime NULL COMMENT ''未支付固定时段临时占位截止时间'' AFTER `pay_status`', 'SELECT 1');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @has_price_snapshot := (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='bookings' AND column_name='price_snapshot');
SET @ddl := IF(@has_price_snapshot=0, 'ALTER TABLE `bookings` ADD COLUMN `price_snapshot` JSON NULL AFTER `rule_snapshot`', 'SELECT 1');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @has_hold_index := (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='bookings' AND index_name='idx_slot_hold');
SET @ddl := IF(@has_hold_index=0, 'ALTER TABLE `bookings` ADD KEY `idx_slot_hold` (`counselor_id`,`prefer_date`,`status`,`pay_status`,`hold_expires_at`)', 'SELECT 1');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @has_member_index := (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='bookings' AND index_name='idx_member');
SET @ddl := IF(@has_member_index=0, 'ALTER TABLE `bookings` ADD KEY `idx_member` (`member_id`)', 'SELECT 1');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @has_order_table := (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='wechat_pay_orders');
SET @has_order_expiry := (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='wechat_pay_orders' AND column_name='expires_at');
SET @ddl := IF(@has_order_table>0 AND @has_order_expiry=0, 'ALTER TABLE `wechat_pay_orders` ADD COLUMN `expires_at` datetime NULL AFTER `status`', 'SELECT 1');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @has_order_snapshot := (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='wechat_pay_orders' AND column_name='price_snapshot');
SET @ddl := IF(@has_order_table>0 AND @has_order_snapshot=0, 'ALTER TABLE `wechat_pay_orders` ADD COLUMN `price_snapshot` JSON NULL AFTER `expires_at`', 'SELECT 1');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @has_expiry_index := (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='wechat_pay_orders' AND index_name='k_expiry');
SET @ddl := IF(@has_order_table>0 AND @has_expiry_index=0, 'ALTER TABLE `wechat_pay_orders` ADD KEY `k_expiry` (`status`,`expires_at`)', 'SELECT 1');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

CREATE TABLE IF NOT EXISTS `wechat_refund_orders` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `out_refund_no` varchar(64) NOT NULL,
  `pay_order_id` int unsigned NOT NULL,
  `booking_id` int unsigned NOT NULL DEFAULT 0,
  `refund_id` varchar(64) NULL,
  `amount_cents` int unsigned NOT NULL,
  `total_cents` int unsigned NOT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'processing' COMMENT 'processing/success/closed/abnormal',
  `reason` varchar(160) NULL,
  `operator_id` int unsigned NULL,
  `created_at` datetime NULL,
  `updated_at` datetime NULL,
  `success_at` datetime NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_out_refund_no` (`out_refund_no`),
  UNIQUE KEY `uk_refund_id` (`refund_id`),
  KEY `k_pay_order` (`pay_order_id`,`status`),
  KEY `k_booking` (`booking_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
