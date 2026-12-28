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
}
