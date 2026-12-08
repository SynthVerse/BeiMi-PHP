-- 每个真实进货行只产生一个可追溯货源。预期采购用途与实际交货分别记录。
CREATE TABLE IF NOT EXISTS `{{prefix}}report_arrival_source` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` int unsigned NOT NULL,
  `warehouse_id` int unsigned NOT NULL,
  `sku_id` int unsigned NOT NULL,
  `supply_order_id` bigint unsigned DEFAULT NULL,
  `supply_line_id` bigint unsigned DEFAULT NULL,
  `arrival_id` bigint unsigned DEFAULT NULL,
  `arrival_line_id` bigint unsigned DEFAULT NULL,
  `source_sn` varchar(100) NOT NULL,
  `supplier_name` varchar(200) NOT NULL,
  `arrival_date` date NOT NULL,
  `received_quantity` decimal(18,4) NOT NULL,
  `remaining_quantity` decimal(18,4) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_report_arrival_supply_line` (`tenant_id`,`supply_line_id`),
  UNIQUE KEY `uk_report_arrival_finance_line` (`tenant_id`,`arrival_line_id`),
  KEY `idx_report_arrival_options` (`tenant_id`,`warehouse_id`,`sku_id`,`id`),
  KEY `idx_report_arrival_supply` (`tenant_id`,`supply_order_id`),
  KEY `idx_report_arrival_finance` (`tenant_id`,`arrival_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='已确认实际进货行的实物来源';

CREATE TABLE IF NOT EXISTS `{{prefix}}report_delivery_source` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` int unsigned NOT NULL,
  `delivery_event_id` int unsigned NOT NULL,
  `report_id` int unsigned NOT NULL,
  `report_item_id` int unsigned NOT NULL,
  `source_id` bigint unsigned NOT NULL COMMENT '0 表示没有具体进货单的库存',
  `quantity` decimal(18,4) NOT NULL,
  `base_unit_name` varchar(50) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_report_delivery_origin` (`tenant_id`,`delivery_event_id`,`report_item_id`,`source_id`),
  KEY `idx_report_delivery_origin_report` (`tenant_id`,`report_id`,`report_item_id`),
  KEY `idx_report_delivery_origin_arrival` (`tenant_id`,`source_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='实际交货的报货商品与进货来源及库存基础量';
