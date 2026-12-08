ALTER TABLE `{{prefix}}sales_order`
  ADD COLUMN `precision_mode` varchar(16) NOT NULL DEFAULT 'cents' AFTER `order_money`;
