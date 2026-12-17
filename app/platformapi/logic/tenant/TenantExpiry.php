<?php
declare(strict_types=1);

namespace app\platformapi\logic\tenant;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final class TenantExpiry
{
    public static function afterLastDay(string $value): int
    {
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('Asia/Shanghai'));
        if (!$day || $day->format('Y-m-d') !== $value) {
            throw new InvalidArgumentException('请选择有效的截止日期');
        }
        return $day->modify('+1 day')->getTimestamp();
    }

    public static function lastDay(int $expiresAt): string
    {
        if ($expiresAt <= 0) { return ''; }
        return (new DateTimeImmutable('@' . ($expiresAt - 1)))->setTimezone(new DateTimeZone('Asia/Shanghai'))->format('Y-m-d');
    }
}
