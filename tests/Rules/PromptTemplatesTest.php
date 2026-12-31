<?php

namespace Inova\NovaRewrite\Tests\Rules;

use Inova\NovaRewrite\Pipeline\HtmlAssembler;
use Inova\NovaRewrite\Rules\PromptTemplates;
use Inova\NovaRewrite\Tests\TestCase;

class PromptTemplatesTest extends TestCase
{
    public function test_templates_are_static_and_domain_agnostic(): void
    {
        $templates = [
            'factExtraction' => PromptTemplates::factExtraction(),
            'writer' => PromptTemplates::writer(),
            'reviser' => PromptTemplates::reviser(),
            'metadataFixer' => PromptTemplates::metadataFixer(),
            'verifier' => PromptTemplates::verifier(),
            'headlineCraftBlock' => \Inova\NovaRewrite\Rules\PromptBlocks::headlineCraftBlock(),
            'layoutVariantsBlock' => \Inova\NovaRewrite\Rules\PromptBlocks::layoutVariantsBlock(),
            'allTemplateHeadings' => implode("\n", \Inova\NovaRewrite\Rules\PromptBlocks::allTemplateHeadings()),
        ];

        $forbidden = '/\b(?:football|soccer|transfer_status|match_report|club-news|pundits?|goalscorers?|shootouts?|fred|sec|epa|wltp|cltc|nhtsa|401k|janka)\b/i';

        foreach ($templates as $name => $text) {
            $this->assertNotEmpty(trim($text), "{$name} should not be empty");
            $this->assertDoesNotMatchRegularExpression($forbidden, $text, "{$name} leaked domain-specific words");
        }

        // 逐字节静态性检查（Prompt Cache 前提）
        $this->assertSame(PromptTemplates::writer(), PromptTemplates::writer());
        $this->assertSame(\Inova\NovaRewrite\Rules\PromptBlocks::headlineCraftBlock(), \Inova\NovaRewrite\Rules\PromptBlocks::headlineCraftBlock());
        $this->assertStringContainsString('"title_candidates"', PromptTemplates::writer());
    }

    public function test_anti_homogenization_block_supports_internal_links_option(): void
    {
        $strict = \Inova\NovaRewrite\Rules\PromptBlocks::antiHomogenizationBlock();
        $withLinks = \Inova\NovaRewrite\Rules\PromptBlocks::antiHomogenizationBlock(true);

        $this->assertStringContainsString('<a> tags', $strict);
        $this->assertStringNotContainsString('<a> tags', $withLinks);
        $this->assertStringContainsString('verified factual or internal <a href="..."> links', $withLinks);
        $this->assertSame(1, substr_count($strict, '"provided here"'));
        $this->assertSame($strict, \Inova\NovaRewrite\Rules\PromptBlocks::antiHomogenizationBlock(false));
    }

    public function test_ruleset_supports_extra_verbs_units_and_url_allowance(): void
    {
        $rules = new \Inova\NovaRewrite\Rules\RuleSet;
        $this->assertSame(\Inova\NovaRewrite\Rules\Wordlists::FIRST_PERSON, $rules->firstPersonPattern());
        $this->assertSame(\Inova\NovaRewrite\Rules\Wordlists::PLACEHOLDERS, $rules->placeholderPattern());

        config()->set('nova-rewrite.extra_first_person_verbs', ['assembled', 'slept on']);
        $this->assertSame(1, preg_match($rules->firstPersonPattern(), 'We assembled the sofa in ten minutes.'));
        $this->assertSame(1, preg_match($rules->firstPersonPattern(), 'I slept on the mattress for a week.'));
        $this->assertSame(0, preg_match($rules->firstPersonPattern(), 'The maker assembled the frame.'));

        config()->set('nova-rewrite.extra_placeholder_units', ['inches', 'lbs']);
        $this->assertSame(1, preg_match($rules->placeholderPattern(), 'Seat depth: None inches.'));
        $this->assertSame(1, preg_match($rules->placeholderPattern(), 'Weight: null lbs.'));

        $this->assertSame(1, preg_match($rules->promptLeakPattern(), 'See https://example.com for details.'));
        config()->set('nova-rewrite.prompt_leak_allow_urls', true);
        $this->assertSame(0, preg_match($rules->promptLeakPattern(), 'See https://example.com for details.'));
        $this->assertSame(1, preg_match($rules->promptLeakPattern(), 'Based on the supplied facts.'));
    }

