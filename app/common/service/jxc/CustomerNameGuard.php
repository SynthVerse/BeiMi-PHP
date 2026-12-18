<?php

declare(strict_types=1);

namespace app\common\service\jxc;

use think\facade\Db;

/** 同一门店内，客户建档、改名和默认客户初始化共用一把锁。调用方在事务内先锁门店再查重。 */
final class CustomerNameGuard
{
    public static function lockTenant(int $tenantId): void
    {
        if ($tenantId <= 0 || !Db::name('tenant')->where('id', $tenantId)->lock(true)->find()) {
            throw new \DomainException('当前门店无效，请重新选择门店');
        }
    }

    public static function exists(int $tenantId, string $name, int $ignoreId = 0): bool
    {
        $query = Db::name('customer')->where('tenant_id', $tenantId)->where('customer_name', $name);
        if ($ignoreId > 0) {
            $query->where('id', '<>', $ignoreId);
        }
        // 锁账本或初始化默认资料可能已经读过旧快照，等待门店锁后必须读取最新提交。
        return (bool)$query->field('id')->lock(true)->find();
    }
}
