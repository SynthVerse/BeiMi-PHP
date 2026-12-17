<?php

declare(strict_types=1);

namespace app\api\jxc\logic;

use app\common\logic\BaseLogic;
use think\facade\Db;

/** 真负库存最高权限待办与追加式处理动作。 */
final class NegativeInventoryLogic extends BaseLogic
{
    private const SCALE = 4;
    private const SOURCE_LABELS = [
        'sale_outbound' => '销售出库',
        'sale_correction' => '销售交付数量更正',
        'delivery' => '交付及运输损耗',
        'transport_loss' => '运输损耗',
        'purchase_return' => '采购退货',
        'inventory_count' => '盘点调整',
        'inventory_change' => '库存变动',
    ];

    /** 已确认实物退离新增的负现存量，保留单据与明细引用并进入既有最高权限待办。 */
    public static function purchaseReturnWithinTransaction(int $warehouse, int $goods, int $sku, array $movement, int $document, int $line, string $date): int
    {
        return self::registerPhysicalShortage($warehouse, $goods, $sku, $movement, $date, 'purchase_return',
            '采购实际退货 FIN-RET-' . $document . ' / 明细 #' . $line, '实际退离已确认，库存来源需核实', $line);
    }

    public static function inventoryCountWithinTransaction(int $warehouse, int $goods, int $sku, array $movement, int $document, string $date): int
    {
        return self::registerPhysicalShortage($warehouse, $goods, $sku, $movement, $date, 'inventory_count',
            '盘点截止差额 FIN-COUNT-' . $document . ' / SKU #' . $sku, '盘点差额已确认，后续出入库与负现存来源需核实', $document);
    }

    private static function registerPhysicalShortage(
        int $warehouse,
        int $goods,
        int $sku,
        array $movement,
        string $date,
        string $sourceType,
        string $reason,
        string $explanation,
        int $line,
        int $salesOrder = 0
    ): int
    {
        $before = bccomp($movement['before_on_hand_qty'], '0', 4) < 0 ? ltrim($movement['before_on_hand_qty'], '-') : '0';
        $after = bccomp($movement['after_on_hand_qty'], '0', 4) < 0 ? ltrim($movement['after_on_hand_qty'], '-') : '0';
        $quantity = $salesOrder > 0 ? $movement['negative_qty'] : bcsub($after, $before, 4);
        if (bccomp($quantity, '0', 4) <= 0) { return 0; }
        $now = time();
        $id = (int)Db::name('negative_inventory_attribution')->insertGetId(['tenant_id' => self::tenantId(),
            'delivery_item_id' => null, 'warehouse_id' => $warehouse, 'goods_id' => $goods, 'sku_id' => $sku,
            'negative_qty' => $quantity, 'remaining_qty' => $quantity, 'negative_amount' => '0.00', 'cost_status' => 'pending',
            'source_type' => $sourceType, 'reason' => $reason, 'source_line_id' => $line, 'sales_order_id' => $salesOrder,
            'before_available_qty' => $movement['before_available_qty'], 'outbound_qty' => bcsub($movement['before_on_hand_qty'], $movement['after_on_hand_qty'], 4),
            'threshold_explanation' => $explanation, 'threshold_confirmed' => 1,
            'resolution_status' => 'open', 'operator_id' => self::operatorId(), 'occurred_time' => strtotime($date), 'update_time' => $now]);
        if ($id <= 0 || Db::name('negative_inventory_todo')->insert(['tenant_id' => self::tenantId(), 'attribution_id' => $id,
            'status' => 'open', 'severity' => 'red', 'assignee_scope' => 'highest_privilege', 'create_time' => $now, 'update_time' => $now]) !== 1) {
            throw new \DomainException('实物变化未能建立负库存来源待办');
        }
        if ($salesOrder > 0) {
            $row = Db::name('negative_inventory_attribution')->where('tenant_id', self::tenantId())->where('id', $id)->find();
            $status = NegativeInventoryCosts::status($row);
            Db::name('negative_inventory_attribution')->where('tenant_id', self::tenantId())->where('id', $id)->update(['cost_status' => $status]);
            if ($status === 'pending') { SalesOrderLogic::markCostPendingWithinTransaction($salesOrder); }
        }
        return $id;
    }

    public static function directSale(int $warehouse, int $goods, int $sku, array $movement, string $date, int $order, int $line): void
    {
        self::registerPhysicalShortage($warehouse, $goods, $sku, $movement, $date, 'sale_outbound',
            '实际销售出库超过可用库存', '', $line, $order);
    }

