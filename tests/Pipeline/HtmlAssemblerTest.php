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

    public function test_restore_images_sanitizes_wordpress_attrs_and_enforces_cap(): void
    {
        $source = '';
        for ($i = 1; $i <= 8; $i++) {
            $source .= '<figure><img width="1024" height="768" data-orig-file="https://source.wordpress.com/img'.$i.'.jpg" '
                .'data-permalink="https://source.wordpress.com/p/'.$i.'" data-image-meta=\'{"camera":"iPhone"}\' '
                .'class="wp-image-'.$i.'" src="/articles/49/img'.$i.'.webp" alt="Garden photo '.$i.'"></figure>';
        }
        $rewritten = '<p>P1</p><p>P2</p><p>P3</p><p>P4</p><p>P5</p><p>P6</p>';

        $result = HtmlAssembler::restoreImages($source, $rewritten, 3);

        $this->assertSame(3, substr_count($result, '<img '));
        $this->assertStringNotContainsString('data-orig-file', $result);
        $this->assertStringNotContainsString('data-permalink', $result);
        $this->assertStringNotContainsString('data-image-meta', $result);
        $this->assertStringNotContainsString('wp-image-', $result);
        $this->assertStringContainsString('<img src="/articles/49/img1.webp" alt="Garden photo 1" width="1024" height="768">', $result);
    }

    public function test_strip_images_removes_img_and_empty_figure_wrappers(): void
    {
        $html = '<p>Intro.</p><figure><img src="https://src.test/a.jpg" alt="a"><figcaption>Photo credit</figcaption></figure><p>Outro.</p>';

        $this->assertSame('<p>Intro.</p><p>Outro.</p>', HtmlAssembler::stripImages($html));
    }

    public function test_clean_normalizes_blockquotes_before_sanitizer_for_straight_and_curly_quotes(): void
    {
        $assembler = new HtmlAssembler;

        $straightDouble = $assembler->clean('<blockquote><p>John Smith said: "Wait, it works,"</p></blockquote>');
        $this->assertSame(
            '<blockquote><p>"Wait, it works."</p></blockquote>',
            html_entity_decode($straightDouble, ENT_QUOTES | ENT_HTML5, 'UTF-8')
        );
        $this->assertStringNotContainsString('John Smith said', $straightDouble);

        $straightSingle = $assembler->clean("<blockquote><p>John Smith said: 'Wait, it works,'</p></blockquote>");
        $this->assertSame(
            "<blockquote><p>'Wait, it works.'</p></blockquote>",
            html_entity_decode($straightSingle, ENT_QUOTES | ENT_HTML5, 'UTF-8')
        );
        $this->assertStringNotContainsString('John Smith said', $straightSingle);

        $curlyDouble = $assembler->clean('<blockquote><p>Jones said: “Keep winter brakes inspected early,”</p></blockquote>');
        $this->assertSame('<blockquote><p>“Keep winter brakes inspected early.”</p></blockquote>', $curlyDouble);

        $curlySingle = $assembler->clean('<blockquote><p>O’Brien noted: ‘Winter range held steady,’</p></blockquote>');
        $this->assertSame('<blockquote><p>‘Winter range held steady.’</p></blockquote>', $curlySingle);
    }
}
