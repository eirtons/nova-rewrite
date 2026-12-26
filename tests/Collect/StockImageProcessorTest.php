<?php

namespace Inova\NovaRewrite\Tests\Collect;

use Illuminate\Support\Facades\Storage;
use Inova\NovaRewrite\Collect\StockImageProcessor;
use Inova\NovaRewrite\Tests\TestCase;
use RuntimeException;

class StockImageProcessorTest extends TestCase
{
    private function makePng(int $w, int $h, int $r, int $g, int $b): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, imagecolorallocate($im, $r, $g, $b));
        ob_start();
        imagepng($im);
        $bytes = (string) ob_get_clean();
        imagedestroy($im);

        return $bytes;
    }

    public function test_generates_three_responsive_webp_variants(): void
    {
        Storage::fake('public');
        $processor = app(StockImageProcessor::class);

        $result = $processor->processBinary($this->makePng(1600, 1000, 180, 190, 200), 'demo', 'public');

        $this->assertSame(800, $result['width']);
        $this->assertSame(450, $result['height']);
        $this->assertCount(3, $result['variants']);
        $this->assertArrayHasKey(800, $result['variants']);
        $this->assertArrayHasKey(560, $result['variants']);
        $this->assertArrayHasKey(320, $result['variants']);

        foreach ($result['variants'] as $width => $path) {
            Storage::disk('public')->assertExists($path);
            $size = getimagesizefromstring((string) Storage::disk('public')->get($path));
            $this->assertSame($width, $size[0]);
            $this->assertSame((int) round($width * 9 / 16), $size[1]);
        }
    }

    public function test_supports_custom_variant_suffix_and_backfills_missing_variants(): void
    {
        Storage::fake('public');
        $processor = new StockImageProcessor(variantSuffix: 'w');

        $result = $processor->processBinary($this->makePng(1200, 800, 140, 160, 180), 'football', 'public');
        $base = $result['path'];
        $v560 = $processor->variantPath($base, 560);
        $v320 = $processor->variantPath($base, 320);

        $this->assertStringEndsWith('-560w.webp', $v560);
        $this->assertStringEndsWith('-320w.webp', $v320);

        Storage::disk('public')->delete([$v560, $v320]);
        $this->assertSame(2, $processor->backfillVariants($base, 'public'));
        Storage::disk('public')->assertExists($v560);
        Storage::disk('public')->assertExists($v320);
        $this->assertSame(0, $processor->backfillVariants($base, 'public'));
    }

    public function test_rejects_near_black_images(): void
    {
        Storage::fake('public');
        $processor = app(StockImageProcessor::class);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('图片中心区域过暗');
        $processor->processBinary($this->makePng(1280, 720, 5, 5, 5), 'demo', 'public');
    }

    public function test_supports_explicit_base_path_for_fixed_target_storage(): void
    {
        Storage::fake('public');
        $processor = new StockImageProcessor(variants: [1280 => 80, 768 => 72, 480 => 78], minWidth: 1280, minHeight: 720);

        $result = $processor->processBinary($this->makePng(1280, 720, 120, 150, 180), 'stock', 'public', true, 'stock/fed-building.webp');

        $this->assertSame('stock/fed-building.webp', $result['path']);
        $this->assertSame(1280, $result['width']);
        $this->assertSame(720, $result['height']);
        Storage::disk('public')->assertExists('stock/fed-building.webp');
        Storage::disk('public')->assertExists('stock/fed-building-768.webp');
        Storage::disk('public')->assertExists('stock/fed-building-480.webp');
    }

    public function test_rejects_too_small_images(): void
    {
        Storage::fake('public');
        $processor = app(StockImageProcessor::class);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('图片尺寸不合法');
        $processor->processBinary($this->makePng(400, 300, 180, 190, 200), 'demo', 'public');
    }

    public function test_supports_named_variant_aliases_like_md_and_sm(): void
    {
        Storage::fake('public');
        $processor = new StockImageProcessor(variantAliases: [560 => 'md', 320 => 'sm']);

        $result = $processor->processBinary($this->makePng(1200, 800, 150, 170, 190), 'stock/food', 'public');
        $base = $result['path'];

        $this->assertStringEndsWith('-md.webp', $processor->variantPath($base, 560));
        $this->assertStringEndsWith('-sm.webp', $processor->variantPath($base, 320));
        Storage::disk('public')->assertExists($processor->variantPath($base, 560));
        Storage::disk('public')->assertExists($processor->variantPath($base, 320));

        // 模拟从 -md/-sm 切回数字后缀 -560/-320：downscaleToTiers 应补齐数字变体并清理旧 -md/-sm
        $numericProcessor = new StockImageProcessor();
        $res = $numericProcessor->downscaleToTiers($base, 'public');
        $this->assertTrue($res['changed']);
        $this->assertSame(2, $res['legacy_deleted']);
        Storage::disk('public')->assertExists($numericProcessor->variantPath($base, 560));
        Storage::disk('public')->assertExists($numericProcessor->variantPath($base, 320));
        Storage::disk('public')->assertMissing($processor->variantPath($base, 560));
        Storage::disk('public')->assertMissing($processor->variantPath($base, 320));
    }
}
