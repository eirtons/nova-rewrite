<?php

namespace Inova\NovaRewrite\Collect;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inova\NovaRewrite\Support\UrlNormalizer;
use RuntimeException;

/**
 * 通用响应式 WebP 图片处理器（从 touchline/Images 抽离，与业务 Model 解耦）：
 * - 尺寸与像素安全校验（默认 >= 640x360 且 < 2500 万像素）
 * - EXIF 方向自动修正
 * - 中心 70% 区域亮度检测（过滤纯黑夜空/剪影图）
 * - 16:9 居中裁切并一次性输出多档 WebP（默认 800/560/320）
 */
class StockImageProcessor
{
    /** @var array<int, int> */
    private array $variants;

    private string $variantSuffix;

    /** @var array<int, string> */
    private array $variantAliases;

    private int $minWidth;

    private int $minHeight;

    private int $maxPixels;

    /**
     * @param  array<int, int>|null  $variants
     * @param  array<int, string>|null  $variantAliases
     */
    public function __construct(
        ?array $variants = null,
        ?int $minWidth = null,
        ?int $minHeight = null,
        ?int $maxPixels = null,
        ?string $variantSuffix = null,
        ?array $variantAliases = null,
    ) {
        $cfg = (array) config('nova-rewrite.stock_images', []);
        $this->variants = $variants ?? (array) ($cfg['variants'] ?? [800 => 74, 560 => 74, 320 => 78]);
        krsort($this->variants);
        $this->variantSuffix = $variantSuffix ?? (string) ($cfg['variant_suffix'] ?? '');
        $this->variantAliases = $variantAliases ?? (array) ($cfg['variant_aliases'] ?? []);
        $this->minWidth = $minWidth ?? (int) ($cfg['min_width'] ?? 640);
        $this->minHeight = $minHeight ?? (int) ($cfg['min_height'] ?? 360);
        $this->maxPixels = $maxPixels ?? (int) ($cfg['max_pixels'] ?? 25000000);
    }

    /**
     * 主档（最大宽度，默认 800）直接用 basePath；若配置了 variant_aliases（如 560=>'md'）优先使用别名，
     * 否则在扩展名前追加 -{width}{suffix}。
     */
    public function variantPath(string $basePath, int $width): string
    {
        $primaryWidth = (int) array_key_first($this->variants);
        if ($width === $primaryWidth) {
            return $basePath;
        }

        $alias = trim((string) ($this->variantAliases[$width] ?? ''), '-');
        if ($alias !== '') {
            return (string) preg_replace('/\.webp$/i', "-{$alias}.webp", $basePath);
        }

        return (string) preg_replace('/\.webp$/i', "-{$width}{$this->variantSuffix}.webp", $basePath);
    }

    /**
     * 为磁盘上既有的主档 WebP 补齐缺失的小尺寸响应式变体，返回本次新生成的变体数。
     */
    public function backfillVariants(string $basePath, string $diskName = 'public'): int
    {
        $disk = Storage::disk($diskName);
        if (! str_ends_with(strtolower($basePath), '.webp') || ! $disk->exists($basePath)) {
            return 0;
        }

        $primaryWidth = (int) array_key_first($this->variants);
        $missing = [];
        foreach ($this->variants as $width => $quality) {
            $width = (int) $width;
            if ($width !== $primaryWidth && ! $disk->exists($this->variantPath($basePath, $width))) {
                $missing[$width] = (int) $quality;
            }
        }

        if ($missing === []) {
            return 0;
        }

        $originalMemory = $this->raiseMemoryLimit();

        try {
            $src = @imagecreatefromstring((string) $disk->get($basePath));
            if ($src === false) {
                return 0;
            }

            $written = $this->writeVariants($src, $basePath, $diskName, $missing);
            imagedestroy($src);

            return count($written);
        } finally {
            $this->restoreMemoryLimit($originalMemory);
        }
    }

