<?php

declare(strict_types=1);

namespace CorePanel\Support\TableBuilder;

use Closure;

final class PageSize
{
    public const ALL_LIMIT = 100;

    public static function isAll(mixed $value): bool
    {
        return $value === 'all';
    }

    public static function resolve(mixed $value, int $default, ?int $maximum = 100, ?int $total = null): int
    {
        if (self::isAll($value) && $total !== null && self::canShowAll($total, $maximum)) {
            return max(1, $total);
        }

        $size = max(1, is_numeric($value) ? (int) $value : $default);

        return $maximum === null ? $size : min($size, $maximum);
    }

    /** @return int|Closure(int): int */
    public static function forQuery(mixed $value, int $default, ?int $maximum = 100): int|Closure
    {
        return self::isAll($value)
            ? static fn (int $total): int => self::resolve($value, $default, $maximum, $total)
            : self::resolve($value, $default, $maximum);
    }

    /** @return array{canShowAll: bool, showAll: bool} */
    public static function state(mixed $value, int $total, ?int $maximum = null): array
    {
        $canShowAll = self::canShowAll($total, $maximum);

        return ['canShowAll' => $canShowAll, 'showAll' => $canShowAll && self::isAll($value)];
    }

    private static function canShowAll(int $total, ?int $maximum): bool
    {
        return $total <= min($maximum ?? self::ALL_LIMIT, self::ALL_LIMIT);
    }
}
