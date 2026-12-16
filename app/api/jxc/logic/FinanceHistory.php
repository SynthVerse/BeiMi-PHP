<?php

declare(strict_types=1);

namespace app\api\jxc\logic;

use think\facade\Db;

/** 按对象办理使用前结余，复用正式来源和后续业务核销。 */
final class FinanceHistory
{
    public static function records(array $params): array
    {
        return self::read(function (int $tenant, string $start) use ($params): array {
            $scope = self::scope($tenant, $params);
            return self::position($tenant, $scope) + ['start_date' => $start, 'tenant_id' => $tenant,
                'subject_name' => $scope['subject_name'], 'audit_rows' => self::audit($tenant, $scope)];
        });
    }

    public static function preview(array $params): array
    {
        return self::read(fn(int $tenant, string $start) => self::calculate($tenant, $start, $params));
    }

    public static function confirm(array $params): array
    {
        return self::read(function (int $tenant, string $start) use ($params): array {
            if (FinanceValue::id($params['expected_tenant_id'] ?? null) !== $tenant) {
                throw new \DomainException('门店已切换，请重新打开补录页面');
            }
            $key = FinanceValue::text($params['idempotency_key'] ?? null, 96);
            $actor = FinanceAccess::actor();
            $previewVersion = FinanceValue::text($params['preview_version'] ?? null, 64);
            $input = self::normalize($params, $start);
            $fingerprint = hash('sha256', FinanceValue::json([$actor['type'], $actor['id'], $previewVersion, $input]));
            $previous = Db::name('finance_setup_action')->where(['tenant_id' => $tenant, 'idempotency_key' => $key])->lock(true)->find();
            if ($previous) {
                if (!hash_equals($previous['fingerprint'], $fingerprint)) {
                    throw new \DomainException('同一请求标识不能保存不同的补录资料');
                }
                return FinanceValue::decode($previous['result_data']);
            }

            $preview = self::calculate($tenant, $start, $input);
            if (!$preview['can_confirm']) {
                throw new \DomainException($preview['reason']);
            }
            if (!hash_equals($preview['preview_version'], $previewVersion)) {
                throw new \DomainException('库存或往来已经变化，请重新查看计算结果');
            }

            $scope = self::scope($tenant, $input);
            $now = time();
            $audit = (int)Db::name('finance_setup_action')->insertGetId([
                'tenant_id' => $tenant, 'idempotency_key' => $key, 'fingerprint' => $fingerprint,
                'action_type' => 'history.confirm', 'operator_id' => $actor['id'],
                'before_data' => FinanceValue::json(['input' => $input, 'preview' => $preview, 'actor' => $actor]),
                'result_data' => '{}', 'create_time' => $now,
            ]);
            if ($scope['category'] === 'inventory') {
                FinanceHistoryStock::apply($tenant, $start, $scope, $input, $preview, $audit);
            } else {
                self::applyMoney($tenant, $start, $scope, $input, $preview, $audit);
            }

            $result = self::position($tenant, self::scope($tenant, $input)) + [
                'tenant_id' => $tenant, 'start_date' => $start, 'record_id' => $audit,
            ];
            Db::name('finance_setup_action')->where(['tenant_id' => $tenant, 'id' => $audit])->update([
                'result_data' => FinanceValue::json($result),
            ]);
            return $result;
        });
    }

    private static function read(callable $action): array
    {
        FinanceAccess::require('', true);
        $tenant = FinanceAccess::tenant();
        return Db::transaction(static function () use ($tenant, $action): array {
            (new FinanceLedger($tenant))->lockBook();
            $start = Db::name('finance_preparation')->where('tenant_id', $tenant)->value('activation_date');
            if (!$start) {
                throw new \DomainException('未能读取门店记账起点，请重新进入');
            }
            return $action($tenant, $start);
        });
    }

