<?php

namespace Inova\NovaRewrite\Tests\Pipeline;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Inova\NovaRewrite\Collect\ImageRelevanceJudge;
use Inova\NovaRewrite\Pipeline\AiClient;
use Inova\NovaRewrite\Tests\TestCase;
use RuntimeException;

class AiClientJsonLightTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::forget(AiClient::COOLDOWN_KEY);
        Cache::forget(AiClient::TRANSPORT_COOLDOWN_KEY);
        config([
            'nova-rewrite.gateway.enabled' => true,
            'nova-rewrite.gateway.api_key' => 'test-key',
            'nova-rewrite.gateway.url' => 'https://gateway.test/v1/chat/completions',
            'nova-rewrite.gateway.model' => 'main-model',
            'nova-rewrite.gateway.extract_model' => null,
            'nova-rewrite.gateway.image_judge_model' => null,
            'nova-rewrite.gateway.image_judge_enabled' => true,
            'nova-rewrite.gateway.timeout' => 120,
            'nova-rewrite.gateway.connect_timeout' => 15,
            'nova-rewrite.gateway.retry_times' => 3,
            'nova-rewrite.gateway.retry_sleep_ms' => 0,
            'nova-rewrite.gateway.cooldown_minutes' => 15,
        ]);
    }

    public function test_json_light_sends_raw_user_text_short_timeout_and_logs_telemetry(): void
    {
        Log::spy();
        Http::fake([
            'gateway.test/v1/chat/completions' => Http::response([
                'choices' => [['message' => ['content' => '{"cover":1,"inline":null}']]],
                'usage' => [
                    'prompt_tokens' => 180,
                    'prompt_tokens_details' => ['cached_tokens' => 120],
                    'completion_tokens' => 12,
                ],
            ], 200, ['x-request-id' => 'req-light-1']),
        ]);

        $client = app(AiClient::class);
        $result = $client->jsonLight('static judge system', "Topic: Energy\nAllow inline: no");

        $this->assertSame(['cover' => 1, 'inline' => null], $result);
        $this->assertSame(180, $client->lastUsage['input_tokens']);
        $this->assertSame(120, $client->lastUsage['cached_tokens']);
        $this->assertSame(12, $client->lastUsage['output_tokens']);

        Http::assertSentCount(1);
        $sent = Http::recorded()[0][0]->data();
        $this->assertSame('main-model', $sent['model']);
        $this->assertSame(200, $sent['max_tokens']);
        $this->assertSame(0.0, (float) $sent['temperature']);
        $this->assertSame('static judge system', $sent['messages'][0]['content']);
        $this->assertSame("Topic: Energy\nAllow inline: no", $sent['messages'][1]['content']);
        $this->assertArrayHasKey('prompt_cache_key', $sent);

        Log::shouldHaveReceived('log')->withArgs(function (string $level, string $event, array $ctx): bool {
            return $level === 'info'
                && $event === 'nova_rewrite.ai_call'
                && $ctx['stage'] === 'image_judge'
                && $ctx['model'] === 'main-model'
                && $ctx['timeout_seconds'] === 10
                && $ctx['http_status'] === 200
                && $ctx['request_id'] === 'req-light-1'
                && $ctx['prompt_tokens'] === 180
                && $ctx['cached_tokens'] === 120
                && $ctx['completion_tokens'] === 12
                && $ctx['input'] === 180
                && $ctx['cached'] === 120
                && $ctx['output'] === 12
                && $ctx['failure'] === null
                && $ctx['cooldown_seconds'] === 0;
        });
    }

    public function test_json_light_resolves_model_priority_and_timeout_overrides(): void
    {
        Log::spy();
        Http::fake([
            '*' => Http::response(['choices' => [['message' => ['content' => '{"cover":0,"inline":null}']]]]),
        ]);

        $client = app(AiClient::class);

        // 1. 回退 gateway.model
        $client->jsonLight('sys', 'user');
        $this->assertSame('main-model', Http::recorded()[0][0]->data()['model']);

        // 2. image_judge_model 为空时回退 extract_model
        config()->set('nova-rewrite.gateway.extract_model', 'extract-fast');
        $client->jsonLight('sys', 'user');
        $this->assertSame('extract-fast', Http::recorded()[1][0]->data()['model']);

        // 3. image_judge_model 优先于 extract_model
        config()->set('nova-rewrite.gateway.image_judge_model', 'judge-nano');
        $client->jsonLight('sys', 'user');
        $this->assertSame('judge-nano', Http::recorded()[2][0]->data()['model']);

        // 4. 显式 $model 参数最高优先级 + 显式 $timeout 覆盖
        $client->jsonLight('sys', 'user', 150, 'image_judge', 'explicit-model', 4, 0.1);
        $explicitReq = Http::recorded()[3][0]->data();
        $this->assertSame('explicit-model', $explicitReq['model']);
        $this->assertSame(150, $explicitReq['max_tokens']);
        $this->assertSame(0.1, (float) $explicitReq['temperature']);

        Log::shouldHaveReceived('log')->withArgs(
            fn (string $level, string $event, array $ctx): bool => $event === 'nova_rewrite.ai_call'
                && $ctx['model'] === 'explicit-model'
                && $ctx['timeout_seconds'] === 4
        );
    }

    public function test_json_light_respects_enabled_and_cooling_down(): void
    {
        Http::fake();
        $client = app(AiClient::class);

        // 未配置 Key 时直接拒绝，不发请求
        config()->set('nova-rewrite.gateway.api_key', null);
        try {
            $client->jsonLight('sys', 'user');
            $this->fail('Expected RuntimeException when gateway is disabled');
        } catch (RuntimeException) {
        }
        Http::assertSentCount(0);

        // 冷却中直接拒绝并记 cooldown 遥测，不发请求
        config()->set('nova-rewrite.gateway.api_key', 'test-key');
        Cache::put(AiClient::TRANSPORT_COOLDOWN_KEY, true, now()->addMinutes(2));
        Log::spy();
        try {
            $client->jsonLight('sys', 'user');
            $this->fail('Expected RuntimeException when gateway is cooling down');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('冷却中', $e->getMessage());
        }
        Http::assertSentCount(0);
        Log::shouldHaveReceived('log')->withArgs(
            fn (string $level, string $event, array $ctx): bool => $level === 'warning'
                && $event === 'nova_rewrite.ai_call'
                && $ctx['stage'] === 'image_judge'
                && $ctx['failure'] === 'cooldown'
        );
    }

    public function test_json_light_does_not_retry_and_applies_tiered_cooldown_rules(): void
    {
        $client = app(AiClient::class);

        // 1. 短超时 / 连接超时：不重试，且不写入全局 TRANSPORT_COOLDOWN_KEY
        Log::spy();
        $attempts = 0;
        Http::fake([
            '*' => function () use (&$attempts): never {
                $attempts++;
                throw new ConnectionException('cURL error 28: Operation timed out after 10000 milliseconds');
            },
        ]);
        try {
            $client->jsonLight('sys', 'user');
            $this->fail('Expected ConnectionException on timeout');
        } catch (ConnectionException) {
        }
        $this->assertSame(1, $attempts);
        $this->assertFalse(Cache::has(AiClient::TRANSPORT_COOLDOWN_KEY));
        $this->assertFalse(Cache::has(AiClient::COOLDOWN_KEY));
        Log::shouldHaveReceived('log')->withArgs(
            fn (string $level, string $event, array $ctx): bool => $level === 'warning'
                && $event === 'nova_rewrite.ai_call'
                && $ctx['stage'] === 'image_judge'
                && $ctx['failure'] === 'timeout'
                && $ctx['cooldown_seconds'] === 0
        );

        // 2a. 共用主改写模型（image_judge_model 为空）遇到 HTTP 5xx：不重试，写入全局 TRANSPORT_COOLDOWN_KEY
        Log::spy();
        Http::swap(new Factory);
        Http::fake(['*' => Http::response(['error' => 'upstream down'], 503)]);
        try {
            $client->jsonLight('sys', 'user');
            $this->fail('Expected RequestException on 503');
        } catch (RequestException $e) {
            $this->assertSame(503, $e->response->status());
        }
        Http::assertSentCount(1);
        $this->assertTrue(Cache::has(AiClient::TRANSPORT_COOLDOWN_KEY));
        Log::shouldHaveReceived('log')->withArgs(
            fn (string $level, string $event, array $ctx): bool => $level === 'warning'
                && $event === 'nova_rewrite.ai_call'
                && $ctx['stage'] === 'image_judge'
                && $ctx['model'] === 'main-model'
                && $ctx['failure'] === 'upstream'
                && $ctx['cooldown_seconds'] === 120
        );
        Cache::forget(AiClient::TRANSPORT_COOLDOWN_KEY);

        // 2b. 独立 image_judge_model 遇到 HTTP 5xx：不重试，不熔断全局主链 TRANSPORT_COOLDOWN_KEY
        config()->set('nova-rewrite.gateway.image_judge_model', 'judge-nano');
        Log::spy();
        Http::swap(new Factory);
        Http::fake(['*' => Http::response(['error' => 'upstream down'], 503)]);
        try {
            $client->jsonLight('sys', 'user');
            $this->fail('Expected RequestException on 503 with independent judge model');
        } catch (RequestException $e) {
            $this->assertSame(503, $e->response->status());
        }
        Http::assertSentCount(1);
        $this->assertFalse(Cache::has(AiClient::TRANSPORT_COOLDOWN_KEY));
        $this->assertFalse($client->coolingDown());
        Log::shouldHaveReceived('log')->withArgs(
            fn (string $level, string $event, array $ctx): bool => $level === 'warning'
                && $event === 'nova_rewrite.ai_call'
                && $ctx['stage'] === 'image_judge'
                && $ctx['model'] === 'judge-nano'
                && $ctx['failure'] === 'upstream'
                && $ctx['cooldown_seconds'] === 0
        );

        // 3. HTTP 429（即使独立轻量模型）：不重试，仍写入全局 COOLDOWN_KEY
        Http::swap(new Factory);
        Http::fake(['*' => Http::response(['error' => 'rate limited'], 429)]);
        try {
            $client->jsonLight('sys', 'user');
            $this->fail('Expected RequestException on 429');
        } catch (RequestException $e) {
            $this->assertSame(429, $e->response->status());
        }
        Http::assertSentCount(1);
        $this->assertTrue(Cache::has(AiClient::COOLDOWN_KEY));
    }

    public function test_json_light_integrates_with_image_relevance_judge(): void
    {
        Http::fake([
            '*' => Http::response(['choices' => [['message' => ['content' => '{"cover":1,"inline":0}']]]]),
        ]);

        $client = app(AiClient::class);
        $result = ImageRelevanceJudge::judge(
            'Regional Grid Battery Expansion',
            'Energy',
            [
                ['index' => 0, 'tags' => 'solar, panel', 'slug' => 'solar-1'],
                ['index' => 1, 'tags' => 'battery, substation', 'slug' => 'battery-2'],
            ],
            fn (string $sys, string $user): array => $client->jsonLight($sys, $user),
            allowInline: false
        );

        // 服务端兜底仍强制清零 inline
        $this->assertSame(['cover' => 1, 'inline' => null, 'used_ai' => true, 'error' => null], $result);
    }

    public function test_json_light_diagnoses_non_json_gateway_response_upfront_and_logs_short_aliases(): void
    {
        Log::spy();
        $html = '<html><body>Bad Gateway</body></html>';
        Http::fake([
            '*' => Http::response($html, 200, ['Content-Type' => 'text/html']),
        ]);

        $client = app(AiClient::class);
        try {
            $client->jsonLight('sys', 'user');
            $this->fail('Expected RuntimeException on non-JSON gateway response');
        } catch (RuntimeException $e) {
            $this->assertSame('AI 返回的不是 JSON', $e->getMessage());
        }

        Log::shouldHaveReceived('log')->withArgs(function (string $level, string $event, array $ctx) use ($html): bool {
            return $level === 'warning'
                && $event === 'nova_rewrite.ai_call'
                && $ctx['stage'] === 'image_judge'
                && $ctx['failure'] === 'invalid_json'
                && is_array($ctx['json_error'] ?? null)
                && $ctx['json_error']['response_bytes'] === strlen($html)
                && $ctx['json_error']['has_open_brace'] === false
                && $ctx['input'] === 0
                && $ctx['cached'] === 0
                && $ctx['output'] === 0;
        });
    }
}
