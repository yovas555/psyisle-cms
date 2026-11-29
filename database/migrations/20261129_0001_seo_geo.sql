SET NAMES utf8mb4;

SET @ddl := (SELECT IF(COUNT(*)=0, 'ALTER TABLE `articles` ADD COLUMN `seo_geo` text NULL COMMENT ''GEO 摘要与事实清单（AI 生成，管理员审核）'' AFTER `seo_description`', 'SELECT 1') FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='articles' AND column_name='seo_geo');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @ddl := (SELECT IF(COUNT(*)=0, 'ALTER TABLE `pages` ADD COLUMN `seo_geo` text NULL COMMENT ''GEO 摘要与事实清单（AI 生成，管理员审核）'' AFTER `seo_description`', 'SELECT 1') FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='pages' AND column_name='seo_geo');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @ddl := (SELECT IF(COUNT(*)=0, 'ALTER TABLE `services` ADD COLUMN `seo_geo` text NULL COMMENT ''GEO 摘要与事实清单（AI 生成，管理员审核）'' AFTER `seo_description`', 'SELECT 1') FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='services' AND column_name='seo_geo');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @ddl := (SELECT IF(COUNT(*)=0, 'ALTER TABLE `counselors` ADD COLUMN `seo_geo` text NULL COMMENT ''GEO 摘要与事实清单（AI 生成，管理员审核）'' AFTER `seo_description`', 'SELECT 1') FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='counselors' AND column_name='seo_geo');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