    private static function scope(int $tenant, array $params): array
    {
        $category = $params['category'] ?? '';
        if (!is_string($category) || !isset(FinanceOpeningContract::ENTRIES[$category])) {
            throw new \DomainException('请选择有效的补录类型');
        }
        $subject = FinanceValue::id($params['subject_id'] ?? null);
        if ($category === 'inventory') {
            return FinanceHistoryStock::scope($tenant, $params, $subject) + ['category' => $category];
        }

        [$table, $column] = FinanceOpeningCategory::subject($category);
        $query = Db::name($table)->where(['tenant_id' => $tenant, 'id' => $subject]);
        if ($table === 'customer') {
            $query->where('parent_id', 0);
        }
        $name = $query->value($column);
        if (!$name) {
            throw new \DomainException('请选择本门店的有效往来对象。客户旧欠款须登记到结算主客户');
        }
        return ['category' => $category, 'subject_id' => $subject, 'subject_name' => $name];
    }

    private static function normalize(array $params, string $start): array
    {
        $mode = $params['mode'] ?? '';
        if (!in_array($mode, ['opening', 'as_of', 'append', 'cost', 'split'], true)) {
            throw new \DomainException('请选择计算方式');
        }
        $category = $params['category'] ?? '';
        $inventory = $category === 'inventory';
        if ($mode === 'cost' && !$inventory) {
            throw new \DomainException('只有已有存货可补充成本');
        }
        if ($mode === 'split' && $inventory) {
            throw new \DomainException('拆分合计只适用于历史往来款');
        }
        $asOf = $mode === 'as_of' ? FinanceValue::date($params['as_of'] ?? null) : null;
        if ($asOf !== null && ($asOf < $start || $asOf > date('Y-m-d'))) {
            throw new \DomainException('核对日期应在开始记账日至今天之间');
        }
        $dates = self::historicalDates($params, $start);
        $input = [
            'category' => $category, 'subject_id' => FinanceValue::id($params['subject_id'] ?? null),
            'mode' => $mode, 'as_of' => $asOf,
            'amount' => in_array($mode, ['cost', 'split'], true) ? null : ($inventory ? FinanceHistoryStock::quantity($params['amount'] ?? null)
                : FinanceValue::money($params['amount'] ?? null, $mode !== 'append')),
            'remark' => FinanceOpeningContract::remark($params['remark'] ?? ''),
            'period_complete' => (int)in_array($params['period_complete'] ?? null, [1, '1', true], true),
            'source_id' => FinanceValue::id($params['source_id'] ?? 0, true),
        ] + $dates;
        if ($mode === 'split') {
            $input['split_rows'] = self::splitRows($params['split_rows'] ?? null, $start);
        }
        if ($inventory) {
            $cost = $params['cost_total'] ?? null;
            $input += ['warehouse_id' => FinanceValue::id($params['warehouse_id'] ?? null),
                'sku_id' => FinanceValue::id($params['sku_id'] ?? null),
                'cost_total' => $cost !== null && $cost !== '' ? FinanceValue::money($cost, true) : null];
            if ($mode === 'cost' && $input['cost_total'] === null) {
                throw new \DomainException('请填写已核实的历史总成本');
            }
            if ($input['cost_total'] === '0.00' && $input['remark'] === '') {
                throw new \DomainException('存货成本为零时，请在备注写明核实依据');
            }
        }
        if ($category === 'expense_payable') {
            $input['expense_category'] = FinanceValue::text($params['expense_category'] ?? '', 80, false);
        }
        return $input;
    }

    private static function historicalDates(array $input, string $start): array
    {
        $businessDate = FinanceValue::date($input['business_date'] ?? null, true);
        $dueDate = FinanceValue::date($input['due_date'] ?? null, true);
        if ($businessDate !== null && $businessDate >= $start) {
            throw new \DomainException('开始记账后的业务请在对应的业务入口补记原单');
        }
        if ($dueDate !== null && $businessDate !== null && $dueDate < $businessDate) {
            throw new \DomainException('约定到期日不能早于原欠款日期');
        }
        return ['business_date' => $businessDate, 'due_date' => $dueDate];
    }

    private static function splitRows(mixed $rows, string $start): array
    {
        if (!is_array($rows) || !array_is_list($rows) || count($rows) < 2 || count($rows) > 50) {
            throw new \DomainException('请填写 2 至 50 笔历史明细');
        }
        return array_map(static function (mixed $row) use ($start): array {
            if (!is_array($row)) {
                throw new \DomainException('历史明细格式不正确');
            }
            return [
                'amount' => FinanceValue::money($row['amount'] ?? null),
                'remark' => FinanceOpeningContract::remark($row['remark'] ?? ''),
            ] + self::historicalDates($row, $start);
        }, $rows);
    }

