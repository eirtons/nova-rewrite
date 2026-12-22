<?php

namespace Inova\NovaRewrite\Tests\Pipeline;

use Inova\NovaRewrite\Pipeline\HtmlAssembler;
use Inova\NovaRewrite\Tests\TestCase;

class HtmlAssemblerTest extends TestCase
{
    public function test_wraps_bare_paragraphs_converts_markdown_links_and_filters_unlisted_links(): void
    {
        $assembler = new HtmlAssembler;
        $raw = "<h1>Main Title</h1>\n\nBare opening line with [Approved](https://example.com/ok) and [Blocked](https://evil.test/x).\n\n<p class=\"evil\">Second paragraph.</p>";

        $clean = $assembler->clean($raw, ['https://example.com/ok']);

        $this->assertStringContainsString('<h2>Main Title</h2>', $clean);
        $this->assertStringContainsString('<p>Bare opening line with <a href="https://example.com/ok" rel="noopener">Approved</a> and Blocked.</p>', $clean);
        $this->assertStringNotContainsString('evil.test', $clean);
        $this->assertStringNotContainsString('class="evil"', $clean);
        $this->assertStringContainsString('<p>Second paragraph.</p>', $clean);
    }
}
