<?php

declare(strict_types=1);

namespace tests\unit;

use app\api\jxc\logic\FinanceAccess;
use app\api\jxc\logic\FinanceLedger;
use app\api\jxc\logic\FinanceReportExports;
use app\api\jxc\logic\TodoAccessScope;
use PHPUnit\Framework\TestCase;

final class SingleStoreJxcAuthorityTest extends TestCase
{
    private const TENANT_ID = 830420;
    private const OPERATOR_ID = 217;

    protected function setUp(): void
    {
        $request = request();
        $request->tenantId = self::TENANT_ID;
        $request->adminId = self::OPERATOR_ID;
        $request->userId = self::OPERATOR_ID;
        $request->adminInfo = ['tenant_id' => self::TENANT_ID, 'root' => 1];
        $request->jxcFromUserToken = false;
    }

    protected function tearDown(): void
    {
        $request = request();
        unset($request->tenantId, $request->adminId, $request->userId, $request->adminInfo, $request->jxcFromUserToken, $request->todoAccessScope);
    }

    public function test_jxc_tenant_admin_uses_current_tenant_and_root_without_employee_grants(): void
    {
        self::assertTrue(FinanceAccess::requireOperator());
        self::assertSame('tenant_admin', FinanceAccess::actor()['type']);
        $rootScope = TodoAccessScope::snapshot();

        request()->adminInfo = ['tenant_id' => self::TENANT_ID, 'root' => 0];
        self::assertFalse(FinanceAccess::requireOperator());
        self::assertNotSame(TodoAccessScope::version($rootScope), TodoAccessScope::version(TodoAccessScope::snapshot()));

        request()->adminInfo = ['tenant_id' => self::TENANT_ID + 1, 'root' => 1];
        self::assertFalse(FinanceAccess::owner());
    }

    public function test_preparing_a_cross_store_report_export_is_rejected(): void
    {
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('仅可导出当前门店的报表');
        FinanceReportExports::execute(new FinanceLedger(self::TENANT_ID), 'prepare', [
            'report' => 'profit',
            'expected_tenant_id' => self::TENANT_ID,
            'idempotency_key' => 'single-store-export-test',
            'scope' => 'managed',
        ]);
    }
}
