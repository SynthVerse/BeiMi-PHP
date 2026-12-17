<?php

declare(strict_types=1);

namespace app\api\jxc\logic;

use think\facade\Db;

final class FinanceHistoryStock
{
    public const FLOW = 'history_inventory';

    public static function quantity(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^(0|[1-9][0-9]{0,11})(\.[0-9]{1,4})?$/D', $value)) {
            throw new \DomainException('库存数量必须是最多四位小数的非负数字');
        }
        return bcadd($value, '0', 4);
    }

    public static function scope(int $tenant, array $params, int $goods): array
    {
        $warehouse = FinanceValue::id($params['warehouse_id'] ?? null);
        $sku = FinanceValue::id($params['sku_id'] ?? null);
        $scope = FinanceOpeningInventory::subject($tenant, ['warehouse_id' => $warehouse, 'sku_id' => $sku, 'goods_id' => $goods], true);
        if (!$scope || !$scope['base_unit_id']) {
            throw new \DomainException('请选择本门店的有效仓库、商品规格和库存单位');
        }
        $pair = ['tenant_id' => $tenant, 'warehouse_id' => $warehouse, 'sku_id' => $sku];
        $bal = Db::name('warehouse_sku_balance')->where($pair)->lock(true)->find();
        return $scope + ['subject_id' => (int)($bal['id'] ?? 0), 'subject_name' => $scope['name'],
            'balance' => $bal, 'pair' => $pair];
    }

    public static function position(int $tenant, array $scope): array
    {
        $sources = $scope['subject_id'] ? Db::name('finance_opening_source')->where([
            'tenant_id' => $tenant, 'category' => 'inventory', 'subject_id' => $scope['subject_id'],
        ])->order('id')->select()->toArray() : [];
        $origins = Db::name('finance_cost_origin')->where(['tenant_id' => $tenant, 'sku_id' => $scope['sku_id']])
            ->whereLike('origin_key', 'opening:%')->select()->column('current_amount', 'origin_key');
        $quantity = '0.0000';
        $rows = [];
        foreach ($sources as $source) {
            $snapshot = FinanceValue::decode($source['source_snapshot']);
            $openingQuantity = (string)($snapshot['details']['quantity'] ?? '0');
            $quantity = bcadd($quantity, $openingQuantity, 4);
            if (bccomp($openingQuantity, '0', 4) === 0) {
                continue;
            }
            $origin = 'opening:' . $source['id'];
            $cost = array_key_exists($origin, $origins) ? $origins[$origin]
                : (array_key_exists('cost_total', $snapshot['details']) ? $snapshot['details']['cost_total'] : $source['amount']);
            $rows[] = ['id' => (int)$source['id'], 'source_id' => (int)$source['id'], 'reference' => 'o:' . $source['id'],
                'amount' => $openingQuantity, 'cost_total' => $cost, 'cost_status' => $cost === null ? 'pending' : 'confirmed',
                'business_date' => $snapshot['historical_date'] ?? null, 'remark' => $snapshot['remark'] ?? ''];
        }
        return ['rows' => $rows, 'recorded_amount' => $quantity, 'unit' => $scope['base_unit_name'],
            'cost_status' => in_array('pending', array_column($rows, 'cost_status'), true) ? 'pending' : 'confirmed'];
    }

    public static function movements(int $tenant, array $scope, string $start): array
    {
        $onHand = bcadd((string)($scope['balance']['on_hand_qty'] ?? '0'), '0', 4);
        $rows = Db::name('stock_flow')->where($scope['pair'])->where('order_type', '<>', self::FLOW)->order('id')->limit(5001)->select()->toArray();
        if (count($rows) > 5000) {
            throw new \DomainException('该仓库规格的历史流水超过一次核对范围');
        }
        $movements = [];
        $net = '0.0000';
        $events = Db::name('finance_cost_event')->where(['tenant_id' => $tenant, 'sku_id' => $scope['sku_id']])
            ->whereLike('reference', 'stock:%')->column('business_date', 'reference');
        foreach ($rows as $row) {
            $date = $events['stock:' . $row['id']] ?? date('Y-m-d', FinanceStockFactTime::resolve($tenant, $row));
            if ($date < $start) {
                continue;
            }
            $delta = bcsub($row['after_stock'], $row['before_stock'], 4);
            $net = bcadd($net, $delta, 4);
            $movements[] = ['key' => 'stock:' . $row['id'], 'date' => $date, 'category' => $row['order_type'], 'amount' => $delta,
                'document_id' => (int)$row['order_id'], 'purpose' => '库存增减'];
        }
        $startOnHand = bcsub($onHand, $net, 4);
        return ['current_amount' => $onHand, 'base_amount' => $startOnHand, 'movements' => $movements,
            'has_unconfirmed' => false, 'balance_version' => (int)($scope['balance']['version'] ?? 0)];
    }

    public static function blocker(int $tenant, array $scope, array $input, array $position, string $delta, string $current): string
    {
        $sign = bccomp($delta, '0', 4);
        if ($input['mode'] === 'cost') {
            return self::chooseSource($position['rows'], $input['source_id']) ? '' : '请选择需要补充成本的已登记存货记录';
        }
        if ($sign !== 0) {
            $goodsTotal = Db::name('goods')->where(['tenant_id' => $tenant, 'id' => $scope['goods_id']])->value('stock');
            $balanceTotal = Db::name('warehouse_sku_balance')->where(['tenant_id' => $tenant, 'goods_id' => $scope['goods_id']])->sum('on_hand_qty');
            if (bccomp((string)($goodsTotal ?? '0'), (string)$balanceTotal, 4) !== 0) {
                return '该商品还有未分配到仓库规格的库存，请先核对原库存来源';
            }
            // 盘点已把当天的差异确认为真实库存。先修正引起重复的盘点，再补起点。
            $confirmedCount = Db::name('finance_cost_event')->where(['tenant_id' => $tenant, 'sku_id' => $scope['sku_id']])
                ->where('event_type', 'count')->whereRaw("CAST(JSON_UNQUOTE(JSON_EXTRACT(snapshot,'$.warehouse_id')) AS UNSIGNED)=?", [$scope['warehouse_id']])->count();
            if ($confirmedCount) {
                return '该仓库规格已有正式盘点，请先从原盘点记录核对差额，避免重复调整库存';
            }
        }
        if ($sign >= 0) {
            return '';
        }
        $source = self::chooseSource($position['rows'], $input['source_id']);
        if (!$source || bccomp($source['amount'], ltrim($delta, '-'), 4) < 0) {
            return '请指定要更正的原存货记录，单次更正不能超过该记录数量';
        }
        if (Db::name('finance_cost_event')->where(['tenant_id' => $tenant, 'sku_id' => $scope['sku_id']])
            ->whereIn('event_type', ['adjust', 'reestimate'])->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(snapshot,'$.origin'))=?", ['opening:' . $source['source_id']])->count()) {
            return '这笔存货已有单独的成本调整，请通过库存盘点及其成本更正核对后续数量差异';
        }
        if (bccomp(bcadd($current, $delta, 4), (string)($scope['balance']['reserved_qty'] ?? '0'), 4) < 0) {
            return '更正后无法满足现有预留或已出库数量，请先核对相关单据';
        }
        if ($source['cost_total'] !== null && $input['cost_total'] === null) {
            return '请填写更正后这笔存货的总成本';
        }
        return '';
    }

    public static function apply(int $tenant, string $start, array $scope, array $input, array $preview, int $audit): void
    {
        $delta = $preview['delta_amount'];
        $ledger = new FinanceCostLedger($tenant);
        $event = ['sku_id' => $scope['sku_id'], 'warehouse_id' => $scope['warehouse_id'], 'business_date' => $start,
            'snapshot' => ['history_record_id' => $audit, 'order_type' => self::FLOW]];
        if ($input['mode'] === 'cost') {
            $row = self::chooseSource(self::position($tenant, $scope)['rows'], $input['source_id']);
            $ledger->recordWithinTransaction($event + ['type' => 'adjust', 'reference' => 'history-cost:' . $audit,
                'origin' => 'opening:' . $row['source_id'], 'amount' => $input['cost_total']]);
            return;
        }
        $sign = bccomp($delta, '0', 4);
        if ($sign === 0) {
            return;
        }
        $physical = StockService::historyInventoryWithinTransaction($scope['warehouse_id'], $scope['goods_id'],
            $scope['sku_id'], $delta, $audit, $input['remark']);
        $revisedOrigin = null;
        if ($sign > 0) {
            $scope = self::scope($tenant, $input, $scope['goods_id']);
            FinanceHistory::addSource($tenant, $start, $scope, $input, $audit, 'inventory', $input['cost_total'] ?? '0.00',
                ['quantity' => $delta, 'cost_total' => $input['cost_total']],
                ['subject_snapshot' => array_intersect_key($scope, array_flip(['warehouse_id', 'sku_id', 'goods_id', 'base_unit_id', 'base_unit_name']))]);
        } else {
            $row = self::chooseSource(self::position($tenant, $scope)['rows'], $input['source_id']);
            $table = Db::name('finance_opening_source')->where(['tenant_id' => $tenant, 'id' => $row['source_id']]);
            $stored = $table->find();
            $snapshot = FinanceValue::decode($stored['source_snapshot']);
            $corrected = bcadd($row['amount'], $delta, 4);
            if (bccomp($corrected, '0', 4) === 0 && bccomp($input['cost_total'] ?? '0', '0', 2) !== 0) {
                throw new \DomainException('库存数量更正为零时总成本也须为零');
            }
            // 保留原始凭据金额和每次更正前的快照，投影采用最新已核实数量和成本。
            $snapshot['details']['quantity'] = $corrected;
            $snapshot['details']['cost_total'] = $input['cost_total'];
            $snapshot['last_history_record_id'] = $audit;
            $table->update(['source_snapshot' => FinanceValue::json($snapshot)]);
            $revisedOrigin = 'opening:' . $row['source_id'];
        }
        $result = $ledger->recordWithinTransaction($event + ['type' => 'opening_replay', 'reference' => 'history-stock:' . $audit,
            'revised_opening_origin' => $revisedOrigin]);
        if (bccomp($result['balance']['quantity'], $physical['after_on_hand_qty'], 4) !== 0) {
            throw new \DomainException('仓库库存与成本流水未能核对，请检查此前的盘点、进货和出库记录');
        }
        if ($sign > 0) {
            NegativeInventoryLogic::autoOffsetWithinTransaction($scope['warehouse_id'], $scope['sku_id'], $physical, $audit, self::FLOW, 'HIS-' . $audit);
            CustomerReportLogic::reconcilePendingStock($scope['warehouse_id'], $scope['sku_id']);
        }
    }

    private static function chooseSource(array $rows, int $source): ?array
    {
        if (!$source) {
            return count($rows) === 1 ? $rows[0] : null;
        }
        foreach ($rows as $row) {
            if ($row['source_id'] === $source) {
                return $row;
            }
        }
        return null;
    }
}
