<?php

declare(strict_types=1);

namespace app\api\jxc\logic;

/** 记账准备按入口记录，日常业务按款项实际结清规则处理。 */
final class FinanceOpeningSourceCategory
{
    private const STORAGE = FinanceOpeningContract::STORAGE_ENTRIES;

    public static function semantic(array $row): string
    {
        $details = $row['details'] ?? FinanceValue::decode($row['source_snapshot'] ?? '{}')['details'] ?? [];
        $identity = [$row['category'] ?? '', $details['purpose'] ?? '', $details['refund_direction'] ?? ''];
        return (string)array_search($identity, self::STORAGE, true);
    }

    public static function entryType(string $semantic): ?string
    {
        return isset(self::STORAGE[$semantic]) ? FinanceOpeningContract::entryType($semantic) : null;
    }

    public static function constrain($query, string $sourceKind, array|string $categories, string $prefix = '')
    {
        if ($sourceKind !== 'o') { return $query->whereIn($prefix . 'category', (array)$categories); }

        $rules = array_intersect_key(self::STORAGE, array_fill_keys((array)$categories, true));
        if (!$rules) { return $query->whereRaw('1=0'); }
        $sql = implode(' OR ', array_map(static fn(array $rule): string => self::predicate($rule, $prefix), $rules));
        return $query->whereRaw('(' . $sql . ')');
    }

    public static function projection(string $sourceKind, array $categories, string $prefix = ''): string
    {
        if ($sourceKind !== 'o') { return $prefix . 'category'; }

        $clauses = [];
        foreach (array_intersect_key(self::STORAGE, array_fill_keys($categories, true)) as $semantic => $rule) {
            $clauses[] = 'WHEN ' . self::predicate($rule, $prefix) . " THEN '{$semantic}'";
        }
        return $clauses ? 'CASE ' . implode(' ', $clauses) . ' END' : 'NULL';
    }

    private static function predicate(array $rule, string $prefix): string
    {
        [$category, $purpose, $direction] = $rule;
        $conditions = ["{$prefix}category='{$category}'"];
        if ($purpose !== '') {
            $conditions[] = "JSON_UNQUOTE(JSON_EXTRACT({$prefix}source_snapshot,'$.details.purpose'))='{$purpose}'";
        }
        if ($direction !== '') {
            $conditions[] = "JSON_UNQUOTE(JSON_EXTRACT({$prefix}source_snapshot,'$.details.refund_direction'))='{$direction}'";
        }
        return '(' . implode(' AND ', $conditions) . ')';
    }
}
