<?php
declare(strict_types=1);

namespace tests\unit;

use app\platformapi\logic\FileLogic;
use app\platformapi\logic\tenant\TenantExpiry;
use app\platformapi\logic\tenant\TenantLogic;
use PHPUnit\Framework\TestCase;
use think\facade\Db;

final class PlatformOperationScopeTest extends TestCase
{
    private array $temporary = [];

    private function temporaryTable(string $table, string $columns): void
    {
        Db::execute("CREATE TEMPORARY TABLE la_{$table} ({$columns}) ENGINE=InnoDB");
        $this->temporary[] = $table;
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->temporary) as $table) {
            Db::execute("DROP TEMPORARY TABLE IF EXISTS la_{$table}");
            if ($table === 'tenant_admin') {
                Db::connect()->getSchemaInfo('la_tenant_admin', true);
            }
        }
    }

    public function test_expiry_round_trip_and_invalid_dates(): void
    {
        self::assertSame(strtotime('2026-12-17T00:00:00+08:00'), TenantExpiry::afterLastDay('2026-12-16'));
        self::assertSame('2024-02-29', TenantExpiry::lastDay(TenantExpiry::afterLastDay('2024-02-29')));
        $this->expectException(\InvalidArgumentException::class);
        TenantExpiry::afterLastDay('2026-02-29');
    }

    public function test_restore_keeps_disabled_accounts_and_discards_sessions(): void
    {
        $this->temporaryTable('tenant', 'id INT PRIMARY KEY, sn VARCHAR(64), disable INT, delete_time INT NULL, update_time INT, domain_alias VARCHAR(32), domain_alias_enable INT');
        // 模拟同进程前置用例已经通过 ORM 读取过正式测试表。
        Db::connect()->getTableFields('la_tenant_admin');
        $this->temporaryTable('tenant_admin', 'id INT PRIMARY KEY, tenant_id INT, disable INT, disable_before_recycle INT NULL, update_time INT, delete_time INT NULL');
        Db::connect()->getSchemaInfo('la_tenant_admin', true);
        self::assertContains('disable_before_recycle', Db::connect()->getTableFields('la_tenant_admin'));
        $this->temporaryTable('tenant_admin_session', 'id INT PRIMARY KEY, admin_id INT, token VARCHAR(64), expire_time INT, update_time INT');
        $this->temporaryTable('tenant_closure_receipt', 'id INT PRIMARY KEY, tenant_id INT');
        Db::name('tenant')->insert(['id' => 45,'sn' => 'test-restore','disable' => 0,'domain_alias_enable' => 1]);
        foreach ([1 => 0, 2 => 1] as $id => $disabled) {
            Db::name('tenant_admin')->insert(['id'=>$id,'tenant_id'=>45,'disable'=>$disabled]);
        }
        Db::name('tenant_admin_session')->insert(['id'=>1,'admin_id'=>1,'token'=>'scope-test-only','expire_time'=>time()+3600]);
        self::assertTrue(TenantLogic::delete(['id'=>45]), TenantLogic::getError());
        self::assertSame(2, Db::name('tenant_admin')->where('disable',1)->count());
        // Represents an account with no recoverable snapshot.
        Db::name('tenant_admin')->insert(['id'=>3,'tenant_id'=>45,'disable'=>1]);
        self::assertTrue(TenantLogic::restore(['id'=>45]), TenantLogic::getError());
        self::assertSame([0,1,1], array_map('intval', Db::name('tenant_admin')->order('id')->column('disable')));
        self::assertLessThanOrEqual(time(), (int)Db::name('tenant_admin_session')->value('expire_time'));
    }

    public function test_folder_preview_counts_files_without_children_and_rechecks_contents(): void
    {
        $this->temporaryTable('file_cate', 'id INT PRIMARY KEY, name VARCHAR(32), pid INT, delete_time INT NULL, update_time INT');
        $this->temporaryTable('file', 'id INT PRIMARY KEY, cid INT, uri VARCHAR(64), delete_time INT NULL');
        Db::name('file_cate')->insert(['id'=>7,'name'=>'相册','pid'=>0]);
        Db::name('file')->insert(['id'=>1,'cid'=>7,'uri'=>'fixture-only']);
        $preview = FileLogic::delCate(['id'=>7,'mode'=>'preview']);
        self::assertSame([0,1], [$preview['folder_count'], $preview['file_count']]);
        Db::name('file')->insert(['id'=>2,'cid'=>7,'uri'=>'changed-fixture']);
        try {
            FileLogic::delCate(['id'=>7,'version'=>$preview['version']]);
            self::fail('目录内容变化应重新预览');
        } catch (\DomainException $exception) {
            self::assertStringContainsString('已变化', $exception->getMessage());
        }
        self::assertSame(2, Db::name('file')->count());
    }
}
