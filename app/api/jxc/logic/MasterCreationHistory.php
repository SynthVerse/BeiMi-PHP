<?php

declare(strict_types=1);

namespace app\api\jxc\logic;

use DomainException;

/** 保存带旧账的新档案。建档回执事务同时包住新档案和全部历史凭据。 */
final class MasterCreationHistory
{
    public static function lock(array $params): array
    {
        $rows = $params['history_records'] ?? [];
        if (!is_array($rows) || !array_is_list($rows) || count($rows) > 50) {
            throw new DomainException('历史登记明细无效，每次最多登记 50 笔');
        }
        if ($rows) {
            FinanceAccess::require('', true);
            if (FinanceValue::id($params['expected_tenant_id'] ?? null) !== FinanceAccess::tenant()) {
                throw new DomainException('当前门店已变化，请返回后重新进入');
            }
            (new FinanceLedger(FinanceAccess::tenant()))->lockBook();
        }
        return $rows;
    }

    public static function save(string $category, array $result, array $rows, string $requestKey): array
    {
        if (!$rows) {
            return $result;
        }
        if ((int)($result['id'] ?? 0) <= 0) {
            throw new DomainException('无法核对新建档案，原操作未提交');
        }
        if ($category === 'receivable' && (int)($result['parent_id'] ?? 0) > 0) {
            throw new DomainException('子客户欠款请登记到所属主客户');
        }

        $goods = $category === 'inventory';
        $skuIds = $goods ? self::skuIds((int)$result['id']) : [];
        $pairs = [];
        foreach ($rows as $index => $row) {
            if (!is_array($row)) {
                throw new DomainException('请检查历史登记明细');
            }
            $input = array_intersect_key($row, array_flip(['amount', 'business_date', 'due_date', 'remark']));
            $input += ['category' => $category, 'subject_id' => (int)$result['id'], 'mode' => 'append'];
            if ($goods) {
                $key = $row['sku_key'] ?? null;
                $warehouse = FinanceValue::id($row['warehouse_id'] ?? null);
                if (!is_string($key) || !isset($skuIds[$key])) {
                    throw new DomainException('请选择有效的商品经营规格');
                }
                $sku = $skuIds[$key];
                $pair = $warehouse . ':' . $sku;
                if (isset($pairs[$pair])) {
                    throw new DomainException('同一仓库、规格的已有存货请合并填写');
                }
                $pairs[$pair] = true;
                $input += ['warehouse_id' => $warehouse, 'sku_id' => $sku, 'cost_total' => $row['cost_total'] ?? null];
                if (bccomp(FinanceHistoryStock::quantity($input['amount'] ?? null), '0', 4) <= 0) {
                    throw new DomainException('已有存货数量必须大于零');
                }
            }
            $preview = FinanceHistory::preview($input);
            if (!$preview['can_confirm']) {
                throw new DomainException($preview['reason']);
            }
            FinanceHistory::confirm($input + [
                'expected_tenant_id' => FinanceAccess::tenant(),
                'idempotency_key' => 'master-history:' . hash('sha256',
                    FinanceValue::json([FinanceAccess::actor(), $category, $requestKey, $index])),
                'preview_version' => $preview['preview_version'],
            ]);
        }

        return $result + ['history_saved' => true];
    }

    private static function skuIds(int $goodsId): array
    {
        $product = GoodsDimensionLogic::productDimensions(['goods_id' => $goodsId]);
        $codes = [];
        foreach ($product['dimensions'] as $dimension) {
            foreach ($dimension['values'] as $value) {
                $codes[$value['id']] = $dimension['code'] . '=' . $value['code'];
            }
        }

        $ids = [];
        foreach ($product['skus'] as $sku) {
            if ((int)$sku['status'] !== 1 || !empty($sku['dimension_disabled_snapshot'])) {
                continue;
            }
            $parts = array_map(static fn(array $value): string => $codes[$value['value_id']] ?? '', $sku['dimensions']);
            if (in_array('', $parts, true)) {
                continue;
            }
            sort($parts, SORT_STRING);
            $ids[$parts ? implode('|', $parts) : '__default__'] = (int)$sku['id'];
        }
        return $ids;
    }
}
