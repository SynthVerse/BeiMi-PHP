ALTER TABLE `{{prefix}}order_goods`
  ADD COLUMN `purchase_intent` text DEFAULT NULL COMMENT '进货当时关联的报货商品明细快照';