    /** @return array{lists:array<int,array<string,mixed>>,count:int}|false */
    public static function todos(array $params = [], array $scope = []): array|false
    {
        self::clearError();
        if (!FinanceAccess::requireOperator()) {
            return false;
        }
        $status = trim((string)($params['status'] ?? 'open'));
        $attributionId = (int)($params['attribution_id'] ?? 0);
        $includeActions = in_array($params['include_actions'] ?? 0, [1, '1'], true);
        if ($includeActions && $attributionId <= 0) {
            self::setError('查看处理记录需要指定库存差额');
            return false;
        }
        $query = Db::name('negative_inventory_todo')->alias('todo')
            ->join('negative_inventory_attribution source', 'source.id=todo.attribution_id AND source.tenant_id=todo.tenant_id')
            ->leftJoin('sales_order sales', 'sales.id=source.sales_order_id'
                . ' AND sales.tenant_id=source.tenant_id AND sales.warehouse_id=source.warehouse_id')
            ->leftJoin('customer buyer', 'buyer.id=sales.customer_id AND buyer.tenant_id=source.tenant_id')
            ->leftJoin('customer payer', 'payer.id=sales.settlement_customer_id AND payer.tenant_id=source.tenant_id AND payer.parent_id=0')
            ->leftJoin('customer_report_item report_line', 'report_line.id=source.report_item_id'
                . ' AND report_line.tenant_id=source.tenant_id AND report_line.report_id=source.report_id'
                . ' AND report_line.warehouse_id=source.warehouse_id AND report_line.goods_id=source.goods_id'
                . ' AND report_line.sku_id=source.sku_id')
            ->leftJoin('customer_report report', 'report.id=report_line.report_id AND report.tenant_id=source.tenant_id')
            ->leftJoin('goods_sku sku', 'sku.id=source.sku_id AND sku.goods_id=source.goods_id AND sku.tenant_id=source.tenant_id')
            ->leftJoin('goods goods', 'goods.id=sku.goods_id AND goods.tenant_id=sku.tenant_id')
            ->leftJoin('warehouse warehouse', 'warehouse.id=source.warehouse_id AND warehouse.tenant_id=source.tenant_id')
            ->leftJoin('fulfillment_delivery_loss delivery_loss', 'delivery_loss.delivery_item_id=source.delivery_item_id'
                . ' AND delivery_loss.tenant_id=source.tenant_id AND delivery_loss.delivery_event_id=source.delivery_event_id'
                . ' AND delivery_loss.warehouse_id=source.warehouse_id AND delivery_loss.goods_id=source.goods_id'
                . ' AND delivery_loss.sku_id=source.sku_id')
            ->where('todo.tenant_id', self::tenantId());
        if ($scope) { $query->where($scope); }
        if ($attributionId > 0) {
            $query->where('todo.attribution_id', $attributionId);
        }
        if (in_array($status, ['open', 'closed'], true)) {
            $query->where('todo.status', $status);
        }
        $rows = $query->field('todo.id AS todo_id,todo.status AS todo_status,todo.severity,todo.assignee_scope,'
            . "source.id AS attribution_id,source.*,payer.id AS customer_id,payer.customer_name,IFNULL(sales.order_sn, '') AS order_sn,"
            . "COALESCE(NULLIF(TRIM(report_line.goods_name), ''), goods.name, '') AS goods_name,"
            . "COALESCE(NULLIF(TRIM(report_line.base_unit_name), ''), sku.base_unit_name, '') AS base_unit_name,"
            . "IFNULL(warehouse.name, '') AS warehouse_name,IFNULL(report.sn, '') AS report_sn,"
            . "COALESCE(NULLIF(report_line.delivery_customer_name,''),buyer.customer_name,'') AS delivery_customer_name,"
            . "report_line.goods_name AS report_goods_name,report_line.sku_name AS report_sku_name,"
            . "report_line.quality_snapshot AS report_quality,report_line.specification_snapshot AS report_specification,"
            . "sku.sku_code,sku.sku_name AS catalog_sku_name,goods.name AS catalog_goods_name,"
            . "sku.quality_label AS catalog_quality,sku.specification_label AS catalog_specification,delivery_loss.id AS loss_id")
            ->order('todo.id desc')->select()->toArray();
        $rows = array_map(self::presentTodo(...), $rows);
        if ($includeActions && $rows !== []) {
            $rows[0]['cost_sources'] = NegativeInventoryCosts::manualSources($attributionId);
            $rows[0]['actions'] = Db::name('negative_inventory_action')->where('tenant_id', self::tenantId())
                ->where('attribution_id', $attributionId)
                ->field('action_type,quantity,amount,reason,cost_status,action_time')
                ->order(['action_time' => 'asc', 'id' => 'asc'])->select()->toArray();
        }
        return ['lists' => $rows, 'count' => count($rows)];
    }