    private static function calculate(int $tenant, string $start, array $params): array
    {
        $input = self::normalize($params, $start);
        $scope = self::scope($tenant, $input);
        $position = self::position($tenant, $scope);
        $inventory = $scope['category'] === 'inventory';
        $scale = $inventory ? 4 : 2;
        $previous = $position['recorded_amount'];
        $all = $inventory ? FinanceHistoryStock::movements($tenant, $scope, $start)
            : self::moneyMovements($tenant, $scope, $start, $input['as_of']);
        $movement = self::sum($all['movements'], 'amount', $scale);
        $movements = array_values(array_filter($all['movements'], static fn(array $row): bool =>
            !$input['as_of'] || $row['date'] <= $input['as_of']));
        $periodMovement = self::sum($movements, 'amount', $scale);
        $opening = match ($input['mode']) {
            'opening' => $input['amount'],
            'append' => bcadd($previous, $input['amount'], $scale),
            'as_of' => bcsub($input['amount'], $periodMovement, $scale),
            'cost', 'split' => $previous,
        };
        $delta = bcsub($opening, $previous, $scale);
        $available = $inventory ? $all['current_amount'] : bcadd($previous, $movement, $scale);
        $reason = '';
        if ($input['mode'] === 'as_of' && !empty($all['has_unallocated_payment'])) {
            $reason = '核对日前有已收或已付的款项尚未关联。可先按开始使用时的金额登记，再从往来明细关联款项';
        } elseif ($input['mode'] === 'as_of' && (!$input['period_complete'] || $all['has_unconfirmed'])) {
            $reason = '请先核对期间业务、未结算的单据和收付款用途';
        } elseif (bccomp($opening, '0', $scale) < 0) {
            $reason = '推算的开始使用时结余小于零，请检查漏记的交易、盘点或款项用途';
        } elseif ($inventory && $input['mode'] !== 'cost' && bccomp($delta, '0', 4) !== 0
            && bccomp($all['base_amount'], $previous, 4) !== 0) {
            $reason = '库存流水与已登记的使用前存货有差异，请核对原库存与出入库记录';
        } elseif ($inventory) {
            $reason = FinanceHistoryStock::blocker($tenant, $scope, $input, $position, $delta, $available);
        } elseif ($input['mode'] === 'split') {
            $source = $input['source_id'] ? (self::selectedMoneyRows($position['rows'], $input['source_id'])[0] ?? null) : null;
            if (!$source || !$source['can_split']) {
                $reason = '请选择本对象没有已核销款项或未结争议的历史合计';
            } elseif (bccomp($source['amount'], self::sum($input['split_rows'], 'amount', 2), 2) !== 0) {
                $reason = '拆分后的明细金额合计必须等于这笔历史合计';
            }
        } elseif (bccomp($delta, '0', 2) < 0
            && bccomp(self::sum(self::selectedMoneyRows($position['rows'], $input['source_id']), 'remaining_amount', 2), ltrim($delta, '-'), 2) < 0) {
            $reason = '更正金额超过尚未核销的旧欠余额，请先核对已结款项及原来的核销关系';
        }
        $result = ['tenant_id' => $tenant, 'start_date' => $start, 'subject_name' => $scope['subject_name'],
            'opening_amount' => $opening, 'movement_amount' => $periodMovement, 'previous_amount' => $previous,
            'delta_amount' => $delta, 'current_amount' => bcadd($available, $delta, $scale),
            'movements' => $movements, 'can_confirm' => $reason === '', 'reason' => $reason];
        return $result + ['preview_version' => hash('sha256', FinanceValue::json([$input, $position, $all, $result]))];
    }

