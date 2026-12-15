-- 收尾迁移保留升级链的其余历史步骤。仅移除首版已退出的专用结构。
DROP TABLE IF EXISTS `{{prefix}}tenant_invite`;
DROP TABLE IF EXISTS `{{prefix}}tenant_relation`;
DROP TABLE IF EXISTS `{{prefix}}employee_process`;
DROP TABLE IF EXISTS `{{prefix}}employee_permission`;
DROP TABLE IF EXISTS `{{prefix}}finance_employee_expense_revision`;
DROP TABLE IF EXISTS `{{prefix}}finance_employee_expense`;
DROP TABLE IF EXISTS `{{prefix}}finance_salary_revision`;
DROP TABLE IF EXISTS `{{prefix}}finance_salary_result`;
DROP TABLE IF EXISTS `{{prefix}}employee`;

DROP TABLE IF EXISTS `{{prefix}}customer_report_processing_group_process`;
DROP TABLE IF EXISTS `{{prefix}}fulfillment_ticket_control`;
DROP TABLE IF EXISTS `{{prefix}}fulfillment_paper_copy`;
DROP TABLE IF EXISTS `{{prefix}}fulfillment_print_log`;
DROP TABLE IF EXISTS `{{prefix}}work_process`;

SET @exists := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{{prefix}}purchase_plan_sheet' AND COLUMN_NAME = 'print_permission');
SET @ddl := IF(@exists > 0, 'ALTER TABLE `{{prefix}}purchase_plan_sheet` DROP COLUMN `print_permission`', 'SELECT 1');
PREPARE chengxing_single_owner_stmt FROM @ddl;
EXECUTE chengxing_single_owner_stmt;
DEALLOCATE PREPARE chengxing_single_owner_stmt;