    /**
     * 将磁盘上既有主图原地降档至当前档位（默认 800/560/320），补齐缺失新变体并清理旧档位残留（如 -768/-480）。
     * 已达标且无残留时直接跳过，幂等且开销极低。
     *
     * @param  list<int>  $legacyWidths
     * @return array{changed: bool, downscaled: bool, variants_written: int, legacy_deleted: int, width: int, height: int}
     */
    public function downscaleToTiers(
        string $basePath,
        string $diskName = 'public',
        array $legacyWidths = [480, 640, 768, 1280],
        bool $dryRun = false,
    ): array {
        $noop = ['changed' => false, 'downscaled' => false, 'variants_written' => 0, 'legacy_deleted' => 0, 'width' => 0, 'height' => 0];
        $disk = Storage::disk($diskName);
        if (! str_ends_with(strtolower($basePath), '.webp') || ! $disk->exists($basePath)) {
            return $noop;
        }

        $bytes = (string) $disk->get($basePath);
        $size = @getimagesizefromstring($bytes);
        if (! is_array($size) || ($size[0] ?? 0) <= 0 || ($size[1] ?? 0) <= 0) {
            return $noop;
        }

        $origW = (int) $size[0];
        $origH = (int) $size[1];
        $primaryWidth = (int) array_key_first($this->variants);
        $primaryHeight = (int) round($primaryWidth * 9 / 16);
        $needsDownscale = $origW > $primaryWidth;

        $targetPaths = [];
        $missing = [];
        foreach ($this->variants as $width => $quality) {
            $width = (int) $width;
            $path = $this->variantPath($basePath, $width);
            $targetPaths[$path] = true;
            if ($width !== $primaryWidth && ! $disk->exists($path)) {
                $missing[$width] = (int) $quality;
            }
        }

        $staleLegacy = [];
        $candidateSuffixes = [];
        foreach (array_unique(array_merge($legacyWidths, array_map('intval', array_keys($this->variants)))) as $lw) {
            if ($lw === $primaryWidth) {
                continue;
            }
            $candidateSuffixes[] = (string) $lw;
            $candidateSuffixes[] = $lw.'w';
        }
        foreach (array_merge(['md', 'sm'], array_values($this->variantAliases)) as $alias) {
            if ($alias !== '') {
                $candidateSuffixes[] = $alias;
            }
        }
        foreach (array_unique($candidateSuffixes) as $token) {
            $candidate = (string) preg_replace('/\.webp$/i', "-{$token}.webp", $basePath);
            if (! isset($targetPaths[$candidate]) && $candidate !== $basePath && $disk->exists($candidate)) {
                $staleLegacy[$candidate] = true;
            }
        }
        $stalePaths = array_keys($staleLegacy);

        if (! $needsDownscale && $missing === [] && $stalePaths === []) {
            return [
                'changed' => false,
                'downscaled' => false,
                'variants_written' => 0,
                'legacy_deleted' => 0,
                'width' => $origW,
                'height' => $origH,
            ];
        }

        $finalW = $needsDownscale ? $primaryWidth : $origW;
        $finalH = $needsDownscale ? $primaryHeight : $origH;

        if ($dryRun) {
            return [
                'changed' => true,
                'downscaled' => $needsDownscale,
                'variants_written' => $needsDownscale ? count($this->variants) : count($missing),
                'legacy_deleted' => count($stalePaths),
                'width' => $finalW,
                'height' => $finalH,
            ];
        }

        $writtenCount = 0;
        if ($needsDownscale || $missing !== []) {
            $originalMemory = $this->raiseMemoryLimit();
            try {
                $src = @imagecreatefromstring($bytes);
                if ($src === false) {
                    return $noop;
                }

                $targets = $needsDownscale ? $this->variants : $missing;
                $written = $this->writeVariants($src, $basePath, $diskName, $targets);
                imagedestroy($src);
                $writtenCount = count($written);
            } finally {
                $this->restoreMemoryLimit($originalMemory);
            }
        }

        $deletedCount = 0;
        if ($stalePaths !== []) {
            $disk->delete($stalePaths);
            $deletedCount = count($stalePaths);
        }

        return [
            'changed' => true,
            'downscaled' => $needsDownscale,
            'variants_written' => $writtenCount,
            'legacy_deleted' => $deletedCount,
            'width' => $finalW,
            'height' => $finalH,
        ];
    }

    /**
     * 处理二进制图片并写入指定 disk 的 3 档响应式 WebP。
     *
     * @return array{path: string, variants: array<int, string>, width: int, height: int}
     */
    public function processBinary(
        string $bytes,
        string $directory = 'stock',
        string $diskName = 'public',
        bool $rejectNearBlack = true,
        ?string $basePath = null,
    ): array {
        $this->assertSafeFormat($bytes);

        $size = @getimagesizefromstring($bytes);
        if (! $size || $size[0] < $this->minWidth || $size[1] < $this->minHeight || ($size[0] * $size[1]) >= $this->maxPixels) {
            throw new RuntimeException("图片尺寸不合法：需至少 {$this->minWidth}×{$this->minHeight} 且小于 {$this->maxPixels} 像素");
        }

        $originalMemory = $this->raiseMemoryLimit();

        try {
            $src = @imagecreatefromstring($bytes);
            if ($src === false) {
                throw new RuntimeException('无法解码图片数据');
            }

            $src = $this->fixOrientation($src, $bytes);

            if (imagesx($src) < $this->minWidth || imagesy($src) < $this->minHeight) {
                imagedestroy($src);
                throw new RuntimeException("图片尺寸不合法：需至少 {$this->minWidth}×{$this->minHeight} 且小于 {$this->maxPixels} 像素");
            }

            if ($rejectNearBlack && $this->isNearBlack($src)) {
                imagedestroy($src);
                throw new RuntimeException('图片中心区域过暗，跳过入库');
            }

            $targetPath = $basePath !== null ? ltrim($basePath, '/') : '';
            if ($targetPath === '') {
                $dir = trim($directory, '/');
                $targetPath = ($dir !== '' ? $dir.'/' : '').Str::uuid().'.webp';
            }
            $written = $this->writeVariants($src, $targetPath, $diskName);
            imagedestroy($src);

            $primaryWidth = (int) array_key_first($this->variants);

            return [
                'path' => $targetPath,
                'variants' => $written,
                'width' => $primaryWidth,
                'height' => (int) round($primaryWidth * 9 / 16),
            ];
        } finally {
            $this->restoreMemoryLimit($originalMemory);
        }
    }

