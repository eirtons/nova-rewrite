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
        ];

        $forbidden = '/\b(?:football|soccer|transfer_status|match_report|club-news|pundits?|goalscorers?|shootouts?)\b/i';

        foreach ($templates as $name => $text) {
            $this->assertNotEmpty(trim($text), "{$name} should not be empty");
            $this->assertDoesNotMatchRegularExpression($forbidden, $text, "{$name} leaked domain-specific words");
        }

        // 逐字节静态性检查（Prompt Cache 前提）
        $this->assertSame(PromptTemplates::writer(), PromptTemplates::writer());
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
