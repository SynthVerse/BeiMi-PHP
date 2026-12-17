<?php

declare(strict_types=1);

namespace tests\unit;

use app\api\jxc\logic\FinanceOpeningGuide;
use app\api\jxc\logic\FinanceOpeningService;
use app\api\jxc\logic\FinanceSetupLogic;
use think\facade\Db;

/** 构造旧版已经提交的期初记录，覆盖升级后遗留资料的读取与核验。 */
final class FinanceOpeningLegacyFixture
{
    public static function pending(int $tenant, int $adminId): array
    {
        $book = Db::name('finance_opening_book')->where('tenant_id', $tenant);
        $snapshot = (new FinanceOpeningService($tenant, ['type' => 'tenant_admin', 'id' => $adminId]))->snapshot();
        $basis = [$snapshot['preparation_version'], $snapshot['activation_date'], $snapshot['categories'], $snapshot['items']];
        $reviews = json_decode((string)$book->value('reviews'), true, 512, JSON_THROW_ON_ERROR);
        if (($snapshot['guide']['mode'] ?? '') === 'carryover') {
            $reviews['_guide']['submitted_business_basis'] = (new FinanceOpeningGuide($tenant))->businessBasis();
        }
        Db::name('finance_opening_book')->where('tenant_id', $tenant)->update([
            'status' => 'pending', 'version' => (int)$snapshot['version'] + 1,
            'submitted_hash' => hash('sha256', json_encode($basis, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)),
            'reviews' => json_encode($reviews, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]);
        return FinanceSetupLogic::opening();
    }
}