    private static function moneyMovements(int $tenant, array $scope, string $start, ?string $asOf): array
    {
        $category = $scope['category'];
        $supplier = in_array($category, ['payable', 'expense_payable'], true);
        $statement = FinanceStatementSnapshot::capture($scope['subject_id'], $start, date('Y-m-d'), $supplier);
        $rows = array_values(array_filter($statement['movements'], static fn(array $row): bool =>
            $row['category'] === $category && $row['purpose'] !== 'history_adjustment'));
        $unallocated = false;
        if ($asOf !== null && ($supplier || $category === 'receivable')) {
            $funds = (new FinanceLedger($tenant))->sources($supplier ? FinanceHistoryPayment::CATEGORY : 'unallocated_repayment',
                $scope['subject_id']);
            foreach ($funds as $fund) {
                if ($fund['business_date'] <= $asOf && bccomp($fund['balance'], '0', 2) > 0
                    && (!$supplier || ($fund['snapshot']['history_category'] ?? '') === $category)) {
                    $unallocated = true;
                    break;
                }
            }
        }
        return ['movements' => $rows, 'has_unallocated_payment' => $unallocated,
            'has_unconfirmed' => !empty($statement['pending_deliveries']) || !empty($statement['pending_arrivals'])];
    }

    private static function position(int $tenant, array $scope): array
    {
        if ($scope['category'] === 'inventory') {
            return FinanceHistoryStock::position($tenant, $scope);
        }
        $query = Db::name('finance_opening_source')->where(['tenant_id' => $tenant, 'subject_id' => $scope['subject_id']]);
        $sources = FinanceOpeningSourceCategory::constrain($query, 'o', $scope['category'])->order('id')->limit(1001)->select()->toArray();
        if (count($sources) > 1000) {
            throw new \DomainException('该往来对象的历史记录超过一次核对范围');
        }
        $ledger = new FinanceLedger($tenant);
        $rows = [];
        foreach ($sources as $source) {
            $reference = 'o:' . $source['id'];
            $row = $ledger->source($reference);
            $adjusted = Db::name('finance_entry')->where(['tenant_id' => $tenant, 'source_ref' => $reference,
                'metric' => 'balance', 'purpose' => 'history_adjustment'])->sum('amount');
            $amount = bcadd($source['amount'], (string)$adjusted, 2);
            $sourceMode = $row['snapshot']['source_mode'] ?? '';
            $rows[] = [
                'id' => (int)$source['id'], 'source_id' => (int)$source['id'], 'reference' => $reference,
                'amount' => $amount, 'original_amount' => $source['amount'], 'source_mode' => $sourceMode,
                'can_split' => $sourceMode === 'summary' && bccomp($amount, '0', 2) > 0 && bccomp($row['balance'], $amount, 2) === 0,
                'remaining_amount' => $row['balance'], 'business_date' => $row['business_date'], 'due_date' => $row['due_date'],
                'remark' => $row['snapshot']['remark'] ?? '',
            ];
        }
        $splittable = array_values(array_filter($rows, static fn(array $row): bool => $row['can_split']));
        if ($splittable) {
            $kind = in_array($scope['category'], ['payable', 'expense_payable'], true) ? 'vendor' : 'customer';
            $disputed = array_fill_keys(array_column(FinanceStatements::openDisputes(array_column($splittable, 'reference'), 0, $kind), 'source_ref'), true);
            foreach ($rows as &$row) {
                if (isset($disputed[$row['reference']])) {
                    $row['can_split'] = false;
                }
            }
            unset($row);
        }
        return ['rows' => $rows, 'recorded_amount' => self::sum($rows, 'amount', 2)];
    }

    private static function applyMoney(int $tenant, string $start, array $scope, array $input, array $preview, int $audit): void
    {
        $delta = $preview['delta_amount'];
        $compare = bccomp($delta, '0', 2);
        $ledger = new FinanceLedger($tenant);
        $month = $ledger->postingMonth($start);
        if ($input['mode'] === 'split') {
            $source = $ledger->source('o:' . $input['source_id']);
            $amount = self::sum($input['split_rows'], 'amount', 2);
            $ledger->add(0, 'balance', $scope['subject_id'], '-' . $amount, $start, $month, 'history_adjustment',
                $source['reference'], $start, ['history_record_id' => $audit, 'remark' => $input['remark'], 'operation' => 'split']);
            [$entry] = FinanceOpeningContract::ENTRIES[$scope['category']];
            foreach ($input['split_rows'] as $row) {
                self::addSource($tenant, $start, $scope, $row + ['mode' => 'append'], $audit, $entry, $row['amount'],
                    $source['snapshot']['details'] ?? [], ['posting_month' => $month, 'split_from' => $source['reference']]);
            }
            return;
        }
        if ($compare > 0) {
            [$entry, $purpose] = FinanceOpeningContract::ENTRIES[$scope['category']];
            $details = $purpose === '' ? [] : ['purpose' => $purpose];
            if ($scope['category'] === 'expense_payable') {
                $details['expense_category'] = $input['expense_category'];
            }
            self::addSource($tenant, $start, $scope, $input, $audit, $entry, $delta, $details,
                ['posting_month' => $month]);
        } elseif ($compare < 0) {
            $rows = self::selectedMoneyRows(self::position($tenant, $scope)['rows'], $input['source_id']);
            $left = ltrim($delta, '-');
            foreach ($rows as $row) {
                $take = bccomp($left, $row['remaining_amount'], 2) > 0 ? $row['remaining_amount'] : $left;
                $ledger->add(0, 'balance', $scope['subject_id'], '-' . $take, $start, $month, 'history_adjustment',
                    $row['reference'], $start, ['history_record_id' => $audit, 'remark' => $input['remark']]);
                $left = bcsub($left, $take, 2);
                if (bccomp($left, '0', 2) === 0) {
                    break;
                }
            }
        }
    }

