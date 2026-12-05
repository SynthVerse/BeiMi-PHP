<?php

declare(strict_types=1);

namespace tests\unit;

use PHPUnit\Framework\TestCase;

final class GoodsMaintenanceAuthorizationContractTest extends TestCase
{
    public function test_user_token_goods_maintenance_uses_store_membership_authority(): void
    {
        $service = self::source('app/common/service/goods/GoodsMaintenancePermissionService.php');

        self::assertStringContainsString(
            'use app\\common\\service\\jxc\\StoreMembershipService;',
            $service,
        );
        self::assertStringContainsString(
            'StoreMembershipService::isOperatingOwner($userId, $tenantId)',
            $service,
        );
        self::assertStringNotContainsString(
            "|| (bool)(request()->jxcFromUserToken ?? false)",
            $service,
        );
    }

    public function test_tenant_admin_goods_maintenance_keeps_its_own_menu_authority(): void
    {
        $service = self::source('app/common/service/goods/GoodsMaintenancePermissionService.php');
        self::assertStringContainsString("public const MAINTAIN_PERMISSION = 'goods.tenant_goods/add';", $service);
        self::assertStringContainsString('AuthLogic::getAuthByAdminId($adminId)', $service);
        self::assertStringNotContainsString('employee_permission', $service);
    }

    private static function source(string $path): string
    {
        $source = file_get_contents($path);
        self::assertNotFalse($source);
        return $source;
    }
}
