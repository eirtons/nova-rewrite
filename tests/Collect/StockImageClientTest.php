<?php

namespace Inova\NovaRewrite\Tests\Collect;

use Illuminate\Support\Facades\Http;
use Inova\NovaRewrite\Collect\StockImageClient;
use Inova\NovaRewrite\Tests\TestCase;

class StockImageClientTest extends TestCase
{
    public function test_pixabay_search_uses_configured_key_and_custom_url(): void
    {
        config()->set('nova-rewrite.stock_images.driver', 'pixabay');
        config()->set('nova-rewrite.stock_images.url', 'https://proxy.example.test/images');
        config()->set('nova-rewrite.stock_images.api_key', 'test-key');
        config()->set('app.url', 'https://demo.example.com');

        Http::fake([
            'https://proxy.example.test/images*' => Http::response([
                'hits' => [[
                    'largeImageURL' => 'https://cdn.example.test/pic1.jpg',
                    'imageWidth' => 1600,
                    'imageHeight' => 900,
                    'user' => 'Alice',
                    'tags' => 'city, bridge',
                    'pageURL' => 'https://pixabay.com/photos/1/',
                ]],
            ]),
        ]);

        $items = app(StockImageClient::class)->search('city bridge', 5);

        $this->assertCount(1, $items);
        $this->assertSame('pixabay', $items[0]['provider']);
        $this->assertSame('https://cdn.example.test/pic1.jpg', $items[0]['url']);
        $this->assertSame('Alice', $items[0]['author']);
        $this->assertSame('NovaRewriteBot/1.0 (+https://demo.example.com)', StockImageClient::userAgent());
    }

    public function test_commons_fallback_works_without_api_key(): void
    {
        config()->set('nova-rewrite.stock_images.api_key', null);

        Http::fake([
            'https://commons.wikimedia.org/w/api.php*' => Http::response([
                'query' => [
                    'pages' => [
                        '123' => [
                            'title' => 'File:Sample_Photo.jpg',
                            'imageinfo' => [[
                                'thumburl' => 'https://upload.wikimedia.org/sample.jpg',
                                'thumbwidth' => 1600,
                                'thumbheight' => 1000,
                                'extmetadata' => [
                                    'Artist' => ['value' => '<span>Bob</span>'],
                                    'LicenseShortName' => ['value' => 'CC BY 4.0'],
                                    'LicenseUrl' => ['value' => 'https://creativecommons.org/licenses/by/4.0/'],
                                ],
                            ]],
                        ],
                    ],
                ],
            ]),
        ]);

        $items = app(StockImageClient::class)->search('sample photo', 5, 1, 'commons');

        $this->assertCount(1, $items);
        $this->assertSame('commons', $items[0]['provider']);
        $this->assertSame('Bob', $items[0]['author']);
        $this->assertSame('CC BY 4.0', $items[0]['license']);
    }

    public function test_429_triggers_cooldown_and_skips_next_call(): void
    {
        config()->set('nova-rewrite.stock_images.driver', 'pixabay');
        config()->set('nova-rewrite.stock_images.api_key', 'test-key');

        Http::fake([
            'https://pixabay.com/api/*' => Http::response([], 429),
        ]);

        $client = app(StockImageClient::class);
        $this->assertSame([], $client->search('test'));
        $this->assertSame([], $client->search('test'));
        Http::assertSentCount(1);
    }

    public function test_search_caches_non_empty_results_and_normalizes_query(): void
    {
        config()->set('nova-rewrite.stock_images.driver', 'pixabay');
        config()->set('nova-rewrite.stock_images.api_key', 'test-key');
        config()->set('nova-rewrite.stock_images.cache_ttl_minutes', 1440);

        Http::fake([
            'https://pixabay.com/api/*' => Http::response([
                'hits' => [[
                    'largeImageURL' => 'https://cdn.example.test/garden.jpg',
                    'imageWidth' => 1600,
                    'imageHeight' => 900,
                    'user' => 'Gardener',
                    'tags' => 'garden, flowers',
                    'pageURL' => 'https://pixabay.com/photos/2/',
                ]],
            ]),
        ]);

        $client = app(StockImageClient::class);
        $first = $client->search('Home   Gardening', 10, 1);
        $second = $client->search('home gardening', 10, 1);

        $this->assertCount(1, $first);
        $this->assertSame($first, $second);
        Http::assertSentCount(1);
    }

    public function test_search_does_not_cache_empty_results(): void
    {
        config()->set('nova-rewrite.stock_images.driver', 'pixabay');
        config()->set('nova-rewrite.stock_images.api_key', 'test-key');
        config()->set('nova-rewrite.stock_images.cache_ttl_minutes', 1440);

        Http::fake([
            'https://pixabay.com/api/*' => Http::sequence()
                ->push(['hits' => []], 200)
                ->push(['hits' => [[
                    'largeImageURL' => 'https://cdn.example.test/retry.jpg',
                    'imageWidth' => 1280,
                    'imageHeight' => 720,
                    'user' => 'Alice',
                    'tags' => 'lawn',
                    'pageURL' => 'https://pixabay.com/photos/3/',
                ]]], 200),
        ]);

        $client = app(StockImageClient::class);
        $this->assertSame([], $client->search('lawn care', 10, 1));
        $this->assertCount(1, $client->search('lawn care', 10, 1));
        Http::assertSentCount(2);
    }
}
