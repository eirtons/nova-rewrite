<?php

namespace Inova\NovaRewrite\Collect;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Inova\NovaRewrite\Support\ContentConfig;
use InvalidArgumentException;

/**
 * 统一图库适配器（供应商无关接口）：
 * 业务站只调用 search($query)，底层按 IMAGE_API_DRIVER / IMAGE_API_URL / IMAGE_API_KEY 切换，
 * 目前内置 pixabay（主源）与 commons（免 Key 兜底）。
 */
class StockImageClient
{
    public const DEFAULT_URLS = [
        'pixabay' => 'https://pixabay.com/api/',
        'commons' => 'https://commons.wikimedia.org/w/api.php',
    ];

    public function __construct(
        private readonly ?ContentConfig $config = null,
    ) {}

    public function driver(): string
    {
        return strtolower(trim((string) ($this->config()->get('stock_images.driver') ?: 'pixabay')));
    }

    public function endpoint(?string $driver = null): string
    {
        $resolved = $driver ?? $this->driver();
        $custom = trim((string) ($this->config()->get('stock_images.url') ?? ''));
        if ($custom !== '' && $driver === null) {
            return $custom;
        }

        return self::DEFAULT_URLS[$resolved]
            ?? throw new InvalidArgumentException("不支持的图库驱动: {$resolved}");
    }

    /**
     * 统一搜索接口。
     *
     * @return list<array{
     *   url: string,
     *   width: int,
     *   height: int,
     *   author: string,
     *   tags: string,
     *   source_url: string,
     *   license: string,
     *   license_url: string,
     *   provider: string
     * }>
     */
    public function search(string $query, int $limit = 10, int $page = 1, ?string $driver = null): array
    {
        $resolved = strtolower(trim($driver ?? $this->driver()));
        $cooldownKey = "nova_rewrite:stock_image:{$resolved}:cooldown";
        if (Cache::has($cooldownKey)) {
            return [];
        }

        return match ($resolved) {
            'pixabay' => $this->searchPixabay($query, $limit, $page, $cooldownKey),
            'commons' => $this->searchCommons($query, $limit, $cooldownKey),
            default => throw new InvalidArgumentException("不支持的图库驱动: {$resolved}"),
        };
    }

    public static function userAgent(): string
    {
        $appUrl = trim((string) config('app.url', ''));
        if ($appUrl !== '' && filter_var($appUrl, FILTER_VALIDATE_URL)) {
            return 'NovaRewriteBot/1.0 (+'.$appUrl.')';
        }

        return 'NovaRewriteBot/1.0';
    }

    /** @return list<array<string, mixed>> */
    private function searchPixabay(string $query, int $limit, int $page, string $cooldownKey): array
    {
        $key = (string) ($this->config()->get('stock_images.api_key') ?? '');
        if ($key === '') {
            return [];
        }

        $res = Http::withHeaders(['User-Agent' => self::userAgent()])
            ->timeout((int) $this->config()->get('stock_images.timeout', 15))
            ->get($this->endpoint(), [
                'key' => $key,
                'q' => $query,
                'image_type' => 'photo',
                'orientation' => 'horizontal',
                'safesearch' => 'true',
                'per_page' => max(3, min(50, $limit)),
                'page' => max(1, $page),
            ]);

        if ($res->status() === 429) {
            Cache::put($cooldownKey, true, now()->addMinutes(max(1, (int) $this->config()->get('stock_images.cooldown_minutes', 15))));

            return [];
        }

        if (! $res->successful()) {
            return [];
        }

        $items = [];
        foreach ((array) ($res->json('hits') ?? []) as $hit) {
            $url = (string) ($hit['largeImageURL'] ?? $hit['webformatURL'] ?? '');
            if ($url === '') {
                continue;
            }
            $items[] = [
                'url' => $url,
                'width' => (int) ($hit['imageWidth'] ?? 0),
                'height' => (int) ($hit['imageHeight'] ?? 0),
                'author' => (string) ($hit['user'] ?? ''),
                'tags' => (string) ($hit['tags'] ?? ''),
                'source_url' => (string) ($hit['pageURL'] ?? $url),
                'license' => 'Pixabay Content License',
                'license_url' => 'https://pixabay.com/service/license-summary/',
                'provider' => 'pixabay',
            ];
        }

        return $items;
    }

    /** @return list<array<string, mixed>> */
    private function searchCommons(string $query, int $limit, string $cooldownKey): array
    {
        $res = Http::withHeaders(['User-Agent' => self::userAgent()])
            ->timeout((int) $this->config()->get('stock_images.timeout', 15))
            ->get($this->endpoint('commons'), [
                'action' => 'query',
                'format' => 'json',
                'generator' => 'search',
                'gsrnamespace' => 6,
                'gsrlimit' => max(1, min(30, $limit)),
                'gsrsearch' => $query.' filetype:bitmap',
                'prop' => 'imageinfo',
                'iiprop' => 'url|size|extmetadata',
                'iiurlwidth' => 1600,
            ]);

        if ($res->status() === 429) {
            Cache::put($cooldownKey, true, now()->addMinutes(max(1, (int) $this->config()->get('stock_images.cooldown_minutes', 15))));

            return [];
        }

        if (! $res->successful()) {
            return [];
        }

        $items = [];
        foreach ((array) ($res->json('query.pages') ?? []) as $page) {
            $info = (array) ($page['imageinfo'][0] ?? []);
            $url = (string) ($info['thumburl'] ?? $info['url'] ?? '');
            if ($url === '') {
                continue;
            }
            $meta = (array) ($info['extmetadata'] ?? []);
            $title = (string) ($page['title'] ?? '');
            $items[] = [
                'url' => $url,
                'width' => (int) ($info['thumbwidth'] ?? $info['width'] ?? 0),
                'height' => (int) ($info['thumbheight'] ?? $info['height'] ?? 0),
                'author' => trim(strip_tags((string) ($meta['Artist']['value'] ?? ''))),
                'tags' => '',
                'source_url' => $title !== '' ? 'https://commons.wikimedia.org/wiki/'.str_replace(' ', '_', $title) : $url,
                'license' => trim(strip_tags((string) ($meta['LicenseShortName']['value'] ?? 'Wikimedia Commons'))),
                'license_url' => trim((string) ($meta['LicenseUrl']['value'] ?? 'https://commons.wikimedia.org/')),
                'provider' => 'commons',
            ];
        }

        return $items;
    }

    private function config(): ContentConfig
    {
        return $this->config ?? app(ContentConfig::class);
    }
}
