<?php

declare(strict_types=1);

namespace app\api\jxc\logic;

use think\facade\Db;

/** 复杂期初的组成校验；只承接原事实，不产生新收付款或实物变动。 */
final class FinanceOpeningAssets
{
    public static function inventorySubjects(int $tenantId, string $keyword = '', int $page = 1): array
    {
        $query = self::inventoryQuery($tenantId);
        if ($keyword !== '') { $query->whereLike('s.sku_name|w.name', '%' . addcslashes($keyword, '%_\\') . '%'); }
        return $query->order('b.id')->page($page, 20)->select()->toArray();
    }

    public static function inventorySubject(int $tenantId, int $id, ?string $date = null, bool $lock = false): ?array
    {
        $row = self::inventoryQuery($tenantId)->where('b.id', $id)->lock($lock)->find();
        return $row ? self::atCutoff($tenantId, $row, $date, $lock) : null;
    }

    /** 与所有权威库存写入口的 SKU/仓库锁互斥，也覆盖尚未有库存余额的 SKU。 */
    public static function lockInventory(int $tenantId): void
    {
        Db::name('goods_sku')->where('tenant_id', $tenantId)->order('id')->lock(true)->select();
        Db::name('warehouse')->where('tenant_id', $tenantId)->order('id')->lock(true)->select();
        Db::name('warehouse_sku_balance')->where('tenant_id', $tenantId)->order('id')->lock(true)->select();
    }

    public static function stockAtCutoff(int $tenantId, ?string $date, bool $lock = false): array
    {
        $rows = Db::name('warehouse_sku_balance')->where('tenant_id', $tenantId)->order('id')->lock($lock)->select()->toArray();
        return array_map(static fn(array $row): array => self::atCutoff($tenantId, $row, $date, $lock), $rows);
    }

