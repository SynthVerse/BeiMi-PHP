-- 六类期初结构；旧开发数据按当前契约重建，不执行生产数据归并。
SET @opening_remark_exists = (SELECT COUNT(*) FROM information_schema.columns
  WHERE table_schema = DATABASE() AND table_name = '{{prefix}}finance_opening_item' AND column_name = 'remark');
SET @opening_remark_sql = IF(@opening_remark_exists = 0,
  'ALTER TABLE `{{prefix}}finance_opening_item` ADD COLUMN `remark` varchar(1000) NOT NULL DEFAULT '''' AFTER `evidence`',
  'SELECT 1');
PREPARE opening_remark_stmt FROM @opening_remark_sql;
EXECUTE opening_remark_stmt;
DEALLOCATE PREPARE opening_remark_stmt;

SET @opening_excluded_exists = (SELECT COUNT(*) FROM information_schema.columns
  WHERE table_schema = DATABASE() AND table_name = '{{prefix}}finance_preparation' AND column_name = 'excluded_business_reviewed');
SET @opening_excluded_sql = IF(@opening_excluded_exists > 0,
  'ALTER TABLE `{{prefix}}finance_preparation` DROP COLUMN `excluded_business_reviewed`',
  'SELECT 1');
PREPARE opening_excluded_stmt FROM @opening_excluded_sql;
EXECUTE opening_excluded_stmt;
DEALLOCATE PREPARE opening_excluded_stmt;
