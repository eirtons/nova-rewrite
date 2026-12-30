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

    /**
     * 按原文词数动态计算目标词数与硬下限：短稿温和克制（避免注水重复），长稿平滑封顶控制成本。
     *
     * @return array{0: int, 1: int} [targetWords, minWords]
     */
    public static function wordTargets(int $sourceWords, int $defaultMin = 650, int $defaultTarget = 820): array
    {
        $sourceWords = max(0, $sourceWords);
        $baseFloor = max(300, min(600, $defaultMin));

        if ($sourceWords < 220) {
            return [max($baseFloor + 20, 620), $baseFloor];
        }
        if ($sourceWords < 360) {
            return [max($baseFloor + 50, 650), $baseFloor];
        }
        if ($sourceWords < 520) {
            $min = max($baseFloor, min($defaultMin, 620));

            return [max($min + 70, 690), $min];
        }
        if ($sourceWords < 750) {
            return [max($defaultMin + 110, 760), $defaultMin];
        }

        $target = min(1150, max($defaultTarget, (int) round($sourceWords * 0.95)));
        $min = max($defaultMin, min(850, (int) round($sourceWords * 0.75)));

        return [$target, $min];
    }
}