    public function test_html_assembler_merges_lead_and_builds_structure_signature(): void
    {
        $assembler = new HtmlAssembler;
        $merged = $assembler->mergeLeadAndBody(
            'Opening lead sentence.',
            '<h2>First Section</h2><p>Body line.</p><ul><li>Item one</li></ul>'
        );

        $this->assertStringStartsWith('<p>Opening lead sentence.</p>', $merged);
        $this->assertSame('lead:1|h2:1|list:1|table:0|aside:0', HtmlAssembler::structureSignature($merged));
    }

    public function test_prompt_blocks_structure_hints_layout_variants_and_asymmetric_pacing(): void
    {
        $hints = \Inova\NovaRewrite\Rules\PromptBlocks::structureHints();
        $variants = \Inova\NovaRewrite\Rules\PromptBlocks::layoutVariants();
        $layoutBlock = \Inova\NovaRewrite\Rules\PromptBlocks::layoutVariantsBlock();

        $this->assertCount(41, $hints);
        $this->assertCount(30, $variants);
        $this->assertSame($layoutBlock, \Inova\NovaRewrite\Rules\PromptBlocks::layoutVariantsBlock());

        // 配平 2/3/4/5 节分布（4 节占比 <= 30%，彻底打破 61% 垄断，且无 "Match the ..." 模板）
        $counts = [2 => 0, 3 => 0, 4 => 0, 5 => 0];
        foreach ($hints as $hint) {
            $n = count($hint);
            $this->assertArrayHasKey($n, $counts);
            $counts[$n]++;
            foreach ($hint as $h2) {
                $this->assertDoesNotMatchRegularExpression('/\bMatch\s+(?:the|your)\b/i', $h2);
            }
        }
        $this->assertLessThanOrEqual(0.30, $counts[4] / count($hints));
        $this->assertGreaterThanOrEqual(8, $counts[2]);
        $this->assertGreaterThanOrEqual(8, $counts[5]);

        // 传入 recent_h2_samples 与 recent_layout_variants 避撞
        $firstHint = \Inova\NovaRewrite\Rules\PromptBlocks::structureHintFor(0);
        $nextHint = \Inova\NovaRewrite\Rules\PromptBlocks::structureHintFor(0, $firstHint);
        $this->assertNotSame($firstHint, $nextHint);

        $firstVar = \Inova\NovaRewrite\Rules\PromptBlocks::layoutVariantFor(0);
        $nextVar = \Inova\NovaRewrite\Rules\PromptBlocks::layoutVariantFor(0, [$firstVar]);
        $this->assertNotSame($firstVar, $nextVar);

        // 强注入 CV > 0.30 不对称节奏与合法体裁防误判 insufficient_content
        $this->assertStringContainsString('CV > 0.30', $layoutBlock);
        $this->assertStringNotContainsString('fact_boundary_h3', $layoutBlock);
        $this->assertNotContains('fact_boundary_h3', $variants);
        $this->assertContains('status_and_next_h3', $variants);

        // structureHintFor 联动 targetWords：短稿 <= 3 节，长稿 >= 4 节（含 5 节破冰）
        for ($s = 0; $s < 10; $s++) {
            $this->assertLessThanOrEqual(3, count(\Inova\NovaRewrite\Rules\PromptBlocks::structureHintFor($s, [], 500)));
            $this->assertGreaterThanOrEqual(4, count(\Inova\NovaRewrite\Rules\PromptBlocks::structureHintFor($s, [], 850)));
        }

        $this->assertStringContainsString('insufficient_content', \Inova\NovaRewrite\Rules\PromptBlocks::integrityBlock());
        $this->assertStringContainsString('make(s) it easier to', \Inova\NovaRewrite\Rules\PromptBlocks::antiHomogenizationBlock());
        $this->assertStringContainsString('Recipes, how-to steps, Q&A explainers', PromptTemplates::writer());
        $this->assertStringContainsString('Recipes, how-to steps, Q&A explainers', PromptTemplates::factExtraction());
    }