    /**
     * 针对常见缩略图 URL 生成升清候选（高清晰度排前，原 URL 兜底）。
     * 跳过已签名参数、/imgproxy/ 与 /cdn-cgi/image/ 路径。
     *
     * @return list<string>
     */
    public static function expandUpgradeUrls(string $url, int $minWidth = 600, int $minHeight = 320, int $maxWidth = 1280): array
    {
        $encoded = UrlNormalizer::encodeRemote($url);
        if ($encoded === null) {
            $trimmed = trim($url);

            return $trimmed === '' ? [] : [$trimmed];
        }

        $candidates = [];
        $parts = parse_url($encoded);
        $scheme = $parts['scheme'] ?? '';
        $host = $parts['host'] ?? '';
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';
        $path = $parts['path'] ?? '';
        $query = $parts['query'] ?? '';

        // 1. WordPress 裁切缩略图后缀：foo-150x150.jpg / foo-300x200.webp
        if ($scheme !== '' && $host !== '' && preg_match('/^(.*)-(\d{2,4})x(\d{2,4})(\.(?:jpe?g|png|webp))$/i', $path, $m)) {
            if ((int) $m[2] < $minWidth || (int) $m[3] < $minHeight) {
                $candidates[] = $scheme.'://'.$host.$port.$m[1].$m[4].($query !== '' ? '?'.$query : '');
            }
        }

        // 2. 未签名的小尺寸查询参数（?w=150 / ?width=300 / ?resize=300,200）
        $lowerPath = strtolower($path);
        $isSignedProxy = str_contains($lowerPath, '/imgproxy/') || str_contains($lowerPath, '/cdn-cgi/image/');
        if (! $isSignedProxy && $scheme !== '' && $host !== '' && $query !== '') {
            parse_str($query, $params);
            $signedKeys = ['sig', 'signature', 's', 'hmac', 'token', 'auth', 'x-amz-signature', 'expires'];
            $hasSig = false;
            foreach (array_keys($params) as $k) {
                if (in_array(strtolower((string) $k), $signedKeys, true)) {
                    $hasSig = true;
                    break;
                }
            }

            if (! $hasSig) {
                $upgraded = $params;
                $changed = false;
                foreach (['w', 'width'] as $key) {
                    if (isset($upgraded[$key]) && is_numeric($upgraded[$key]) && (int) $upgraded[$key] > 0 && (int) $upgraded[$key] < $minWidth) {
                        $upgraded[$key] = $maxWidth;
                        unset($upgraded['h'], $upgraded['height']);
                        $changed = true;
                    }
                }
                foreach (['resize', 'fit'] as $key) {
                    if (isset($upgraded[$key]) && is_string($upgraded[$key]) && preg_match('/^(\d+)[,x](\d+)$/i', $upgraded[$key], $rm)) {
                        if ((int) $rm[1] < $minWidth || (int) $rm[2] < $minHeight) {
                            unset($upgraded[$key]);
                            $changed = true;
                        }
                    }
                }
                if ($changed) {
                    $qs = http_build_query($upgraded);
                    $candidates[] = $scheme.'://'.$host.$port.$path.($qs !== '' ? '?'.$qs : '');
                }
            }
        }

        $candidates[] = $encoded;

        return array_values(array_unique($candidates));
    }

    private function assertSafeFormat(string $bytes): void
    {
        if (str_starts_with(ltrim(substr($bytes, 0, 256)), '<svg')) {
            throw new RuntimeException('不支持 SVG 图片处理');
        }

        $mime = '';
        if (extension_loaded('fileinfo')) {
            $finfo = new \finfo(FILEINFO_MIME_TYPE);
            $mime = (string) $finfo->buffer($bytes);
        } elseif (str_starts_with($bytes, "\x47\x49\x46\x38")) {
            $mime = 'image/gif';
        }

        if (str_contains($mime, 'gif')) {
            throw new RuntimeException('不支持 GIF 动图处理');
        }
        if (str_contains($mime, 'svg')) {
            throw new RuntimeException('不支持 SVG 图片处理');
        }
        if (str_contains($mime, 'avif') && ! function_exists('imagecreatefromavif')) {
            throw new RuntimeException('当前 GD 不支持 AVIF 图片解码');
        }
        if ($mime !== '' && ! in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/avif'], true)) {
            throw new RuntimeException("不支持的图片 MIME 类型：{$mime}");
        }
    }

