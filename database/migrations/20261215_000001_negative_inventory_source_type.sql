-- 按业务事实记录新增库存差额的来源类型。已有来源的数量和审计不回写。
SET @negative_source_type_exists := (SELECT COUNT(1) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='{{prefix}}negative_inventory_attribution' AND COLUMN_NAME='source_type');
SET @negative_source_type_sql := IF(@negative_source_type_exists=0, 'ALTER TABLE `{{prefix}}negative_inventory_attribution` ADD COLUMN `source_type` varchar(32) NOT NULL DEFAULT '''' COMMENT ''库存差额业务来源类型'' AFTER `cost_status`', 'SELECT 1');
PREPARE negative_source_type_stmt FROM @negative_source_type_sql;
EXECUTE negative_source_type_stmt;
DEALLOCATE PREPARE negative_source_type_stmt;
