<?php

declare(strict_types=1);

namespace app\api\jxc\lists;

use app\common\lists\BaseDataLists;
use app\common\validate\ListsValidate;
use think\db\Query;

abstract class TradeOrderLists extends BaseDataLists
{
    protected function listValidator(): ListsValidate
    {
        $validator = parent::listValidator()->rule([
            'start_time' => [static fn ($start) => self::timestamp($start) !== null ?: '搜索的开始时间不正确'],
            'end_time' => [static function ($end, array $params) {
                $endTime = self::timestamp($end);
                $startTime = self::timestamp($params['start_time'] ?? null);
                return $endTime !== null && ($endTime === 0 || $endTime >= $startTime)
                    ?: '搜索的结束时间不正确或早于开始时间';
            }],
        ]);
        if (self::includesGoods(request()->get())) {
            $validator->rule('keyword', 'string', '搜索关键词格式不正确');
        }
        return $validator;
    }

    protected function applyDateBounds(Query $orders): void
    {
        $start = self::timestamp($this->params['start_time'] ?? null);
        $end = self::timestamp($this->params['end_time'] ?? null);
        if ($start > 0) {
            $orders->where('datetimesingle', '>=', $start);
        }
        if ($end > 0) {
            $orders->where('datetimesingle', '<=', $end);
        }
    }

    protected function keywordSearch(int $tenantId, string $orderType, string $partyField): TradeOrderKeywordSearch
    {
        $keyword = $this->params['keyword'] ?? $this->params['order_sn'] ?? $this->params[$partyField] ?? '';
        return new TradeOrderKeywordSearch(
            $tenantId,
            $orderType,
            is_scalar($keyword) ? trim((string)$keyword) : '',
            self::includesGoods($this->params)
        );
    }

    private static function includesGoods(array $params): bool
    {
        return in_array($params['include_goods'] ?? null, [1, '1'], true);
    }

    private static function timestamp(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return 0;
        }
        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            $timestamp = (int)$value;
        } else {
            $timestamp = is_string($value) && !is_numeric($value) ? strtotime($value) : false;
        }
        return $timestamp !== false && $timestamp >= 0 ? $timestamp : null;
    }
}
