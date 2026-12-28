<?php

namespace Inova\NovaRewrite\Pipeline;

final class RevisionBudget
{
    private const TRIM_ISSUES = ['repeat_8gram', 'repetition', 'low_value'];

    public static function trimOnly(array $codes): bool
    {
        return $codes !== [] && array_diff($codes, self::TRIM_ISSUES) === [];
    }

    public static function floor(int $current, int $minimum, float $retain = 0.90): int
    {
        return max($minimum, (int) floor($current * $retain));
    }

    /** 稿件已达标且仅需删改时，避免追高目标字数。 */
    public static function target(int $current, int $minimum, int $target, bool $trim): int
    {
        return max($minimum, $trim && $current >= $minimum ? min($target, $current) : $target);
    }
}
