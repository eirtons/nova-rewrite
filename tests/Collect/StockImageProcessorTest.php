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

        $this->assertSame(1280, $result['width']);
        $this->assertSame(720, $result['height']);
        $this->assertCount(3, $result['variants']);
        $this->assertArrayHasKey(1280, $result['variants']);
        $this->assertArrayHasKey(768, $result['variants']);
        $this->assertArrayHasKey(480, $result['variants']);

        foreach ($result['variants'] as $width => $path) {
            Storage::disk('public')->assertExists($path);
            $size = getimagesizefromstring((string) Storage::disk('public')->get($path));
            $this->assertSame($width, $size[0]);
            $this->assertSame((int) round($width * 9 / 16), $size[1]);
        }
    }

    public function test_rejects_near_black_images(): void
    {
        Storage::fake('public');
        $processor = app(StockImageProcessor::class);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('图片中心区域过暗');
        $processor->processBinary($this->makePng(1280, 720, 5, 5, 5), 'demo', 'public');
    }

    public function test_rejects_too_small_images(): void
    {
        Storage::fake('public');
        $processor = app(StockImageProcessor::class);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('图片尺寸不合法');
        $processor->processBinary($this->makePng(400, 300, 180, 190, 200), 'demo', 'public');
    }
}
