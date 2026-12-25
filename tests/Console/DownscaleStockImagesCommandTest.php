<?php

namespace Inova\NovaRewrite\Tests\Console;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Inova\NovaRewrite\Tests\TestCase;

class DownscaleStockImagesCommandTest extends TestCase
{
    private function makeWebp(int $w, int $h): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, imagecolorallocate($im, 140, 170, 190));
        ob_start();
        imagewebp($im, null, 75);
        $bytes = (string) ob_get_clean();
        imagedestroy($im);

        return $bytes;
    }

    public function test_downscales_legacy_1280_stock_images_and_cleans_old_variants_idempotently(): void
    {
        Storage::fake('public');
        Schema::dropIfExists('stock_images');
        Schema::create('stock_images', function (Blueprint $table) {
            $table->id();
            $table->string('path');
            $table->integer('width')->default(1280);
            $table->integer('height')->default(720);
        });

        Storage::disk('public')->put('stock/legacy.webp', $this->makeWebp(1280, 720));
        Storage::disk('public')->put('stock/legacy-768.webp', $this->makeWebp(768, 432));
        Storage::disk('public')->put('stock/legacy-480.webp', $this->makeWebp(480, 270));
        DB::table('stock_images')->insert(['path' => 'stock/legacy.webp', 'width' => 1280, 'height' => 720]);

        // dry-run 零改动
        $this->artisan('nova-rewrite:downscale-stock-images --dry-run')
            ->assertSuccessful();
        $sizeBefore = getimagesizefromstring((string) Storage::disk('public')->get('stock/legacy.webp'));
        $this->assertSame(1280, $sizeBefore[0]);
        Storage::disk('public')->assertExists('stock/legacy-768.webp');

        // 正式执行：主图降到 800x450，生成 560/320，删掉 768/480，同步更新库尺寸
        $this->artisan('nova-rewrite:downscale-stock-images')
            ->assertSuccessful();

        $sizeAfter = getimagesizefromstring((string) Storage::disk('public')->get('stock/legacy.webp'));
        $this->assertSame(800, $sizeAfter[0]);
        $this->assertSame(450, $sizeAfter[1]);
        Storage::disk('public')->assertExists('stock/legacy-560.webp');
        Storage::disk('public')->assertExists('stock/legacy-320.webp');
        Storage::disk('public')->assertMissing('stock/legacy-768.webp');
        Storage::disk('public')->assertMissing('stock/legacy-480.webp');

        $row = DB::table('stock_images')->where('path', 'stock/legacy.webp')->first();
        $this->assertSame(800, (int) $row->width);
        $this->assertSame(450, (int) $row->height);

        // 二次执行幂等零变更
        $this->artisan('nova-rewrite:downscale-stock-images')
            ->expectsOutputToContain('处理 0 张')
            ->assertSuccessful();
    }

    public function test_supports_w_suffix_and_directory_scan_without_width_columns(): void
    {
        Storage::fake('public');
        Schema::dropIfExists('stock_images');
        config()->set('nova-rewrite.stock_images.variant_suffix', 'w');

        Storage::disk('public')->put('football/match-2026.webp', $this->makeWebp(1280, 720));
        Storage::disk('public')->put('football/match-2026-768w.webp', $this->makeWebp(768, 432));
        Storage::disk('public')->put('football/match-2026-480w.webp', $this->makeWebp(480, 270));
        Storage::disk('public')->put('football/match-2026-640.webp', $this->makeWebp(640, 360));

        $this->artisan('nova-rewrite:downscale-stock-images --dir=football')
            ->assertSuccessful();

        $size = getimagesizefromstring((string) Storage::disk('public')->get('football/match-2026.webp'));
        $this->assertSame(800, $size[0]);
        Storage::disk('public')->assertExists('football/match-2026-560w.webp');
        Storage::disk('public')->assertExists('football/match-2026-320w.webp');
        Storage::disk('public')->assertMissing('football/match-2026-768w.webp');
        Storage::disk('public')->assertMissing('football/match-2026-480w.webp');
        Storage::disk('public')->assertMissing('football/match-2026-640.webp');
    }

    public function test_prioritizes_newest_stock_images_first_under_limit(): void
    {
        Storage::fake('public');
        Schema::dropIfExists('stock_images');
        Schema::create('stock_images', function (Blueprint $table) {
            $table->id();
            $table->string('path');
            $table->integer('width')->default(1280);
            $table->integer('height')->default(720);
        });

        Storage::disk('public')->put('stock/oldest.webp', $this->makeWebp(1280, 720));
        Storage::disk('public')->put('stock/newest.webp', $this->makeWebp(1280, 720));
        DB::table('stock_images')->insert(['path' => 'stock/oldest.webp', 'width' => 1280, 'height' => 720]);
        DB::table('stock_images')->insert(['path' => 'stock/newest.webp', 'width' => 1280, 'height' => 720]);

        $this->artisan('nova-rewrite:downscale-stock-images --limit=1')
            ->assertSuccessful();

        $newestSize = getimagesizefromstring((string) Storage::disk('public')->get('stock/newest.webp'));
        $oldestSize = getimagesizefromstring((string) Storage::disk('public')->get('stock/oldest.webp'));
        $this->assertSame(800, $newestSize[0]);
        $this->assertSame(1280, $oldestSize[0]);
    }
}
