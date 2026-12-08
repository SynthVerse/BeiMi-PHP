<?php

namespace app\api\jxc\lists;

use app\api\jxc\logic\GoodsLogic;
use app\common\lists\BaseDataLists;
use app\common\model\jxc\Goods;
use app\common\model\jxc\GoodsSupplier;
use app\common\service\goods\GoodsAliasService;
use think\facade\Db;

class GoodsLists extends BaseDataLists
{
    protected function baseQuery()
    {
        $query = Goods::field([
            'id',
            'name',
            'product_code',
            'units',
            'unit_id',
            'price',
            'cost',
            'stock',
            'category_id',
            'primary_supplier_id',
            'is_disabled',
            'remark',
            'create_time',
            'update_time',
        ]);

        $supplierId = (int)($this->params['supplier_id'] ?? 0);
        $keyword = trim((string)($this->params['keyword'] ?? $this->params['name'] ?? $this->params['product_name'] ?? ''));
        if ($keyword !== '') {
            $aliasGoodsIds = GoodsAliasService::matchingTenantGoodsIds((int)(request()->tenantId ?? 0), $keyword);
            $query->where(function ($builder) use ($keyword, $aliasGoodsIds, $supplierId) {
                $builder->whereLike('name', '%' . $keyword . '%')
                    ->whereOr('product_code', 'like', '%' . $keyword . '%')
                    ->whereOr('units', 'like', '%' . $keyword . '%');
                if ($aliasGoodsIds !== []) {
                    $builder->whereOr('id', 'in', $aliasGoodsIds);
                }
                if ((int)($this->params['purchase_search'] ?? 0) === 1) {
                    $builder->whereOr('id', 'in', $this->purchaseSupplierGoods($keyword, $supplierId));
                }
            });
        }

        $categoryId = $this->params['category_id'] ?? '';
        if ($categoryId !== '') {
            $query->where('category_id', (int)$categoryId);
        }

        $unitId = $this->params['unit_id'] ?? $this->params['units_id'] ?? '';
        if ($unitId !== '') {
            $query->where('unit_id', (int)$unitId);
        }

        if ($supplierId > 0) {
            $relation = (string)($this->params['supplier_relation'] ?? 'any');
            if ((int)($this->params['purchase_search'] ?? 0) === 1) {
                $query->whereIn('id', $this->purchaseSupplierGoods('', $supplierId));
            } elseif ($relation === 'primary') {
                $query->where('primary_supplier_id', $supplierId);
            } else {
                $goodsIds = GoodsSupplier::where('supplier_id', $supplierId)->column('goods_id');
                $query->whereIn('id', $goodsIds ?: [0]);
            }
        }

        $stockStatus = (string)($this->params['stock_status'] ?? '');
        if ($stockStatus !== '') {
            if (in_array($stockStatus, ['out', 'empty', '0'], true)) {
                $query->where('stock', '<=', 0);
            } elseif (in_array($stockStatus, ['warning', 'low'], true)) {
                $query->where('stock', '>', 0)->where('stock', '<=', 10);
            } elseif (in_array($stockStatus, ['normal', 'enough'], true)) {
                $query->where('stock', '>', 10);
            }
        }

        $isDisabled = $this->params['is_disabled'] ?? '';
        if ((int)($this->params['purchase_search'] ?? 0) === 1) {
            $query->where('is_disabled', 0);
        } elseif ($isDisabled !== '') {
            $query->where('is_disabled', (int)$isDisabled);
        } else {
            $status = $this->params['status'] ?? '';
            if ($status !== '') {
                $disabledStatus = GoodsLogic::normalizeDisabledStatus($status);
                if ($disabledStatus !== null) {
                    $query->where('is_disabled', $disabledStatus);
                }
            }
        }

        // 默认排除已归档商品
        $isArchived = $this->params['is_archived'] ?? '';
        if ($isArchived !== '') {
            $query->where('is_archived', (int)$isArchived);
        } else {
            $query->where('is_archived', 0);
        }

        return $query->order(['id' => 'desc']);
    }

    public function lists(): array
    {
        $lists = $this->baseQuery()
            ->limit($this->limitOffset, $this->limitLength)
            ->select()
            ->toArray();

        $lists = GoodsLogic::attachSupplierSummary($lists);
        $keyword = trim((string)($this->params['keyword'] ?? $this->params['name'] ?? ''));
        if (!$lists || $keyword === '' || (int)($this->params['purchase_search'] ?? 0) !== 1) {
            return $lists;
        }
        $matches = [];
        foreach ($this->purchaseSuppliers($keyword, (int)($this->params['supplier_id'] ?? 0))
            ->whereIn('gs.goods_id', array_column($lists, 'id'))
            ->field('gs.goods_id,gs.sku_id,gs.supplier_id,v.supplier_name')->order('gs.supplier_id,gs.sku_id')->select() as $row) {
            $supplierId = (int)$row['supplier_id'];
            $supplier =& $matches[$row['goods_id']][$supplierId];
            $supplier ??= ['id' => $supplierId, 'supplier_id' => $supplierId, 'supplier_name' => $row['supplier_name'], 'sku_ids' => []];
            $supplier['sku_ids'][] = (int)$row['sku_id'];
            unset($supplier);
        }
        foreach ($lists as &$item) {
            $item['matched_suppliers'] = array_values($matches[$item['id']] ?? []);
        }
        unset($item);
        return $lists;
    }

    private function purchaseSuppliers(string $keyword, int $supplierId = 0)
    {
        $tenantId = (int)(request()->tenantId ?? 0);
        $query = Db::name('goods_supplier')->alias('gs')
            ->join('vendor v', 'v.id = gs.supplier_id AND v.tenant_id = gs.tenant_id')
            ->join('goods_sku sku', 'sku.id = gs.sku_id AND sku.goods_id = gs.goods_id AND sku.tenant_id = gs.tenant_id')
            ->where('gs.tenant_id', $tenantId)->where('gs.status', 1)
            ->where('v.is_disabled', 0)->where('sku.status', 1)->where('sku.purchase_status', 1);
        if ($keyword !== '') {
            $query->whereLike('v.supplier_name', '%' . addcslashes($keyword, '%_\\') . '%');
        }
        if ($supplierId > 0) {
            $query->where('gs.supplier_id', $supplierId);
        }
        return $query;
    }

    private function purchaseSupplierGoods(string $keyword, int $supplierId)
    {
        $query = $this->purchaseSuppliers($keyword, $supplierId)->field('gs.goods_id');
        $query->parseOptions();
        $sql = $query->getConnection()->getBuilder()->select($query);
        return Db::raw($sql, $query->getBind());
    }

    public function count(): int
    {
        return $this->baseQuery()->count();
    }
}
