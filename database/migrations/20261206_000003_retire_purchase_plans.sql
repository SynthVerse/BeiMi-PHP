-- 采购计划已退出。独立进货、到货、供应商往来、库存及报货交付使用各自的单据和实物记录。
DROP TABLE IF EXISTS `{{prefix}}purchase_plan_action`, `{{prefix}}purchase_plan_hold`, `{{prefix}}purchase_plan_sheet`,
  `{{prefix}}purchase_plan_allocation`, `{{prefix}}purchase_plan_arrival`, `{{prefix}}purchase_plan_source`,
  `{{prefix}}purchase_demand_coverage`, `{{prefix}}purchase_plan`;

SET @ddl := IF(EXISTS(SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='{{prefix}}purchase_batch' AND index_name='idx_purchase_batch_plan'),
  'ALTER TABLE `{{prefix}}purchase_batch` DROP INDEX `idx_purchase_batch_plan`', 'SELECT 1');
PREPARE retire_purchase_plan FROM @ddl;
EXECUTE retire_purchase_plan;
DEALLOCATE PREPARE retire_purchase_plan;

SET @ddl := IF(EXISTS(SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='{{prefix}}purchase_batch' AND column_name='plan_held_qty'),
  'ALTER TABLE `{{prefix}}purchase_batch` DROP COLUMN `plan_held_qty`', 'SELECT 1');
PREPARE retire_purchase_plan FROM @ddl;
EXECUTE retire_purchase_plan;
DEALLOCATE PREPARE retire_purchase_plan;

SET @ddl := IF(EXISTS(SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='{{prefix}}purchase_batch' AND column_name='purchase_plan_id'),
  'ALTER TABLE `{{prefix}}purchase_batch` DROP COLUMN `purchase_plan_id`', 'SELECT 1');
PREPARE retire_purchase_plan FROM @ddl;
EXECUTE retire_purchase_plan;
DEALLOCATE PREPARE retire_purchase_plan;
