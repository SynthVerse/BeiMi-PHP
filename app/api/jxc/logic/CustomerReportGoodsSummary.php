<?php
declare(strict_types=1);

namespace app\api\jxc\logic;

use think\facade\Db;

/** 商品汇总与采购单共用的报货量和分仓库存。 */
final class CustomerReportGoodsSummary
{
    public static function build(int $tenantId, array $reports, array $items): array
    {
        $stock = self::stockByWarehouseAndSku($tenantId, $items);
        $warehouses = array_column($items, 'warehouse_id', 'id');
        $products = [];
        foreach ($reports as $report) {
            foreach ($report['items'] as $line) {
                $key = self::productKey($line);
                $product = &$products[$key];
                $product ??= [
                    'key' => $key, 'display_name' => self::displayName($line),
                    'order_units' => [], 'stocks' => [], 'customers' => [],
                ];
                $unitKey = self::orderUnitKey($line);
                $unit = &$product['order_units'][$unitKey];
                $unit ??= ['key' => $unitKey, 'unit_name' => $line['unit_name'], 'quantity' => '0.0000'];
                $unit['quantity'] = bcadd($unit['quantity'], $line['quantity'], 4);
                $warehouseId = (int)$warehouses[$line['id']];
                $product['stocks'][$warehouseId] = $stock[$warehouseId . ':' . $line['sku_id']];
                $product['customers'][$report['delivery_customer_id']] = true;
                unset($product, $unit);
            }
        }
        foreach ($products as &$product) {
            ksort($product['stocks'], SORT_NUMERIC);
            $product['order_units'] = array_values($product['order_units']);
            $product['stocks'] = array_values($product['stocks']);
            $product['customer_count'] = count($product['customers']);
            unset($product['customers']);
        }
        unset($product);
        return array_values($products);
    }

    public static function productKey(array $line): string
    {
        return $line['goods_id'] . ':' . $line['sku_id'] . ':' . $line['spec_id'];
    }

    public static function orderUnitKey(array $line): string
    {
        return $line['unit_id'] . ':' . $line['unit_name'];
    }

    public static function displayName(array $line): string
    {
        $name = trim($line['goods_name']);
        $sku = trim($line['sku_name']);
        if (in_array($sku, [$name, '默认规格', '不分规格'], true)) {
            $sku = '';
        }
        $specification = $line['specification'];
        $skuParts = preg_split('/[\s\/、·（）()]+/u', $sku, -1, PREG_SPLIT_NO_EMPTY);
        $displayName = $name;
        if ($name !== '') {
            $fullNamePrefix = '~^' . preg_quote($name, '~') . '(?=[\s/、·（）()－–—-])~u';
            if (preg_match($fullNamePrefix, $sku)) {
                $displayName = '';
                $skuParts = preg_split('~[\s/、·（）()－–—-]+~u', $sku, -1, PREG_SPLIT_NO_EMPTY);
            } elseif ($sku === '' && preg_match($fullNamePrefix, $specification)) {
                return $specification;
            }
        }
        $parts = [$displayName, $sku, in_array($specification, [$name, $sku, ...$skuParts], true) ? '' : $specification];
        return implode(' ', array_filter($parts, static fn(string $part): bool => $part !== ''));
    }

    private static function stockByWarehouseAndSku(int $tenantId, array $items): array
    {
        if ($items === []) {
            return [];
        }
        $warehouseIds = array_unique(array_column($items, 'warehouse_id'));
        $skuIds = array_unique(array_column($items, 'sku_id'));
        $warehouseNames = Db::name('warehouse')->where('tenant_id', $tenantId)->whereIn('id', $warehouseIds)
            ->column('name', 'id');
        $skus = Db::name('goods_sku')->alias('s')->join('goods g', 'g.tenant_id=s.tenant_id AND g.id=s.goods_id')
            ->where('s.tenant_id', $tenantId)->whereIn('s.id', $skuIds)
            ->field('s.id,s.base_unit_name,g.units')->select()->toArray();
        $skuUnits = [];
        foreach ($skus as $sku) {
            $unit = trim((string)$sku['base_unit_name']);
            $skuUnits[$sku['id']] = $unit !== '' ? $unit : trim((string)$sku['units']);
        }
        $balances = $warehouseNames === [] ? [] : Db::name('warehouse_sku_balance')->alias('b')
            ->join('goods_sku s', 's.tenant_id=b.tenant_id AND s.id=b.sku_id AND s.goods_id=b.goods_id')
            ->join('goods g', 'g.tenant_id=s.tenant_id AND g.id=s.goods_id')
            ->where('b.tenant_id', $tenantId)->whereIn('b.warehouse_id', array_keys($warehouseNames))
            ->whereIn('b.sku_id', $skuIds)
            ->whereRaw('b.base_unit_id = COALESCE(NULLIF(s.base_unit_id, 0), g.unit_id)')
            ->field('b.id,b.warehouse_id,b.sku_id,b.on_hand_qty')->select()->toArray();
        $subjects = [];
        foreach ($balances as $balance) {
            $subjects[$balance['warehouse_id'] . ':' . $balance['sku_id']] = $balance;
        }
        $balanceIds = [];
        foreach ($items as $item) {
            $warehouseId = (int)$item['warehouse_id'];
            $skuId = (int)$item['sku_id'];
            if (isset($warehouseNames[$warehouseId]) && isset($skuUnits[$skuId])) {
                $key = $warehouseId . ':' . $skuId;
                $balanceIds[$key] = (int)($subjects[$key]['id'] ?? 0);
            }
        }
        $unverified = FinanceIntegration::unverifiedInventoryBalances($tenantId, $balanceIds);
        $stocks = [];
        foreach ($items as $item) {
            $warehouseId = (int)$item['warehouse_id'];
            $key = $warehouseId . ':' . $item['sku_id'];
            $balance = $subjects[$key] ?? null;
            $unit = trim((string)($skuUnits[$item['sku_id']] ?? ''));
            $ready = isset($balanceIds[$key]) && $unit !== '' && !isset($unverified[$key]);
            $stocks[$key] ??= [
                'warehouse_id' => $warehouseId, 'warehouse_name' => $warehouseNames[$warehouseId] ?? '仓库待核',
                'quantity' => $ready ? (string)($balance['on_hand_qty'] ?? '0.0000') : null,
                'unit_name' => $unit,
            ];
        }
        return $stocks;
    }
}
