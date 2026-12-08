ALTER TABLE `{{prefix}}sales_order`
  ADD COLUMN `settlement_customer_id` int unsigned NOT NULL DEFAULT 0 COMMENT '开单时确认的结算主客户' AFTER `customer_id`,
  ADD INDEX `idx_tenant_bill_subject_date` (`tenant_id`, `settlement_customer_id`, `datetimesingle`);

UPDATE `{{prefix}}sales_order` o
JOIN `{{prefix}}customer_report` r ON r.tenant_id = o.tenant_id AND r.id = o.source_id
SET o.settlement_customer_id = r.main_customer_id
WHERE o.source_type = 'customer_report';
