<?php

namespace Inova\NovaRewrite\Collect;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * 通用响应式 WebP 图片处理器（从 touchline/Images 抽离，与业务 Model 解耦）：
 * - 尺寸与像素安全校验（默认 >= 640x360 且 < 2500 万像素）
 * - EXIF 方向自动修正
 * - 中心 70% 区域亮度检测（过滤纯黑夜空/剪影图）
 * - 16:9 居中裁切并一次性输出多档 WebP（默认 1280/768/480）
 */
class StockImageProcessor
{
    /** @var array<int, int> */
    private array $variants;

    private int $minWidth;

    private int $minHeight;

    private int $maxPixels;

    /** @param array<int, int>|null $variants */
    public function __construct(?array $variants = null, ?int $minWidth = null, ?int $minHeight = null, ?int $maxPixels = null)
    {
        $cfg = (array) config('nova-rewrite.stock_images', []);
        $this->variants = $variants ?? (array) ($cfg['variants'] ?? [1280 => 72, 768 => 72, 480 => 76]);
        krsort($this->variants);
        $this->minWidth = $minWidth ?? (int) ($cfg['min_width'] ?? 640);
        $this->minHeight = $minHeight ?? (int) ($cfg['min_height'] ?? 360);
        $this->maxPixels = $maxPixels ?? (int) ($cfg['max_pixels'] ?? 25000000);
    }

    /**
     * 主档（最大宽度，默认 1280）直接用 basePath，其余档位在扩展名前追加 -{width}。
     */
    public function variantPath(string $basePath, int $width): string
    {
        $primaryWidth = (int) array_key_first($this->variants);
        if ($width === $primaryWidth) {
            return $basePath;
        }

        return (string) preg_replace('/\.webp$/i', "-{$width}.webp", $basePath);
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
    ): array {
        $size = @getimagesizefromstring($bytes);
        if (! $size || $size[0] < $this->minWidth || $size[1] < $this->minHeight || ($size[0] * $size[1]) >= $this->maxPixels) {
            throw new RuntimeException("图片尺寸不合法：需至少 {$this->minWidth}×{$this->minHeight} 且小于 {$this->maxPixels} 像素");
        }

        $src = @imagecreatefromstring($bytes);
        if ($src === false) {
            throw new RuntimeException('无法解码图片数据');
        }

        $src = $this->fixOrientation($src, $bytes);

        if ($rejectNearBlack && $this->isNearBlack($src)) {
            imagedestroy($src);
            throw new RuntimeException('图片中心区域过暗，跳过入库');
        }

        $dir = trim($directory, '/');
        $basePath = ($dir !== '' ? $dir.'/' : '').Str::uuid().'.webp';
        $written = $this->writeVariants($src, $basePath, $diskName);
        imagedestroy($src);

        $primaryWidth = (int) array_key_first($this->variants);

        return [
            'path' => $basePath,
            'variants' => $written,
            'width' => $primaryWidth,
            'height' => (int) round($primaryWidth * 9 / 16),
        ];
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

    /** @return array<int, string> */
    private function writeVariants(\GdImage $src, string $basePath, string $diskName): array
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
        foreach ($this->variants as $width => $quality) {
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
