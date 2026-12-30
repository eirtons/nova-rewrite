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

    /** 局部小幅扩写目标增加比例余量，避免模型按紧绷字数输出后再次跌破下限回退全文修订。 */
    public static function expansionWords(int $gap, int $buffer = 25): int
    {
        return max(15, $gap + max($buffer, (int) ceil($gap * 0.35)));
    }
}