    private static function selectedMoneyRows(array $rows, int $selected): array
    {
        return $selected ? array_values(array_filter($rows, static fn(array $row): bool => $row['source_id'] === $selected))
            : array_reverse($rows);
    }

    private static function audit(int $tenant, array $scope): array
    {
        $inventory = $scope['category'] === 'inventory';
        $query = Db::name('finance_setup_action')->where(['tenant_id' => $tenant, 'action_type' => 'history.confirm'])
            ->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(before_data, '$.input.category'))=?", [$scope['category']])
            ->whereRaw("CAST(JSON_UNQUOTE(JSON_EXTRACT(before_data, '$.input.subject_id')) AS UNSIGNED)=?",
                [$inventory ? $scope['goods_id'] : $scope['subject_id']]);
        if ($inventory) {
            $query->whereRaw("CAST(JSON_UNQUOTE(JSON_EXTRACT(before_data, '$.input.warehouse_id')) AS UNSIGNED)=?
                AND CAST(JSON_UNQUOTE(JSON_EXTRACT(before_data, '$.input.sku_id')) AS UNSIGNED)=?", [$scope['warehouse_id'], $scope['sku_id']]);
        }
        return array_map(static function (array $row): array {
            $previous = FinanceValue::decode($row['before_data']);
            $input = $previous['input'];
            $preview = $previous['preview'];
            return ['id' => (int)$row['id'], 'create_time' => (int)$row['create_time'], 'business_date' => $input['business_date'],
                'mode' => $input['mode'], 'delta_amount' => $preview['delta_amount'], 'opening_amount' => $preview['opening_amount'],
                'remark' => $input['remark'], 'cost_total' => $input['cost_total'] ?? null, 'actor_name' => $previous['actor']['name'] ?? ''];
        }, $query->order('id', 'desc')->limit(30)->select()->toArray());
    }

    public static function addSource(int $tenant, string $start, array $scope, array $input, int $audit, string $entry,
        string $amount, array $details, array $snapshot = []): int
    {
        $row = [
            'tenant_id' => $tenant, 'category' => $entry, 'subject_id' => $scope['subject_id'],
            'amount' => $amount, 'historical_date' => $input['business_date'], 'due_date' => $input['due_date'],
            'source_mode' => $input['mode'] === 'append' ? 'detail' : 'summary',
            'source_reference' => '历史结余补录 #' . $audit, 'evidence' => '', 'remark' => $input['remark'],
        ];
        $item = (int)Db::name('finance_opening_item')->insertGetId($row);
        return (int)Db::name('finance_opening_source')->insertGetId([
            'tenant_id' => $tenant, 'opening_item_id' => $item, 'category' => $entry, 'subject_id' => $scope['subject_id'],
            'amount' => $amount, 'activation_date' => $start, 'create_time' => time(),
            'source_snapshot' => FinanceValue::json($snapshot + $row + ['id' => $item, 'details' => $details,
                'subject_name' => $scope['subject_name'], 'history_record_id' => $audit]),
        ]);
    }

    private static function sum(array $rows, string $field, int $scale): string
    {
        return array_reduce($rows, static fn(string $total, array $row): string => bcadd($total, (string)$row[$field], $scale),
            bcadd('0', '0', $scale));
    }
}
