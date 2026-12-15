<?php

declare(strict_types=1);

namespace tests\unit;

use ChengXing\Migration\MigrationSqlPreprocessor;
use PDO;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/scripts/lib/MigrationSqlPreprocessor.php';

final class SingleOwnerCleanupMigrationTest extends TestCase
{
    public function test_cleanup_is_repeatable_and_preserves_owner_and_purchase_print_records(): void
    {
        // Bootstrap has already validated the dedicated loopback test database.
        $db = parse_ini_file(dirname(__DIR__, 2) . '/.env.testing', true, INI_SCANNER_RAW)['DATABASE'];
        $pdo = new PDO(
            sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $db['HOSTNAME'], $db['HOSTPORT'], $db['DATABASE']),
            $db['USERNAME'],
            $db['PASSWORD'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $prefix = 'owner_cleanup_' . bin2hex(random_bytes(4)) . '_';
        $retired = ['tenant_invite', 'tenant_relation', 'employee_process', 'employee_permission', 'employee',
            'finance_employee_expense_revision', 'finance_employee_expense', 'finance_salary_revision', 'finance_salary_result',
            'customer_report_processing_group_process', 'work_process', 'fulfillment_paper_copy',
            'fulfillment_print_log', 'fulfillment_ticket_control'];
        $migration = dirname(__DIR__, 2) . '/database/migrations/20261204_000001_retire_single_owner_legacy.sql';
        $sql = MigrationSqlPreprocessor::prepare((string)file_get_contents($migration), $prefix);

        try {
            foreach ($retired as $suffix) {
                $pdo->exec("CREATE TABLE `{$prefix}{$suffix}` (id int PRIMARY KEY)");
            }
            $pdo->exec("CREATE TABLE `{$prefix}tenant_member` (user_id int, tenant_id int, role varchar(16))");
            $pdo->exec("INSERT INTO `{$prefix}tenant_member` VALUES (9, 1, 'owner')");
            $pdo->exec("CREATE TABLE `{$prefix}purchase_plan_sheet` (id int PRIMARY KEY, status varchar(16), print_permission varchar(40))");
            $pdo->exec("INSERT INTO `{$prefix}purchase_plan_sheet` VALUES (3, 'pending', 'task.reprint')");

            for ($attempt = 0; $attempt < 2; $attempt++) {
                foreach (array_filter(array_map('trim', preg_split('/;\s*[\r\n]+/', $sql) ?: [])) as $statement) {
                    $handle = $pdo->prepare($statement);
                    $handle->execute();
                    $handle->closeCursor();
                }

                $tableExists = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
                foreach ($retired as $suffix) {
                    $tableExists->execute([$prefix . $suffix]);
                    self::assertSame(0, (int)$tableExists->fetchColumn());
                }
                self::assertSame('owner', $pdo->query("SELECT role FROM `{$prefix}tenant_member` WHERE user_id=9 AND tenant_id=1")->fetchColumn());
                self::assertSame('pending', $pdo->query("SELECT status FROM `{$prefix}purchase_plan_sheet` WHERE id=3")->fetchColumn());
                self::assertSame([], $pdo->query("SHOW COLUMNS FROM `{$prefix}purchase_plan_sheet` LIKE 'print_permission'")->fetchAll());
            }
        } finally {
            foreach ([...$retired, 'tenant_member', 'purchase_plan_sheet'] as $suffix) {
                $pdo->exec("DROP TABLE IF EXISTS `{$prefix}{$suffix}`");
            }
        }
    }
}
