<?php

declare(strict_types=1);

namespace app\api\jxc\logic;

use think\facade\Db;

/** 旧业务入口与新账套共用准备行锁；仅启用门店切换财务记账路径。 */
final class FinanceIntegration
{
    public static function active(): bool
    {
        return self::installed() && self::bookOperating(Db::name('finance_opening_book')->where('tenant_id', FinanceAccess::tenant())->find());
    }

    public static function bookOperating(?array $book): bool
    {
        return ($book['status'] ?? '') === 'active' || !empty(json_decode($book['reviews'] ?? '{}', true)['_guide']['operating_started_at']);
    }

    public static function openingPending(int $tenant, string $category, ?string $through = null): bool
    {
        if (!FinanceOpeningCategory::supported($category)) { return false; }
        $entryType = FinanceOpeningSourceCategory::entryType($category);
        if ($entryType === null) { return false; }
        $book = Db::name('finance_opening_book')->where('tenant_id',$tenant)->field('status,reviews')->find();
        if (!self::bookOperating($book)) { return false; }
        $reviews = FinanceValue::decode($book['reviews']);
        if ($category === 'receivable' && FinanceCustomerOpening::tradingAfterReview($tenant, $reviews, $through ?? date('Y-m-d'))) { return true; }
        return $book['status'] !== 'active' && empty($reviews['_guide']['published_categories'][$entryType]);
    }

    public static function inventoryReady(int $warehouseId, int $skuId): bool
    {
        $tenant = FinanceAccess::tenant();
        $guide = self::pendingInventoryGuide($tenant, true);
        if ($guide === null || !empty($guide['stock_checked'][$warehouseId . ':' . $skuId])) { return true; }
        $subject = Db::name('warehouse_sku_balance')->where(['tenant_id'=>$tenant,'warehouse_id'=>$warehouseId,'sku_id'=>$skuId])->lock(true)->find();
        return $subject && (bool)Db::name('finance_opening_source')->where(['tenant_id'=>$tenant,'category'=>'inventory','subject_id'=>$subject['id']])->lock(true)->find();
    }

    /** @param array<string, int> $balances 以仓库:SKU 为键的余额 ID，尚无余额时为 0 */
    public static function unverifiedInventoryBalances(int $tenantId, array $balances): array
    {
        if ($balances === []) { return []; }
        $guide = self::pendingInventoryGuide($tenantId, false);
        if ($guide === null) { return []; }
        $ids = array_filter(array_values($balances));
        $reviewed = $ids === [] ? [] : Db::name('finance_opening_source')->where('tenant_id', $tenantId)
            ->where('category', 'inventory')->whereIn('subject_id', $ids)->column('subject_id');
        $reviewed = array_fill_keys($reviewed, true);
        return array_filter($balances, static fn(int $id, string $key): bool =>
            empty($guide['stock_checked'][$key]) && !isset($reviewed[$id]), ARRAY_FILTER_USE_BOTH);
    }

    private static function pendingInventoryGuide(int $tenantId, bool $forUpdate): ?array
    {
        if (!self::installed()) { return null; }
        $book = Db::name('finance_opening_book')->where('tenant_id', $tenantId)->lock($forUpdate)->find();
        $guide = json_decode($book['reviews'] ?? '{}', true)['_guide'] ?? [];
        if (($book['status'] ?? '') === 'active' || empty($guide['operating_started_at'])
            || !empty($guide['published_categories']['inventory'])) {
            return null;
        }
        return $guide;
    }

    public static function lock(): bool
    {
        if (!self::installed()) { return false; }
        Db::name('finance_preparation')->duplicate(['tenant_id'])->insert(['tenant_id' => FinanceAccess::tenant()]);
        Db::name('finance_preparation')->where('tenant_id', FinanceAccess::tenant())->lock(true)->find();
        $book = Db::name('finance_opening_book')->where('tenant_id', FinanceAccess::tenant())->lock(true)->find();
        if (self::bookOperating($book)) { return true; }
        // 存量门店在承接期间继续原经营；真正空白门店须先明确记账起点。
        // 同一准备行锁保证检查、业务写入与期初确认不会并行跨过启用边界。
        if (!(new FinanceOpeningGuide(FinanceAccess::tenant()))->legacyOperatingAllowed()) {
            throw new \DomainException('请先选择从零开始记账或接续已有经营，再办理门店业务');
        }
        return false;
    }

    private static function installed(): bool
    {
        $table = Db::name('finance_opening_book')->getTable();
        // 旧门店尚未运行新迁移时保留旧流程；连接错误不能被当成未启用。
        return Db::query('SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=? LIMIT 1', [$table]) !== [];
    }
}