    private function raiseMemoryLimit(): ?string
    {
        $original = ini_get('memory_limit');
        if ($original === false || (int) $original === -1) {
            return null;
        }
        if ($this->toBytes($original) >= 512 * 1024 * 1024) {
            return null;
        }
        @ini_set('memory_limit', '512M');

        return $original;
    }

    private function restoreMemoryLimit(?string $original): void
    {
        if ($original === null) {
            return;
        }
        if ($this->toBytes($original) > memory_get_usage(true) + (4 * 1024 * 1024)) {
            @ini_set('memory_limit', $original);
        }
    }

    private function toBytes(string $value): int
    {
        $value = trim($value);
        if ($value === '') {
            return 0;
        }
        $unit = strtolower($value[strlen($value) - 1]);
        $num = (int) $value;

        return match ($unit) {
            'g' => $num * 1024 * 1024 * 1024,
            'm' => $num * 1024 * 1024,
            'k' => $num * 1024,
            default => $num,
        };
    }

    /**
     * 采样中心 70% 区域亮度，过滤大面积纯黑夜空/剪影图。
     */
    public function isNearBlack(\GdImage $src): bool
    {
        $w = imagesx($src);
        $h = imagesy($src);
        $sum = 0.0;
        $dark = 0;
        $samples = 0;

        for ($yi = 0; $yi < 10; $yi++) {
            $y = min($h - 1, max(0, (int) ($h * (0.15 + 0.7 * $yi / 9))));
            for ($xi = 0; $xi < 16; $xi++) {
                $x = min($w - 1, max(0, (int) ($w * (0.15 + 0.7 * $xi / 15))));
                $rgb = imagecolorat($src, $x, $y);
                $luma = 0.299 * (($rgb >> 16) & 255) + 0.587 * (($rgb >> 8) & 255) + 0.114 * ($rgb & 255);
                $sum += $luma;
                if ($luma < 18) {
                    $dark++;
                }
                $samples++;
            }
        }

        return ($sum / $samples) < 22.0 || ($dark / $samples) >= 0.80;
    }

    /**
     * @param  array<int, int>|null  $targets
     * @return array<int, string>
     */
    private function writeVariants(\GdImage $src, string $basePath, string $diskName, ?array $targets = null): array
    {
        $disk = Storage::disk($diskName);
        $srcW = imagesx($src);
        $srcH = imagesy($src);

        if ($srcW / $srcH > 16 / 9) {
            $cropH = $srcH;
            $cropW = (int) round($srcH * 16 / 9);
        } else {
            $cropW = $srcW;
            $cropH = (int) round($srcW * 9 / 16);
        }
        $x = (int) floor(($srcW - $cropW) / 2);
        $y = (int) floor(($srcH - $cropH) / 2);

        $written = [];
        foreach ($targets ?? $this->variants as $width => $quality) {
            $width = (int) $width;
            $height = (int) round($width * 9 / 16);
            $dest = imagecreatetruecolor($width, $height);
            imagefill($dest, 0, 0, imagecolorallocate($dest, 255, 255, 255));
            imagealphablending($dest, true);
            imagecopyresampled($dest, $src, 0, 0, $x, $y, $width, $height, $cropW, $cropH);
            ob_start();
            $ok = imagewebp($dest, null, (int) $quality);
            $webp = ob_get_clean();
            imagedestroy($dest);

            $path = $this->variantPath($basePath, $width);
            if (! $ok || ! $webp || ! $disk->put($path, $webp)) {
                throw new RuntimeException("图片转换或写入失败: {$path}");
            }
            $written[$width] = $path;
        }

        return $written;
    }

    private function fixOrientation(\GdImage $image, string $binary): \GdImage
    {
        if (! function_exists('exif_read_data')) {
            return $image;
        }
        $stream = fopen('php://memory', 'rb+');
        if (! $stream) {
            return $image;
        }
        fwrite($stream, $binary);
        rewind($stream);
        $exif = @exif_read_data($stream);
        fclose($stream);

        $angle = match ((int) ($exif['Orientation'] ?? 1)) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };
        if ($angle === 0) {
            return $image;
        }
        $rotated = imagerotate($image, $angle, 0);
        if ($rotated !== false) {
            imagedestroy($image);

            return $rotated;
        }

        return $image;
    }
}