    public function test_writer_prefix_dedup_dual_byte_guardrails_and_shared_6k_prefix(): void
    {
        $strict = \Inova\NovaRewrite\Rules\PromptBlocks::writerPrefix(false);
        $withLinks = \Inova\NovaRewrite\Rules\PromptBlocks::writerPrefix(true);

        // 双边界字节护栏：守住 5120B 跨站缓存窗口与 6144B p6k 共享，同时压在 8192B 上限以内
        foreach ([$strict, $withLinks] as $prefix) {
            $len = strlen($prefix);
            $this->assertGreaterThanOrEqual(5120, $len);
            $this->assertGreaterThanOrEqual(6144, $len);
            $this->assertLessThanOrEqual(8192, $len);
        }

        // writerPrefix(false) 与 writerPrefix(true) 前 6144 字节逐字节一致
        $this->assertSame(substr($strict, 0, 6144), substr($withLinks, 0, 6144));
        $this->assertNotSame($strict, $withLinks);

        // 三段拼接后去重校验：高频规则不再原样重复出现多次
        $this->assertSame(1, substr_count($strict, '"in focus"'));
        $this->assertSame(1, substr_count($strict, '"to the test"'));
        $this->assertSame(1, substr_count($strict, '"under scrutiny"'));
        $this->assertSame(1, substr_count($strict, '"in the spotlight"'));
        $this->assertSame(1, substr_count($strict, '"fact sheet"'));
        $this->assertSame(1, substr_count($strict, '"we tested"'));
        $this->assertSame(1, substr_count($strict, '"100%"'));
    }

    public function test_writer_template_shares_hot_bucket_with_writer_prefix_and_reviser_stays_lightweight(): void
    {
        $prefix = \Inova\NovaRewrite\Rules\PromptBlocks::writerPrefix(false);
        $writer = PromptTemplates::writer();
        $reviser = PromptTemplates::reviser();

        $this->assertTrue(str_starts_with($writer, $prefix));
        $this->assertSame(substr($prefix, 0, 5120), substr($writer, 0, 5120));
        $this->assertSame(substr($prefix, 0, 6144), substr($writer, 0, 6144));
        $this->assertSame(
            \Inova\NovaRewrite\Pipeline\GatewayRequest::prefixHashes($prefix)['6144'],
            \Inova\NovaRewrite\Pipeline\GatewayRequest::prefixHashes($writer)['6144']
        );
        $this->assertSame(
            \Inova\NovaRewrite\Pipeline\GatewayRequest::resolveCacheKey($prefix, 'generation', 'site-a', 'https://site-a.test'),
            \Inova\NovaRewrite\Pipeline\GatewayRequest::resolveCacheKey($writer, 'generation', 'site-a', 'https://site-a.test')
        );

        // 保留模板专有指令块
        $this->assertStringContainsString('INPUT FIELDS IN USER JSON:', $writer);
        $this->assertStringContainsString('INTENT-DRIVEN FORMATS', $writer);
        $this->assertStringContainsString('STRICT JSON OUTPUT CONTRACT:', $writer);

        // reviser() 保持轻量 2932B，不强行拼入 writerPrefix
        $this->assertSame(2932, strlen($reviser));
        $this->assertFalse(str_starts_with($reviser, $prefix));
    }
}
