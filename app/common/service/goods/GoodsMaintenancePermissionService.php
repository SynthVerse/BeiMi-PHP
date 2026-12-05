<?php

declare(strict_types=1);

namespace app\common\service\goods;

use app\common\service\jxc\StoreMembershipService;
use app\tenantapi\logic\auth\AuthLogic;

final class GoodsMaintenancePermissionService
{
    public const MAINTAIN_PERMISSION = 'goods.tenant_goods/add';

    public static function canMaintain(): bool
    {
        $adminInfo = request()->adminInfo ?? null;
        if (!is_array($adminInfo)) {
            return false;
        }

        $tenantId = (int)(request()->tenantId ?? 0);
        $fromUserToken = (bool)(request()->jxcFromUserToken ?? false);
        $adminId = (int)(request()->adminId ?? 0);
        $userId = (int)(request()->userId ?? 0);
        $principalId = $fromUserToken ? $userId : $adminId;
        if ($tenantId <= 0
            || $principalId <= 0
            || $tenantId !== (int)($adminInfo['tenant_id'] ?? 0)
            || $principalId !== (int)($adminInfo['admin_id'] ?? 0)
        ) {
            return false;
        }

        if ($fromUserToken) {
            return StoreMembershipService::isOperatingOwner($userId, $tenantId);
        }

        if ((int)($adminInfo['root'] ?? 0) === 1) {
            return true;
        }

        return in_array(
            self::MAINTAIN_PERMISSION,
            AuthLogic::getAuthByAdminId($adminId),
            true
        );
    }

}
