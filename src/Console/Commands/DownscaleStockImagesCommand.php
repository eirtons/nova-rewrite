<?php

namespace Inova\NovaRewrite\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Inova\NovaRewrite\Collect\StockImageProcessor;

/**
 * 将历史存量图库主图与衍生图原地降档至默认三档（800 / 560 / 320 WebP），
 * 补齐缺失新变体、清理旧档位（-768 / -480 / -640）并按需同步 stock_images 表尺寸。
 * 已达标图片自动跳过，支持 --budget 与 --limit 供上线更新脚本与定时任务安全运行。
 */
class DownscaleStockImagesCommand extends Command
{
    protected $signature = 'nova-rewrite:downscale-stock-images
        {--disk=public : Storage 磁盘名}
        {--dir= : 仅扫描指定子目录（如 stock 或 football；留空优先按 stock_images 表 path 扫描）}
        {--suffix= : 衍生图后缀（留空读取 config(nova-rewrite.stock_images.variant_suffix)）}
        {--limit=200 : 单次最多变更的图片数（已达标图片跳过不计入限额，0 表示不限）}
        {--budget=90 : 单次时间预算秒数（0 表示不限）}
        {--dry-run : 仅统计待处理项，不修改文件与数据库}';

    protected $description = '将存量图库老图原地降档至 800/560/320 WebP 并清理旧档位残留';

    public function handle(): int
    {
        $diskName = (string) $this->option('disk') ?: 'public';
        $dirOption = $this->option('dir');
        $suffixOption = $this->option('suffix');
        $suffix = $suffixOption !== null
            ? (string) $suffixOption
            : (string) config('nova-rewrite.stock_images.variant_suffix', '');
        $limit = max(0, (int) $this->option('limit'));
        $budget = max(0, (int) $this->option('budget'));
        $dryRun = (bool) $this->option('dry-run');

        $processor = new StockImageProcessor(variantSuffix: $suffix);
        $paths = $this->discoverMainPaths($diskName, $dirOption !== null ? (string) $dirOption : null);

        $hasStockTable = Schema::hasTable('stock_images') && Schema::hasColumn('stock_images', 'path');
        $canSyncSize = ! $dryRun
            && $hasStockTable
            && Schema::hasColumn('stock_images', 'width')
            && Schema::hasColumn('stock_images', 'height');

        $startedAt = microtime(true);
        $checked = 0;
        $changed = 0;
        $downscaled = 0;
        $variantsWritten = 0;
        $legacyDeleted = 0;
        $stoppedEarly = false;

        foreach ($paths as $path) {
            if ($limit > 0 && $changed >= $limit) {
                $stoppedEarly = true;
                break;
            }
            if ($budget > 0 && (microtime(true) - $startedAt) >= $budget) {
                $stoppedEarly = true;
                break;
            }

            $checked++;
            $res = $processor->downscaleToTiers($path, $diskName, dryRun: $dryRun);
            if (! $res['changed']) {
                continue;
            }

            $changed++;
            if ($res['downscaled']) {
                $downscaled++;
            }
            $variantsWritten += $res['variants_written'];
            $legacyDeleted += $res['legacy_deleted'];

            if ($canSyncSize && $res['width'] > 0 && $res['height'] > 0) {
                DB::table('stock_images')
                    ->whereIn('path', [$path, '/'.ltrim($path, '/')])
                    ->update(['width' => $res['width'], 'height' => $res['height']]);
            }
        }

        $prefix = $dryRun ? '[DRY-RUN] ' : '';
        $tail = $stoppedEarly ? '（达到单次限额或时间预算，剩余项将在下次运行继续处理）' : '';
        $this->info("{$prefix}扫描 {$checked}/".count($paths)." 张主图：处理 {$changed} 张（降档主图 {$downscaled}，写入变体 {$variantsWritten}，清理旧变体 {$legacyDeleted}）{$tail}");

        return self::SUCCESS;
    }

    /** @return list<string> */
    private function discoverMainPaths(string $diskName, ?string $dir): array
    {
        if ($dir === null && Schema::hasTable('stock_images') && Schema::hasColumn('stock_images', 'path')) {
            $query = DB::table('stock_images')->whereNotNull('path');
            if (Schema::hasColumn('stock_images', 'id')) {
                // 倒序优先处理最新入库图片，让首页与近期文章首轮更新即命中 800/560/320；
                // 去重在 PHP 侧完成，兼容 MySQL 8 ONLY_FULL_GROUP_BY。
                $query->orderByDesc('id');
            }
            $paths = $query
                ->pluck('path')
                ->map(fn ($p) => ltrim((string) $p, '/'))
                ->all();

            return array_values(array_unique(array_filter(
                $paths,
                static fn (string $path): bool => str_ends_with(strtolower($path), '.webp')
            )));
        }

        $targetDir = trim((string) ($dir ?? 'stock'), '/');
        $paths = Storage::disk($diskName)->allFiles($targetDir);

        return array_values(array_unique(array_filter($paths, static function (string $path): bool {
            if (! str_ends_with(strtolower($path), '.webp')) {
                return false;
            }

            return ! preg_match('/(?:-(?:320|480|560|640|768|800|1280)w?|-sm|-md)\.webp$/i', $path);
        })));
    }
}
