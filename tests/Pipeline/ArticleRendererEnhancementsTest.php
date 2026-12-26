<?php

namespace Inova\NovaRewrite\Tests\Pipeline;

use Inova\NovaRewrite\Pipeline\ArticleRenderer;
use Inova\NovaRewrite\Pipeline\HtmlAssembler;
use Inova\NovaRewrite\Tests\TestCase;

class ArticleRendererEnhancementsTest extends TestCase
{
    private function makePara(int $words, string $seed = 'fact'): string
    {
        return '<p>'.implode(' ', array_fill(0, $words, $seed)).'.</p>';
    }

    private function writeTempWebp(string $file, int $w, int $h): void
    {
        $dir = dirname($file);
        if (! is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, imagecolorallocate($im, 140, 160, 180));
        imagewebp($im, $file, 75);
        imagedestroy($im);
    }

    public function test_split_for_ad_slots_supports_multi_slot_and_never_splits_inside_nested_blocks(): void
    {
        $html = '<div>'
            .$this->makePara(30, 'intro')
            .'<blockquote>'.$this->makePara(60, 'quote').'</blockquote>'
            .$this->makePara(25, 'bridge')
            .'<div class="tablewrap"><table><tr><td>'.$this->makePara(120, 'cell').'</td></tr></table></div>'
            .$this->makePara(160, 'sectionA')
            .$this->makePara(160, 'sectionB')
            .$this->makePara(120, 'closing')
            .'</div>';

        $chunks = ArticleRenderer::splitForAdSlots(
            $html,
            maxSlots: 3,
            firstSlotWords: 45,
            gapWords: 200,
            minTailWords: 80,
        );

        $this->assertCount(3, $chunks);
        // 第一个切点必须在 blockquote 之后的 bridge 段落结尾，绝不劈开 blockquote
        $this->assertStringContainsString('<blockquote>', $chunks[0]);
        $this->assertStringContainsString('</blockquote>', $chunks[0]);
        // 第二个切点跨过 tablewrap，绝不把 tablewrap 劈成两半
        $this->assertStringContainsString('<div class="tablewrap">', $chunks[1]);
        $this->assertStringContainsString('</table></div>', $chunks[1]);
        $this->assertStringContainsString('closing.', $chunks[2]);
    }

    public function test_split_for_ad_slots_leaves_short_articles_intact(): void
    {
        $short = $this->makePara(30).$this->makePara(30);
        $this->assertSame([$short], ArticleRenderer::splitForAdSlots($short, maxSlots: 2, firstSlotWords: 45, minTailWords: 80));
    }

    public function test_optimize_inline_images_strips_invalid_urls_and_downgrades_local_webp_to_medium_tier(): void
    {
        $tmpRoot = sys_get_temp_dir().'/nova-rewrite-inline-'.uniqid();
        $this->writeTempWebp($tmpRoot.'/stock/ev/car.webp', 800, 450);
        $this->writeTempWebp($tmpRoot.'/stock/ev/car-md.webp', 560, 315);
        $this->writeTempWebp($tmpRoot.'/stock/ev/car-sm.webp', 320, 180);

        ArticleRenderer::flushInlineImageMemo();

        $raw = '<p>Lead</p>'
            .'<figure><img src="https://example.com/icon.svg" alt="share"></figure>'
            .'<figure><img src="https://college.edu/common/image_handler.aspx?thumb_prefix=headshot" alt="head"></figure>'
            .'<figure><img src="/stock/ev/car.webp" alt="EV" fetchpriority="high"></figure>';

        $optimized = ArticleRenderer::optimizeInlineImages($raw, $tmpRoot);

        $this->assertStringNotContainsString('icon.svg', $optimized);
        $this->assertStringNotContainsString('thumb_prefix=headshot', $optimized);
        $this->assertStringNotContainsString('<figure></figure>', $optimized);
        $this->assertStringNotContainsString('fetchpriority', $optimized);
        $this->assertStringContainsString('src="/stock/ev/car-md.webp"', $optimized);
        $this->assertStringContainsString('width="560"', $optimized);
        $this->assertStringContainsString('height="315"', $optimized);
        $this->assertStringContainsString('loading="lazy"', $optimized);
        $this->assertStringContainsString('decoding="async"', $optimized);
        $this->assertStringContainsString('/stock/ev/car-sm.webp 320w, /stock/ev/car-md.webp 560w, /stock/ev/car.webp 800w', $optimized);

        $this->assertTrue(HtmlAssembler::isInvalidImageUrl('https://x.com/a?thumb_prefix=headshot'));
        $this->assertTrue(HtmlAssembler::isInvalidImageUrl('/common/controls/image_handler.aspx?image_path='));

        $rendered = (new ArticleRenderer())->render('<h2>Overview</h2><p><img src="https://cdn.example.com/photo.jpg" alt="p" fetchpriority="high"></p>');
        $this->assertStringContainsString('<h2 id="overview">Overview</h2>', $rendered['html']);
        $this->assertStringNotContainsString('fetchpriority', $rendered['html']);
        $this->assertStringContainsString('loading="lazy"', $rendered['html']);
    }
}