    private static function presentTodo(array $row): array
    {
        $sourceType = (string)($row['source_type'] ?? '');
        $sourceDocument = '';
        $reason = (string)$row['reason'];
        if (preg_match('~^采购实际退货 (FIN-RET-[1-9][0-9]*) / 明细 #[1-9][0-9]*$~uD', $reason, $match)) {
            $sourceType = $sourceType ?: 'purchase_return';
            $sourceDocument = $match[1];
        } elseif (preg_match('~^盘点截止差额 (FIN-COUNT-[1-9][0-9]*) / SKU #' . (int)$row['sku_id'] . '$~uD', $reason, $match)) {
            $sourceType = $sourceType ?: 'inventory_count';
            $sourceDocument = $match[1];
        } elseif ($sourceType === '' && $row['order_sn'] !== '' && $reason === '销售单实际交付重量录入更正') {
            $sourceType = 'sale_correction';
        } elseif ($sourceType === '' && (int)$row['loss_id'] > 0) {
            $sourceType = (int)$row['sales_order_id'] > 0 ? 'delivery' : 'transport_loss';
        } elseif ($sourceType === '' && $row['order_sn'] !== '' && (int)$row['delivery_item_id'] > 0) {
            $sourceType = 'sale_outbound';
        }

        $row['source_type'] = isset(self::SOURCE_LABELS[$sourceType]) ? $sourceType : 'inventory_change';
        $row['source_label'] = self::SOURCE_LABELS[$row['source_type']];
        $row['source_document_sn'] = $sourceDocument ?: ($row['order_sn'] ?: $row['report_sn']);
        $row['specification'] = self::skuDescription($row);
        unset($row['report_goods_name'], $row['report_sku_name'], $row['report_quality'], $row['report_specification'],
            $row['sku_code'], $row['catalog_sku_name'], $row['catalog_goods_name'],
            $row['catalog_quality'], $row['catalog_specification'], $row['loss_id']);
        return $row;
    }

    private static function skuDescription(array $row): string
    {
        foreach ([
            [$row['report_sku_name'], $row['report_goods_name'], $row['report_quality'], $row['report_specification']],
            [$row['catalog_sku_name'], $row['catalog_goods_name'], $row['catalog_quality'], $row['catalog_specification']],
        ] as [$skuName, $goodsName, $quality, $specification]) {
            $skuName = trim((string)$skuName);
            $goodsName = trim((string)$goodsName);
            if ($goodsName !== '') {
                $skuName = (string)preg_replace('~^' . preg_quote($goodsName, '~') . '(?:\s*[\-·/、]\s*)~u', '', $skuName);
            }
            if (!in_array($skuName, ['', $goodsName, '默认规格', '不分规格'], true)) {
                return $skuName;
            }
            $attributes = array_values(array_unique(array_filter(
                [trim((string)$quality), trim((string)$specification)], static fn(string $label): bool => $label !== ''
            )));
            if ($attributes !== []) {
                return implode(' / ', $attributes);
            }
        }
        return $row['sku_code'] === 'SKU-' . (int)$row['goods_id'] . '-BASE' ? '不分规格' : '';
    }

