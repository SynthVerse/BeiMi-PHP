ALTER TABLE `{{prefix}}finance_source`
  ADD COLUMN `order_bill_origin_id` bigint unsigned GENERATED ALWAYS AS (
    CASE `category`
      WHEN 'payable' THEN CAST(JSON_UNQUOTE(JSON_EXTRACT(snapshot, '$.arrival_line_id')) AS UNSIGNED)
      WHEN 'receivable' THEN CAST(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(snapshot, '$.sales_order_id')), JSON_UNQUOTE(JSON_EXTRACT(snapshot, '$.order_id'))) AS UNSIGNED)
    END
  ) STORED,
  ADD INDEX `idx_order_bill_origin` (`tenant_id`, `category`, `subject_id`, `order_bill_origin_id`);