    /** @return array<int, string> */
    public static function inventoryNames(int $tenantId, array $ids): array
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (!$ids) { return []; }
        return array_column(
            self::inventoryQuery($tenantId)->whereIn('b.id', $ids)->select()->toArray(),
            'name',
            'id',
        );
    }

    private static function atCutoff(int $tenantId, array $row, ?string $date, bool $lock): array
    {
        $row['cutoff_qty'] = $row['on_hand_qty'];
        if ($date) {
            // 回退截点之后的净变动；晚录旧交付沿原事件日期，包含已售罄的 SKU。
            $flows = Db::name('stock_flow')->where('tenant_id', $tenantId)->where('warehouse_id', $row['warehouse_id'])
                ->where('sku_id', $row['sku_id'])->where('create_time', '>=', strtotime($date))->order('id')->lock($lock)->select()->toArray();
            foreach ($flows as $flow) {
                if (FinanceStockFactTime::resolve($tenantId, $flow, $lock) < strtotime($date)) { continue; }
                $delta = bcsub($flow['after_stock'], $flow['before_stock'], 4);
                $row['cutoff_qty'] = bcsub($row['cutoff_qty'], $delta, 4);
            }
        }
        return $row;
    }

    private static function inventoryQuery(int $tenantId): \think\db\Query
    {
        return Db::name('warehouse_sku_balance')->alias('b')
            ->join('warehouse w', 'w.id=b.warehouse_id AND w.tenant_id=b.tenant_id')
            ->join('goods_sku s', 's.id=b.sku_id AND s.tenant_id=b.tenant_id')
            ->where('b.tenant_id', $tenantId)
            ->field("b.id,b.warehouse_id,b.sku_id,b.base_unit_id,b.base_unit_name,b.on_hand_qty,b.version,CONCAT(w.name,' / ',s.sku_name) AS name");
    }

    public static function fields(string $category): array
    {
        $definitions = match ($category) {
            'equipment' => [['equipment_name', '什么设备（名称及必要规格）', 'text'], ['opening_balance_only', '只登记核实的未付余款，历史原价和已付不详', 'acknowledgement'], ['original_amount', '已确认购置金额', 'money'], ['price_adjustment', '有效价格调整（可负数）', 'signed_money'], ['paid_amount', '累计有效付款', 'money'], ['cancelled_amount', '已取消未付金额', 'money']],
            'equipment_refund' => [['equipment_reference', '原设备购置及退款依据', 'text']],
            'inventory' => [['inventory_entry', '库存录入方式', 'text'], ['warehouse_id', '仓库', 'id'], ['sku_id', '规格', 'id'], ['goods_id', '商品', 'id'], ['warehouse_name', '仓库名称', 'text'], ['sku_name', '规格名称', 'text'], ['base_unit_name', '基础单位', 'text'], ['quantity', '截点实物数量（基础单位）', 'quantity']],
            default => [],
        };
        return array_map(static fn(array $field): array => ['key' => $field[0], 'label' => $field[1], 'type' => $field[2], 'required' => !in_array($field[0], ['equipment_name', 'opening_balance_only', 'inventory_entry', 'warehouse_id', 'sku_id', 'goods_id', 'warehouse_name', 'sku_name', 'base_unit_name'], true)], $definitions);
    }

    public static function normalize(array $field, mixed $value): mixed
    {
        if (!is_string($value) || mb_strlen(trim($value)) > 200) { throw new \DomainException($field['label'] . '格式或长度不正确'); }
        $value = trim($value);
        if ($value === '') { return ''; }
        $type = $field['type'];
        if ($type === 'month' && !preg_match('/^(19|20)[0-9]{2}-(0[1-9]|1[0-2])$/D', $value)) { throw new \DomainException($field['label'] . '格式必须为 YYYY-MM'); }
        if (in_array($type, ['money', 'signed_money', 'quantity'], true)) {
            $scale = $type === 'quantity' ? 4 : 2;
            $sign = $type === 'signed_money' ? '-?' : '';
            if (!preg_match('/^' . $sign . '(0|[1-9][0-9]{0,11})(\.[0-9]{1,' . $scale . '})?$/D', $value)) { throw new \DomainException($field['label'] . '必须填写有效数字，最多' . $scale . '位小数'); }
            return bcadd($value, '0', $scale);
        }
        if (in_array($type, ['account', 'id'], true) && !preg_match('/^[1-9][0-9]{0,9}$/D', $value)) { throw new \DomainException('请选择有效资金账户'); }
        if ($type === 'acknowledgement' && $value !== 'confirmed') { throw new \DomainException('请明确核对到账与期初账户余额的关系'); }
        return $value;
    }

    public static function blockers(int $tenantId, array $item, ?string $activationDate): array
    {
        $category = $item['category']; $details = $item['details']; $amount = $item['amount'];
        $errors = [];
        if ($category === 'inventory' && (int)$item['subject_id'] === 0 && FinanceOpeningInventory::isFirst($details)
            && empty($details['_capture']['checked_stock_pair']) && ($details['quantity'] ?? '') !== '' && bccomp($details['quantity'], '0', 4) <= 0) {
            $errors[] = '首次实物数量须大于零；没有实物请移除这笔草稿并核对没有库存';
        }
        if (($details['_capture']['contract'] ?? null) === 2) {
            if (in_array($category, ['expense_payable', 'customer_refund', 'supplier_refund', 'expense_refund', 'equipment_refund'], true) && ($details['business_description'] ?? '') === '') { $errors[] = '请填写具体事项及必要期间，方便后续结清'; }
            if (in_array($category, ['customer_refund', 'supplier_refund', 'expense_refund', 'equipment_refund'], true) && ($details['refund_confirmed'] ?? '') !== 'confirmed') { $errors[] = '退款义务和金额尚未确认，请保留待核实'; }
        }
        $remainingOnly = $category === 'equipment' && ($details['opening_balance_only'] ?? '') === 'confirmed' && ($details['_capture']['contract'] ?? null) === 2;
        if ($category === 'equipment' && ($details['_capture']['contract'] ?? null) === 2 && ($details['equipment_name'] ?? '') === '') { $errors[] = '请填写设备名称，方便后续付款识别'; }
        foreach (self::fields($category) as $field) {
            if ($remainingOnly && in_array($field['key'], ['original_amount', 'price_adjustment', 'paid_amount', 'cancelled_amount'], true)) { continue; }
            $value = $details[$field['key']] ?? '';
            if (($field['required'] ?? true) && ($value === '' || $value === [])) { return $errors; }
        }
        if ($amount === null) { return $errors; }
        if ($category === 'equipment' && !$remainingOnly) {
            $remaining = bcsub(bcsub(bcadd($details['original_amount'], $details['price_adjustment'], 2), $details['paid_amount'], 2), $details['cancelled_amount'], 2);
            if (bccomp($remaining, $amount, 2) !== 0 || bccomp($remaining, '0', 2) < 0) { $errors[] = '剩余额度与购置金额、调整、已付和取消组成不一致'; }
        }
        if ($category === 'inventory') {
            if (bccomp($details['quantity'], '0', 4) === 0 && bccomp($amount, '0', 2) !== 0) { $errors[] = '零数量不能承接非零库存成本'; }
            if (bccomp($details['quantity'], '0', 4) > 0 && bccomp($amount, '0', 2) <= 0) { $errors[] = '非零库存须有已核实的历史总成本'; }
            $subject = $item['subject_snapshot'];
            if ($subject && FinanceOpeningInventory::isFirst($details) && (int)$item['subject_id'] === 0) { $errors = array_merge($errors, FinanceOpeningInventory::blockers($tenantId, $subject)); }
            elseif ($subject && bccomp($details['quantity'], $subject['cutoff_qty'], 4) !== 0) { $errors[] = '期初数量与启用截点库存不一致，须核对截点后来源流水'; }
        }
        return array_values(array_unique($errors));
    }
}
