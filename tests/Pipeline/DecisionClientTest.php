<?php

namespace Inova\NovaRewrite\Tests\Pipeline;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Inova\NovaRewrite\Pipeline\DecisionClient;
use Inova\NovaRewrite\Support\ContentConfig;
use Inova\NovaRewrite\Tests\TestCase;

class DecisionClientTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::forget(DecisionClient::COOLDOWN_KEY);
        Cache::forget(DecisionClient::TRANSPORT_COOLDOWN_KEY);
    }

    public function test_disabled_by_default_and_skips_http(): void
    {
        Http::fake();

        $client = app(DecisionClient::class);
        $this->assertFalse($client->enabled());

        $res = $client->screenSource('Sample title', 'Sample body', 'US consumer hardware');
        $this->assertTrue($res['passed']);
        $this->assertTrue($res['skipped']);
        $this->assertSame('disabled', $res['reason']);
        Http::assertNothingSent();
    }

    public function test_decision_api_key_cannot_be_written_to_db(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        app(ContentConfig::class)->set('decision.api_key', 'secret-value');
    }

    public function test_enforce_blocks_low_score_while_observe_allows(): void
    {
        config()->set('nova-rewrite.decision.enabled', true);
        config()->set('nova-rewrite.decision.api_key', 'test-decision-key');
        config()->set('nova-rewrite.decision.url', 'https://example.test/v1beta/decisions');

        Http::fake([
            'https://example.test/v1beta/decisions' => Http::response([
                'answers' => [
                    'is_us_audience' => ['noul' => 0.25, 'confidence' => 0.75, 'type' => 'noul'],
                    'is_on_topic' => ['noul' => 0.90, 'confidence' => 0.90, 'type' => 'noul'],
                    'is_adsense_safe' => ['noul' => 0.95, 'confidence' => 0.95, 'type' => 'noul'],
                    'is_original_media' => ['noul' => 0.40, 'confidence' => 0.60, 'type' => 'noul'],
                    'editorial_quality' => ['score' => 1.1, 'confidence' => 0.80, 'type' => 'score'],
                ],
            ], 200),
        ]);

        // observe 模式：记录原因但不拦截
        config()->set('nova-rewrite.decision.mode', 'observe');
        $client = app(DecisionClient::class);
        $obs = $client->screenSource('UK promo post', 'Discount coupon code', 'US tech guides');
        $this->assertTrue($obs['passed']);
        $this->assertFalse($obs['skipped']);
        $this->assertSame('observe', $obs['mode']);
        $this->assertStringContainsString('us<0.7', (string) $obs['reason']);

        // enforce 模式：同样低分直接拦截
        config()->set('nova-rewrite.decision.mode', 'enforce');
        $enf = $client->screenSource('UK promo post', 'Discount coupon code', 'US tech guides');
        $this->assertFalse($enf['passed']);
        $this->assertSame('enforce', $enf['mode']);
        $this->assertStringContainsString('qual<2.2', (string) $enf['reason']);
    }

    public function test_high_score_passes_under_enforce(): void
    {
        config()->set('nova-rewrite.decision.enabled', true);
        config()->set('nova-rewrite.decision.mode', 'enforce');
        config()->set('nova-rewrite.decision.api_key', 'test-decision-key');
        config()->set('nova-rewrite.decision.url', 'https://example.test/v1beta/decisions');

        Http::fake([
            'https://example.test/v1beta/decisions' => Http::response([
                'answers' => [
                    'is_us_audience' => ['noul' => 0.93, 'confidence' => 0.93, 'type' => 'noul'],
                    'is_on_topic' => ['noul' => 0.91, 'confidence' => 0.91, 'type' => 'noul'],
                    'is_adsense_safe' => ['noul' => 0.98, 'confidence' => 0.98, 'type' => 'noul'],
                    'is_original_media' => ['noul' => 0.89, 'confidence' => 0.89, 'type' => 'noul'],
                    'editorial_quality' => ['score' => 3.4, 'confidence' => 0.85, 'type' => 'score'],
                ],
            ], 200),
        ]);

        $res = app(DecisionClient::class)->screenSource('US regulation update', 'Detailed factual summary...', 'US industry news');
        $this->assertTrue($res['passed']);
        $this->assertNull($res['reason']);
        $this->assertSame(3.4, $res['scores']['qual']);
    }

    public function test_429_triggers_cooldown_and_fails_open_without_blocking_pipeline(): void
    {
        config()->set('nova-rewrite.decision.enabled', true);
        config()->set('nova-rewrite.decision.mode', 'enforce');
        config()->set('nova-rewrite.decision.api_key', 'test-decision-key');
        config()->set('nova-rewrite.decision.url', 'https://example.test/v1beta/decisions');

        Http::fake([
            'https://example.test/v1beta/decisions' => Http::response(['error' => 'rate limited'], 429),
        ]);

        $client = app(DecisionClient::class);
        $first = $client->screenSource('Title', 'Body', 'US news');
        $this->assertTrue($first['passed']);
        $this->assertTrue($first['skipped']);
        $this->assertTrue($client->coolingDown());

        $second = $client->screenSource('Title', 'Body', 'US news');
        $this->assertSame('cooldown', $second['reason']);
        Http::assertSentCount(1);
    }
}
