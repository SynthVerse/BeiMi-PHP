-- 库存差额改造前只读盘点。按目标库实际表前缀替换 {{prefix}}。
-- 按门店核实这些记录的真实业务依据后，再单独决定后续处理。
SELECT a.tenant_id, a.id AS attribution_id, a.sales_order_id, a.warehouse_id, a.sku_id,
       a.negative_qty, a.remaining_qty, a.cost_status, t.status AS todo_status
FROM `{{prefix}}negative_inventory_attribution` a
LEFT JOIN `{{prefix}}negative_inventory_todo` t ON t.tenant_id=a.tenant_id AND t.attribution_id=a.id
WHERE (a.cost_status='pending' AND a.remaining_qty=0 AND (t.id IS NULL OR t.status<>'open'))
   OR (a.remaining_qty>0 AND (t.id IS NULL OR t.status<>'open'))
ORDER BY a.tenant_id, a.id;

SELECT tenant_id, type, COUNT(*) AS pending_documents
FROM `{{prefix}}finance_document`
WHERE status='pending'
GROUP BY tenant_id, type ORDER BY tenant_id, type;

-- 老版在店铺回收时将这些账号统一停用。此结果不能推定回收前的启用状态。
SELECT t.id AS tenant_id, t.sn, COUNT(a.id) AS accounts_to_review
FROM `{{prefix}}tenant` t
LEFT JOIN `{{prefix}}tenant_admin` a ON a.tenant_id=t.id AND a.delete_time IS NULL
WHERE t.delete_time IS NOT NULL
GROUP BY t.id, t.sn ORDER BY t.id;
