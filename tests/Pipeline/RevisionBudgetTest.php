<?php

namespace Inova\NovaRewrite\Tests\Pipeline;

use Inova\NovaRewrite\Pipeline\RevisionBudget;
use PHPUnit\Framework\TestCase;

class RevisionBudgetTest extends TestCase
{
    public function test_floor_respects_the_site_minimum_and_retention_policy(): void
    {
        $this->assertSame(600, RevisionBudget::floor(450, 600));
        $this->assertSame(720, RevisionBudget::floor(801, 600));
        $this->assertSame(680, RevisionBudget::floor(801, 600, 0.85));
    }

    public function test_trim_target_only_caps_qualified_drafts(): void
    {
        $this->assertFalse(RevisionBudget::trimOnly([]));
        $this->assertFalse(RevisionBudget::trimOnly(['repetition', 'too_short']));
        $this->assertTrue(RevisionBudget::trimOnly(['low_value', 'repeat_8gram']));
        $this->assertSame(800, RevisionBudget::target(800, 600, 1200, true));
        $this->assertSame(600, RevisionBudget::target(800, 600, 500, true));
        $this->assertSame(1200, RevisionBudget::target(500, 600, 1200, true));
        $this->assertSame(1200, RevisionBudget::target(800, 600, 1200, false));
    }

    public function test_expansion_words_includes_realistic_buffer_for_partial_patch(): void
    {
        $this->assertSame(35, RevisionBudget::expansionWords(10));
        $this->assertSame(65, RevisionBudget::expansionWords(40));
        $this->assertSame(135, RevisionBudget::expansionWords(100));
    }

    public function test_word_targets_scale_gently_for_short_sources_and_cap_long_sources(): void
    {
        $this->assertSame([620, 600], RevisionBudget::wordTargets(180));
        $this->assertSame([650, 600], RevisionBudget::wordTargets(300));
        $this->assertSame([690, 620], RevisionBudget::wordTargets(450));
        $this->assertSame([760, 650], RevisionBudget::wordTargets(620));
        $this->assertSame([1150, 850], RevisionBudget::wordTargets(1600));
    }

    public function test_tiered_word_targets_and_accept_floor_prevent_false_rejections(): void
    {
        // 分级字数预算：220-450 -> min 380；450-800 -> min 500；800+ -> min 600
        [$shortTarget, $shortMin] = RevisionBudget::tieredWordTargets(320);
        $this->assertSame(380, $shortMin);
        $this->assertGreaterThanOrEqual(450, $shortTarget);
        $this->assertLessThanOrEqual(520, $shortTarget);

        [$midTarget, $midMin] = RevisionBudget::tieredWordTargets(620);
        $this->assertSame(500, $midMin);
        $this->assertGreaterThanOrEqual(600, $midTarget);
        $this->assertLessThanOrEqual(720, $midTarget);

        [$longTarget, $longMin] = RevisionBudget::tieredWordTargets(1050);
        $this->assertSame(600, $longMin);
        $this->assertGreaterThanOrEqual(750, $longTarget);
        $this->assertLessThanOrEqual(1100, $longTarget);

        // acceptFloor：950 词初稿删去废话精简到 730 词（>= 600）不得被旧 80%（760）误杀
        $this->assertSame(600, RevisionBudget::acceptFloor(950, 600));
        $this->assertSame(600, RevisionBudget::acceptFloor(650, 600));
        $this->assertSame(500, RevisionBudget::acceptFloor(700, 500));
        $this->assertSame(380, RevisionBudget::acceptFloor(440, 380));
        $this->assertSame(600, RevisionBudget::acceptFloor(950, 600, isExpand: true));

        // 防止 1200 词长稿被极端腰斩至 610 词（触发 60% 保护下限 = 720）
        $this->assertSame(720, RevisionBudget::acceptFloor(1200, 600));
    }

    public function test_patch_expansion_words_uses_generous_v263_buffer(): void
    {
        $this->assertSame(55, RevisionBudget::patchExpansionWords(10));
        $this->assertSame(85, RevisionBudget::patchExpansionWords(40));
        $this->assertSame(150, RevisionBudget::patchExpansionWords(100));
    }
}
