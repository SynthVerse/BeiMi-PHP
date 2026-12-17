<?php

declare(strict_types=1);

namespace app\common\service\jxc;

use think\facade\Db;

final class StoreFinanceStart
{
    public static function initialize(int $tenant, int $createdAt, int $owner, bool $emptyDraft = false): void
    {
        $date = (new \DateTimeImmutable('@' . $createdAt))->setTimezone(new \DateTimeZone('Asia/Shanghai'))->format('Y-m-d');
        $actor = json_encode(['id' => $owner, 'type' => 'user'], JSON_THROW_ON_ERROR);
        $preparation = [
            'tenant_id' => $tenant, 'activation_date' => $date, 'version' => 1,
            'operator_id' => $owner, 'update_time' => $createdAt,
        ];
        $book = [
            'tenant_id' => $tenant, 'status' => 'active', 'version' => 1,
            'reviews' => json_encode(['_guide' => ['mode' => 'automatic', 'operating_date' => $date]], JSON_THROW_ON_ERROR),
            'confirmed_snapshot' => '{}', 'created_by' => $actor, 'last_modified_by' => $actor,
            'create_time' => $createdAt, 'update_time' => $createdAt, 'confirmed_at' => $createdAt,
        ];
        if ($emptyDraft) {
            Db::name('finance_preparation')->duplicate(array_diff_key($preparation, ['tenant_id' => true]))->insert($preparation);
            Db::name('finance_opening_book')->duplicate(array_diff_key($book, ['tenant_id' => true]))->insert($book);
            return;
        }
        Db::name('finance_preparation')->insert($preparation);
        Db::name('finance_opening_book')->insert($book);
    }
}