    /** @return array<string,mixed>|false */
    public static function resolve(array $params): array|false
    {
        self::clearError();
        if (!FinanceAccess::requireOperator()) {
            return false;
        }
        $id = (int)($params['id'] ?? 0);
        $action = trim((string)($params['action'] ?? ''));
        $idempotencyKey = trim((string)($params['idempotency_key'] ?? ''));
        $quantity = self::nonNegative((string)($params['quantity'] ?? '0'));
        $amount = self::money((string)($params['cost_amount'] ?? $params['amount'] ?? '0'));
        $reason = mb_substr(trim((string)($params['reason'] ?? '')), 0, 500);
        $costStatus = trim((string)($params['cost_status'] ?? 'confirmed'));
        if ($id <= 0 || $idempotencyKey === '' || mb_strlen($idempotencyKey) > 96
            || !in_array($action, ['wait_inbound', 'record_missing_inbound', 'inventory_writeoff', 'retain', 'verify_cost'], true)
            || $quantity === false || $amount === false || !in_array($costStatus, ['confirmed', 'pending'], true)) {
            self::setError('负库存处理参数不完整');
            return false;
        }
        if ($reason === '') {
            self::setError('负库存处理必须填写原因');
            return false;
        }
        if (in_array($action, ['record_missing_inbound', 'inventory_writeoff'], true)
            && bccomp($quantity, '0.0000', self::SCALE) <= 0) {
            self::setError('负库存补录或核销数量必须大于 0');
            return false;
        }
        if ($action === 'record_missing_inbound' && ((int)($params['vendor_id'] ?? 0) <= 0 || empty($params['business_date']))) {
            self::setError('请选择实际供应商和进货日期'); return false;
        }
        if ($action === 'record_missing_inbound' && bccomp($amount, '0.00', 2) <= 0) {
            self::setError('补录遗漏入库必须记录采购金额');
            return false;
        }
        if ($action === 'record_missing_inbound') {
            $costStatus = 'confirmed';
        }
        $treatment = $params['profit_treatment'] ?? ($costStatus === 'pending' ? 'defer' : 'include');
        $amountProvided = isset($params['cost_amount']) || isset($params['amount']);
        $zeroConfirmed = (string)($params['zero_cost_confirmed'] ?? '') === '1';
        $version = filter_var($params['version'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($version === false || is_bool($params['version'])) {
            self::setError('请重新读取最新库存差额版本'); return false;
        }
        $origin = trim((string)($params['cost_origin_key'] ?? ''));
        $vendor = (int)($params['vendor_id'] ?? 0);
        $date = (string)($params['business_date'] ?? '');
        if (!in_array($treatment, ['include','defer'], true)) { self::setError('请选择利润处理方式'); return false; }
        $fingerprint = hash('sha256', json_encode([
            'id' => $id,
            'action' => $action, 'profit_treatment' => $treatment, 'zero' => $zeroConfirmed, 'provided' => $amountProvided,
            'version' => $version, 'origin' => $origin, 'vendor' => $vendor, 'date' => $date,
            'quantity' => $quantity,
            'amount' => $amount,
            'reason' => $reason,
            'cost_status' => $costStatus,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        for ($attempt = 0; $attempt < 3; $attempt++) {
            try {
                $result = Db::transaction(static function () use (
                $id,
                $action,
                $idempotencyKey,
                $quantity,
                $amount,
                $reason,
                $costStatus,
                $fingerprint, $treatment, $version, $amountProvided, $zeroConfirmed, $origin, $vendor, $date
            ) {
                FinanceIntegration::lock();
                $existing = Db::name('negative_inventory_action')->where('tenant_id', self::tenantId())
                    ->where('idempotency_key', $idempotencyKey)->find();
                if ($existing) {
                    if (!hash_equals((string)$existing['request_fingerprint'], $fingerprint)) {
                        self::setError('同一幂等键不能提交不同的负库存处理事实');
                        return false;
                    }
                    return self::committedAction($existing);
                }
                $sourceRef = Db::name('negative_inventory_attribution')->where('tenant_id', self::tenantId())
                    ->where('id', $id)->field('id,warehouse_id,sku_id')->find();
                if (!$sourceRef) {
                    self::setError('负库存来源不存在');
                    return false;
                }
                if (!WarehouseSkuBalanceService::lockBalanceWithinTransaction(
                    (int)$sourceRef['warehouse_id'],
                    (int)$sourceRef['sku_id']
                )) {
                    self::setError('负库存来源的仓库 SKU 余额不存在');
                    throw new \RuntimeException('negative_inventory_balance_lock_failed');
                }
                $source = Db::name('negative_inventory_attribution')->where('tenant_id', self::tenantId())
                    ->where('id', $id)->lock(true)->find();
                if (!$source) {
                    self::setError('负库存来源不存在');
                    return false;
                }
                $replayed = Db::name('negative_inventory_action')->where('tenant_id', self::tenantId())
                    ->where('idempotency_key', $idempotencyKey)->lock(true)->find();
                if ($replayed) {
                    if (!hash_equals((string)$replayed['request_fingerprint'], $fingerprint)) {
                        self::setError('同一幂等键不能提交不同的负库存处理事实');
                        return false;
                    }
                    return self::committedAction($replayed);
                }
                if ((string)$source['resolution_status'] === 'resolved') {
                    self::setError('负库存已经处理完成，不能追加不同处理');
                    return false;
                }
                if ($version !== (int)$source['version']) {
                    self::setError('这条差额已有新的处理记录，请查看最新数量'); return false;
                }
                if (!isset($source['remaining_qty']) || self::nonNegative((string)$source['remaining_qty']) === false) {
                    self::setError('剩余数量待核实，请重新读取库存差额'); return false;
                }
                if ((int)$source['sales_order_id'] > 0 && !self::hasSalesLine($source)) {
                    self::setError('原销售单或出库行已失效，请重新核对原单'); return false;
                }
                $remaining = self::decimal((string)$source['remaining_qty']);
                if (in_array($action, ['record_missing_inbound', 'inventory_writeoff'], true)
                    && bccomp($quantity, $remaining, self::SCALE) > 0) {
                    self::setError('处理数量不能超过该来源剩余负库存');
                    return false;
                }
                if ($action !== 'verify_cost' && bccomp($remaining, '0', 4) === 0) {
                    self::setError('数量已补平，请核实成本'); return false;
                }
                if ($action === 'verify_cost' && (bccomp($remaining, '0', 4) > 0 || $treatment !== 'include')) {
                    self::setError('请先处理剩余库存差额'); return false;
                }
                $requiresAmount = ($action === 'verify_cost' && NegativeInventoryCosts::manualSources($id)) || ($action === 'inventory_writeoff' && $treatment === 'include' && $source['cost_status'] === 'pending');
                if ($requiresAmount && (!$amountProvided || (bccomp($amount, '0', 2) === 0 && !$zeroConfirmed))) {
                    self::setError('请填写实际成本，零成本请明确勾选并说明原因'); return false;
                }
                $before = $source;
                $now = time();
                $afterRemaining = $remaining;
                $nextStatus = (string)$source['resolution_status'];
                $nextCostStatus = (string)$source['cost_status'];
                if ($action === 'verify_cost') {
                    $nextCostStatus = NegativeInventoryCosts::verify($source, $origin, $amount, $idempotencyKey, $reason);
                    $source['profit_treatment'] = 'include';
                } elseif ($action === 'wait_inbound') {
                    $nextStatus = 'waiting_inbound';
                } elseif ($action === 'retain') {
                    $nextStatus = 'retained';
                } else {
                    if ($action === 'record_missing_inbound') {
                        NegativeInventoryCosts::receivePurchase($source, $quantity, $amount, $vendor, $date, $reason);
                    } else {
                        $movement = StockService::adjustNegativeWithinTransaction(
                            (int)$source['warehouse_id'], (int)$source['goods_id'], (int)$source['sku_id'], $quantity,
                            $id, $action, $reason, $treatment === 'include' && $amountProvided ? $amount : null,
                            NegativeInventoryCosts::destinations($source)
                        );
                        if ($movement === false) { throw new \RuntimeException('negative_inventory_adjustment_failed'); }
                    }
                    $afterRemaining = bcsub($remaining, $quantity, self::SCALE);
                    $nextStatus = bccomp($afterRemaining, '0.0000', self::SCALE) === 0 ? 'resolved' : (string)$source['resolution_status'];
                    $source['profit_treatment'] = $treatment === 'include' && $source['profit_treatment'] === 'defer' && bccomp($remaining, $source['negative_qty'], 4) < 0
                        ? 'defer' : $treatment;
                    $source['cost_status'] = $treatment === 'defer' ? 'pending' : ($amountProvided && bccomp($afterRemaining, '0', 4) === 0 ? 'confirmed' : $source['cost_status']);
                    $nextCostStatus = NegativeInventoryCosts::status($source);
                }
                if (bccomp($afterRemaining, '0', 4) === 0) { $nextStatus = $nextCostStatus === 'confirmed' ? 'resolved' : 'cost_pending'; }
                Db::name('negative_inventory_attribution')->where('tenant_id', self::tenantId())->where('id', $id)->update([
                    'remaining_qty' => $afterRemaining, 'profit_treatment' => $source['profit_treatment'], 'version' => (int)$source['version'] + 1,
                    'resolution_status' => $nextStatus,
                    'cost_status' => $nextCostStatus,
                    'resolved_time' => $nextStatus === 'resolved' ? $now : 0,
                    'update_time' => $now,
                ]);
                NegativeInventoryCosts::updateOrder((int)$source['sales_order_id']);
                self::updateTodoWithinTransaction($id, $nextStatus === 'resolved', $now);
                $after = $source;
                if ($action === 'verify_cost' && $origin !== '') { $after['verified_cost_origin_key'] = $origin; }
                $after['version'] = (int)$source['version'] + 1;
                $after['remaining_qty'] = $afterRemaining;
                $after['resolution_status'] = $nextStatus;
                $after['cost_status'] = $nextCostStatus;
                $after['resolved_time'] = $nextStatus === 'resolved' ? $now : 0;
                $after['update_time'] = $now;
                $actionId = (int)Db::name('negative_inventory_action')->insertGetId([
                    'tenant_id' => self::tenantId(),
                    'attribution_id' => $id,
                    'action_type' => $action,
                    'quantity' => $quantity,
                    'amount' => $amount,
                    'reason' => $reason,
                    'cost_status' => $nextCostStatus,
                    'idempotency_key' => $idempotencyKey,
                    'request_fingerprint' => $fingerprint,
                    'operator_id' => self::operatorId(),
                    'action_time' => $now,
                    'before_snapshot' => json_encode($before, JSON_UNESCAPED_UNICODE),
                    'after_snapshot' => json_encode($after, JSON_UNESCAPED_UNICODE),
                ]);
                if ($actionId <= 0) {
                    throw new \RuntimeException('negative_inventory_action_insert_failed');
                }
                AuditService::logWithinTransaction(
                    'negative_inventory',
                    $action,
                    $id,
                    'NEG-' . $id,
                    $before,
                    $after,
                    $reason
                );
                return self::detailWithinTransaction($id);
                });
                $committedReplay = self::replayAfterConcurrentCommit($idempotencyKey, $fingerprint);
                if ($committedReplay !== false) {
                    self::clearError();
                    return $committedReplay;
                }
                if ($result !== false) {
                    self::setError('负库存处理没有形成可重放的追加动作');
                }
                return false;
            } catch (\Throwable $exception) {
                if (self::isLockRetryable($exception) && $attempt < 2) {
                    self::clearError();
                    usleep(20_000 * ($attempt + 1));
                    continue;
                }
                $committedReplay = self::replayAfterConcurrentCommit($idempotencyKey, $fingerprint);
                if ($committedReplay !== false) {
                    self::clearError();
                    return $committedReplay;
                }
                if (!self::hasError()) {
                    self::setError($exception instanceof \DomainException ? $exception->getMessage() : '库存差额处理失败');
                }
                return false;
            }
        }
        self::setError('负库存处理失败');
        return false;
    }

    private static function hasSalesLine(array $source): bool
    {
        $line = (int)$source['source_line_id'];
        if ($line <= 0) { return false; }
        $query = Db::name('order_goods')->alias('g')
            ->join('sales_order o', 'o.id=g.order_id AND o.tenant_id=g.tenant_id')
            ->where('g.tenant_id', self::tenantId())->where('g.order_id', $source['sales_order_id'])
            ->where('o.warehouse_id', $source['warehouse_id'])->where('g.order_type', 'sales')
            ->where('g.goods_id', $source['goods_id'])->where('g.sku_id', $source['sku_id']);
        if ((int)$source['report_id'] > 0) {
            $query->where('o.source_id', $source['report_id'])->where('g.source_line_id', $line)
                ->where('g.source_line_type', 'customer_report_item');
        } else {
            $query->where('g.id', $line);
        }
        return (bool)$query->field('g.id')->lock(true)->find();
    }

    /**
     * 普通入库完成余额增加后，按来源发生顺序补平尚未解决的负库存。
     * 这里不再改库存，只追加来源分摊动作。
     *
     * @param array<string,mixed> $movement
     */
    public static function autoOffsetWithinTransaction(
        int $warehouseId,
        int $skuId,
        array $movement,
        int $orderId,
        string $orderType,
        string $orderSn
    ): void {
        self::allocateHealedAvailabilityWithinTransaction(
            $warehouseId,
            $skuId,
            $movement,
            $orderId,
            $orderType,
            $orderSn,
            ['open', 'waiting_inbound', 'retained'],
            'auto_offset',
            '后续入库自动补平'
        );
    }

    /**
     * 另一订单少交释放预留时，可用量回升本身就是可审计的后续业务动作。
     * 它按来源发生顺序核减仍未解决的归因，不覆盖原始 negative_qty。
     *
     * @param array<string,mixed> $movement
     */
    public static function autoOffsetDeliveryReleaseWithinTransaction(
        int $warehouseId,
        int $skuId,
        array $movement,
        int $salesOrderId,
        string $salesOrderSn,
        int $deliveryEventId
    ): void {
        self::allocateHealedAvailabilityWithinTransaction(
            $warehouseId,
            $skuId,
            $movement,
            $salesOrderId,
            'sales_delivery_release',
            $salesOrderSn . ':event:' . $deliveryEventId,
            ['open', 'waiting_inbound', 'retained'],
            'reservation_release_offset',
            '交付释放预留自动补平'
        );
    }

    /**
     * 实际交付重量减少时，先冲销本销售单同一来源明细的负库存，再按既有 FIFO 处理剩余量。
     * 余额锁已经由调用方持有；来源仍按全局 FIFO 顺序加锁，排序只影响锁后的分摊优先级。
     * @param array<string,mixed> $movement
     */
    public static function autoOffsetDeliveryCorrectionWithinTransaction(
        int $warehouseId,
        int $skuId,
        array $movement,
        int $salesOrderId,
        string $salesOrderSn,
        int $sourceLineId,
        int $settlementActionId
    ): void {
        self::allocateHealedAvailabilityWithinTransaction(
            $warehouseId,
            $skuId,
            $movement,
            $salesOrderId,
            'sales_delivery_correction',
            $salesOrderSn,
            ['open', 'waiting_inbound', 'retained'],
            'sales_delivery_correction_offset',
            '实际交付重量更正定向补平',
            $salesOrderId,
            $sourceLineId,
            $settlementActionId
        );
    }

    public static function offsetCustomerReturn(int $warehouse, array $source, array $movement, int $document, string $sn,
        string $type = 'finance_customer_return'): void
    {
        $targets = [];
        if ($warehouse === (int)$source['original_warehouse_id']) {
            foreach ($source['return_lines'] as $part) {
                $line = $part['source_line_id'];
                $targets[$line] = bcadd($targets[$line] ?? '0', $part['quantity'], 4);
            }
            if (!$targets && $source['cost_line_id']) {
                $targets[$source['cost_line_id']] = bcsub($movement['after_available_qty'], $movement['before_available_qty'], 4);
            }
        }
        self::allocateHealedAvailabilityWithinTransaction($warehouse, (int)$source['sku_id'], $movement,
            $document, $type, $sn, ['open', 'waiting_inbound', 'retained'],
            'customer_return_offset', '客户退货补平', (int)$source['original_sales_order_id'], 0, $document, 0, $targets);
    }

    public static function autoOffsetPurchaseReturnWithinTransaction(int $warehouse, int $sku, array $movement, int $document, int $attribution): void
    {
        // 采购实际退离按负现存量归因；实际运回时只冲回本次真正恢复的负现存量。
        $movement['before_available_qty'] = $movement['before_on_hand_qty']; $movement['after_available_qty'] = $movement['after_on_hand_qty'];
        self::allocateHealedAvailabilityWithinTransaction($warehouse, $sku, $movement, $document, 'finance_purchase_return_back', 'FIN-BACK-' . $document,
            ['open', 'waiting_inbound', 'retained'], 'purchase_return_back_offset', '采购退货实际运回定向补平', 0, 0, $document, $attribution);
    }

    /**
     * @param array<string,mixed> $movement
     * @param array<int,string> $eligibleStatuses
     */
    private static function allocateHealedAvailabilityWithinTransaction(
        int $warehouseId,
        int $skuId,
        array $movement,
        int $orderId,
        string $orderType,
        string $orderSn,
        array $eligibleStatuses,
        string $actionType,
        string $reasonPrefix,
        int $preferredSalesOrderId = 0,
        int $preferredReportItemId = 0,
        int $businessActionId = 0,
        int $preferredAttributionId = 0,
        array $returnTargets = []
    ): void {
        $beforeNegative = bccomp((string)$movement['before_available_qty'], '0.0000', self::SCALE) < 0
            ? ltrim((string)$movement['before_available_qty'], '-') : '0.0000';
        $afterNegative = bccomp((string)$movement['after_available_qty'], '0.0000', self::SCALE) < 0
            ? ltrim((string)$movement['after_available_qty'], '-') : '0.0000';
        $healed = bcsub($beforeNegative, $afterNegative, self::SCALE);
        if (bccomp($healed, '0.0000', self::SCALE) <= 0) {
            return;
        }
        $sources = Db::name('negative_inventory_attribution')->where('tenant_id', self::tenantId())
            ->where('warehouse_id', $warehouseId)->where('sku_id', $skuId)
            ->whereIn('resolution_status', $eligibleStatuses)->where('remaining_qty', '>', 0)
            ->order(['occurred_time' => 'asc', 'id' => 'asc'])->lock(true)->select()->toArray();
        if ($actionType === 'customer_return_offset') {
            // 各行只能优先使用本行退回量，全部原行分配后才把余量按全仓 FIFO 抵扣。
            $healed = self::planReturnOffsets($sources, $healed, $preferredSalesOrderId, $returnTargets);
        } elseif ($preferredSalesOrderId > 0 || $preferredAttributionId > 0) {
            usort($sources, static function (array $left, array $right) use ($preferredSalesOrderId, $preferredReportItemId, $preferredAttributionId): int {
                $priority = static function (array $source) use ($preferredSalesOrderId, $preferredReportItemId, $preferredAttributionId): int {
                    if ($preferredAttributionId > 0) { return (int)$source['id'] === $preferredAttributionId ? -1 : 2; }
                    if ((int)$source['sales_order_id'] === $preferredSalesOrderId
                        && $preferredReportItemId > 0
                        && (int)$source['report_item_id'] === $preferredReportItemId) {
                        return 0;
                    }
                    return (int)$source['sales_order_id'] === $preferredSalesOrderId ? 1 : 2;
                };
                return [$priority($left), (int)$left['occurred_time'], (int)$left['id']]
                    <=> [$priority($right), (int)$right['occurred_time'], (int)$right['id']];
            });
        }
        $remainingHealed = $healed;
        foreach ($sources as $source) {
            if (bccomp($remainingHealed, '0.0000', self::SCALE) <= 0) {
                break;
            }
            $sourceRemaining = self::decimal((string)$source['remaining_qty']);
            $allocated = $source['return_offset'] ?? (bccomp($sourceRemaining, $remainingHealed, self::SCALE) <= 0
                ? $sourceRemaining : $remainingHealed);
            unset($source['return_offset']);
            if (bccomp($allocated, '0', 4) === 0) { continue; }
            $afterRemaining = bcsub($sourceRemaining, $allocated, self::SCALE);
            $healedAll = bccomp($afterRemaining, '0.0000', self::SCALE) === 0;
            $nextCost = NegativeInventoryCosts::status($source);
            $resolved = $healedAll && $nextCost === 'confirmed';
            $afterStatus = $healedAll ? ($resolved ? 'resolved' : 'cost_pending') : (string)$source['resolution_status'];
            $now = time();
            Db::name('negative_inventory_attribution')->where('tenant_id', self::tenantId())
                ->where('id', (int)$source['id'])->update([
                    'remaining_qty' => $afterRemaining,
                    'resolution_status' => $afterStatus, 'cost_status' => $nextCost, 'version' => (int)$source['version'] + 1,
                    'resolved_time' => $resolved ? $now : 0,
                    'update_time' => $now,
                ]);
            self::updateTodoWithinTransaction((int)$source['id'], $resolved, $now);
            NegativeInventoryCosts::updateOrder((int)$source['sales_order_id']);
            $after = $source;
            $after['remaining_qty'] = $afterRemaining;
            $after['resolved_time'] = $resolved ? $now : 0;
            $after['resolution_status'] = $afterStatus;
            $after['cost_status'] = $nextCost;
            $after['version'] = (int)$source['version'] + 1;
            if ($actionType === 'customer_return_offset') {
                $after['return_document_id'] = $orderId;
                $after['return_document_type'] = $orderType;
            }
            $fingerprint = hash('sha256', implode('|', [
                $actionType, (string)$source['id'], (string)$source['remaining_qty'], $orderType, (string)$orderId, $orderSn,
                (string)$movement['before_available_qty'], (string)$movement['after_available_qty'], $allocated,
                (string)$businessActionId,
            ]));
            $reason = $reasonPrefix . '：' . $orderType . '-' . $orderSn;
            $inserted = Db::name('negative_inventory_action')->insert([
                'tenant_id' => self::tenantId(),
                'attribution_id' => (int)$source['id'],
                'action_type' => $actionType,
                'quantity' => $allocated,
                'amount' => '0.00',
                'reason' => $reason,
                'cost_status' => $nextCost,
                'idempotency_key' => 'auto-offset:' . substr($fingerprint, 0, 80),
                'request_fingerprint' => $fingerprint,
                'operator_id' => self::operatorId(),
                'action_time' => $now,
                'before_snapshot' => json_encode($source, JSON_UNESCAPED_UNICODE),
                'after_snapshot' => json_encode($after, JSON_UNESCAPED_UNICODE),
            ]);
            if ($inserted !== 1) {
                throw new \RuntimeException('negative_inventory_auto_offset_insert_failed');
            }
            AuditService::logWithinTransaction(
                'negative_inventory',
                $actionType,
                (int)$source['id'],
                'NEG-' . (int)$source['id'],
                $source,
                $after,
                $reason
            );
            $remainingHealed = bcsub($remainingHealed, $allocated, self::SCALE);
        }
    }

    private static function planReturnOffsets(array &$sources, string $healed, int $order, array $targets): string
    {
        $left = $healed;
        foreach ($sources as &$source) {
            $line = (int)$source['source_line_id'];
            $cap = (int)$source['sales_order_id'] === $order ? ($targets[$line] ?? '0') : '0';
            $take = bccomp($source['remaining_qty'], $cap, 4) < 0 ? $source['remaining_qty'] : $cap;
            $source['return_offset'] = bccomp($take, $left, 4) < 0 ? $take : $left;
            if ((int)$source['sales_order_id'] === $order) {
                $targets[$line] = bcsub($cap, $source['return_offset'], 4);
            }
            $left = bcsub($left, $source['return_offset'], 4);
        }
        unset($source);
        foreach ($sources as &$source) {
            if (bccomp($left, '0', 4) === 0) { break; }
            $open = bcsub($source['remaining_qty'], $source['return_offset'], 4);
            $take = bccomp($open, $left, 4) < 0 ? $open : $left;
            $source['return_offset'] = bcadd($source['return_offset'], $take, 4);
            $left = bcsub($left, $take, 4);
        }
        unset($source);
        return bcsub($healed, $left, 4);
    }

    /** @return array<string,mixed>|false */
    private static function detailWithinTransaction(int $id): array|false
    {
        $source = Db::name('negative_inventory_attribution')->where('tenant_id', self::tenantId())
            ->where('id', $id)->find();
        if (!$source) {
            return false;
        }
        $source['id'] = (int)$source['id'];
        $source['actions'] = Db::name('negative_inventory_action')->where('tenant_id', self::tenantId())
            ->where('attribution_id', $id)->order('id')->select()->toArray();
        return $source;
    }

    /** @return array<string,mixed>|false */
    private static function replayAfterConcurrentCommit(string $idempotencyKey, string $fingerprint): array|false
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $action = Db::name('negative_inventory_action')->where('tenant_id', self::tenantId())
                ->where('idempotency_key', $idempotencyKey)->find();
            if ($action) {
                if (!hash_equals((string)$action['request_fingerprint'], $fingerprint)) {
                    return false;
                }
                return self::committedAction($action);
            }
            if ($attempt < 4) {
                usleep(($attempt + 1) * 20_000);
            }
        }
        return false;
    }

    private static function committedAction(array $action): array
    {
        $result = FinanceValue::decode($action['after_snapshot']);
        $result['id'] = (int)$action['attribution_id'];
        $result['actions'] = Db::name('negative_inventory_action')->where('tenant_id', self::tenantId())->where('attribution_id', $result['id'])
            ->where('id', '<=', (int)$action['id'])->order('id')->select()->toArray();
        return $result;
    }

    private static function updateTodoWithinTransaction(int $attributionId, bool $resolved, int $now): void
    {
        Db::name('negative_inventory_todo')->where('tenant_id', self::tenantId())
            ->where('attribution_id', $attributionId)->update([
                'status' => $resolved ? 'closed' : 'open',
                'resolved_by' => $resolved ? self::operatorId() : 0,
                'resolved_time' => $resolved ? $now : 0,
                'update_time' => $now,
            ]);
    }

    private static function nonNegative(string $value): string|false
    {
        $value = trim($value);
        if ($value === '' || preg_match('/^\d+(?:\.\d{1,4})?$/', $value) !== 1) {
            return false;
        }
        return self::decimal($value);
    }

    private static function money(string $value): string|false
    {
        $value = trim($value);
        if ($value === '' || preg_match('/^\d+(?:\.\d{1,2})?$/', $value) !== 1) {
            return false;
        }
        return bcadd($value, '0', 2);
    }

    private static function decimal(string $value): string
    {
        return bcadd($value === '' ? '0' : $value, '0', self::SCALE);
    }

    private static function isLockRetryable(\Throwable $exception): bool
    {
        return in_array((int)$exception->getCode(), [1205, 1213], true)
            || str_contains($exception->getMessage(), '1205')
            || str_contains($exception->getMessage(), '1213');
    }

    private static function tenantId(): int
    {
        return (int)(request()->tenantId ?? 0);
    }

    private static function operatorId(): int
    {
        return (int)(request()->userId ?? request()->adminId ?? 0);
    }
}
