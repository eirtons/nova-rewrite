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

    /**
     * 修订验收底线：只守住分级后的 $minimum 绝对底线并防止极端腰斩（< 60%），
     * 避免把删掉重复/AI 套话后的精简干净稿误杀（不再死卡初稿 80%/75%）。
     */
    public static function acceptFloor(int $current, int $minimum, bool $isExpand = false, float $retain = 0.60): int
    {
        if ($isExpand) {
            return $minimum;
        }

        $safeRatio = min(0.75, max(0.50, $retain));

        return max($minimum, (int) floor($current * $safeRatio));
    }

    /** 稿件已达标且仅需删改时，避免追高目标字数。 */
    public static function target(int $current, int $minimum, int $target, bool $trim): int
    {
        return max($minimum, $trim && $current >= $minimum ? min($target, $current) : $target);
    }

    /** 局部小幅扩写目标增加比例余量，避免模型按紧绷字数输出后再次跌破下限回退全文修订。 */
    public static function expansionWords(int $gap, int $buffer = 25, float $ratio = 0.35): int
    {
        return max(15, $gap + max($buffer, (int) ceil($gap * $ratio)));
    }

    /** 局部扩写稳妥余量（+45 词 / 50% 比例），降低 below_min_words_after_patch 回退率。 */
    public static function patchExpansionWords(int $gap): int
    {
        return self::expansionWords($gap, 45, 0.50);
    }

    /**
     * 按源稿实质词数分级计算字数预算（220–450 词下限 ~380 词、450–800 词 ~500 词、800+ 词 ~600 词），
     * 防止短源稿被迫注水复读或修订删套话后被一刀切 600 误杀。
     *
     * @return array{0: int, 1: int} [targetWords, minWords]
     */
    public static function tieredWordTargets(
        int $sourceWords,
        int $shortMin = 380,
        int $midMin = 500,
        int $longMin = 600,
        int $maxTarget = 1100,
    ): array {
        $sourceWords = max(0, $sourceWords);
        $shortMin = max(300, $shortMin);
        $midMin = max($shortMin, $midMin);
        $longMin = max($midMin, $longMin);

        if ($sourceWords < 450) {
            $target = max($shortMin + 70, min(520, (int) round(max(450, $sourceWords * 1.15) / 10) * 10));

            return [$target, $shortMin];
        }
        if ($sourceWords < 800) {
            $target = max(600, min(720, (int) round($sourceWords * 0.90 / 10) * 10));

            return [$target, $midMin];
        }

        $target = min($maxTarget, max(750, (int) round($sourceWords * 0.85 / 10) * 10));

        return [$target, $longMin];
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
