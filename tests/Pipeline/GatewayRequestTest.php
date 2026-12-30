<?php

namespace Inova\NovaRewrite\Tests\Pipeline;

use Illuminate\Support\Facades\Http;
use Inova\NovaRewrite\Pipeline\AiClient;
use Inova\NovaRewrite\Pipeline\GatewayRequest;
use Inova\NovaRewrite\Rules\PromptBlocks;
use Inova\NovaRewrite\Tests\TestCase;

class GatewayRequestTest extends TestCase
{
    public function test_rejected_sampling_is_removed_only_on_the_second_attempt(): void
    {
        config([
            'nova-rewrite.gateway.api_key' => 'test',
            'nova-rewrite.gateway.url' => 'https://gateway.test/v1/chat/completions',
            'nova-rewrite.gateway.retry_times' => 2,
        ]);
        Http::fakeSequence()
            ->push(['error' => ['message' => 'With this reasoning effort, omit the listed fields or use {"temperature": 1, "frequency_penalty": 0}.']], 400)
            ->push(['choices' => [['message' => ['content' => '{"ok":true}']]]]);

        $result = (new AiClient)->json('rules', ['a' => ['b' => 1]], stage: 'generation');

        $this->assertTrue($result['ok']);
        Http::assertSentCount(2);
        [$first, $second] = Http::recorded()->map(fn ($pair) => $pair[0]->data())->all();
        $this->assertSame(0.55, $first['temperature']);
        $this->assertSame(0.15, $first['frequency_penalty']);
        $this->assertSame('{"a":{"b":1}}', $first['messages'][1]['content']);
        unset($first['temperature'], $first['frequency_penalty']);
        $this->assertSame($first, $second);
    }

    public function test_responses_retry_is_bounded_and_other_errors_are_not_replayed(): void
    {
        $unsupported = ['error' => ['message' => "Unsupported value: 'temperature' does not support 0.35 with this model."]];
        Http::fakeSequence()->push($unsupported, 400)->push($unsupported, 400)
            ->push(['error' => ['message' => 'Request blocked.']], 400)
            ->push($unsupported, 429)->push($unsupported, 400);
        $body = ['input' => [], 'temperature' => 0.35];
        foreach ([400, 400, 429] as $status) {
            $this->assertSame($status, GatewayRequest::post(Http::acceptJson(), 'https://gateway.test/v1/responses', $body)->status());
        }
        GatewayRequest::post(Http::acceptJson(), 'https://gateway.test/v1/messages', ['system' => [], 'messages' => [], 'temperature' => 0.2]);
        Http::assertSentCount(5);
        $this->assertArrayNotHasKey('temperature', Http::recorded()[1][0]->data());
    }

    public function test_metrics_compare_shared_prefix_without_logging_text(): void
    {
        $a = GatewayRequest::metrics(PromptBlocks::writerPrefix(), 'revise', 100, 60, [['code' => 'number_check'], 'private'], [
            'user_bytes' => 512,
            'payload_bytes' => 4096,
            'cache_key_sent' => false,
        ]);
        $b = GatewayRequest::metrics(PromptBlocks::writerPrefix(true), 'revision', null, null);
        $this->assertSame($a['prefix_hash'], $b['prefix_hash']);
        $this->assertSame($a['prefix_hashes']['2048'], $b['prefix_hashes']['2048']);
        $this->assertSame($a['prefix_hashes']['4096'], $a['prefix_hash']);
        $this->assertSame($a['prefix_hashes']['6144'], $b['prefix_hashes']['6144']);
        $this->assertSame(
            GatewayRequest::resolveCacheKey(PromptBlocks::writerPrefix(false), 'generation', 'a', 'https://a.test'),
            GatewayRequest::resolveCacheKey(PromptBlocks::writerPrefix(true), 'revision', 'b', 'https://a.test')
        );
        $this->assertNotSame($a['prompt_version'], $b['prompt_version']);
        $this->assertSame('revise', $a['stage']);
        $this->assertSame(strlen(PromptBlocks::writerPrefix()), $a['system_bytes']);
        $this->assertSame(512, $a['user_bytes']);
        $this->assertSame(4096, $a['payload_bytes']);
        $this->assertFalse($a['cache_key_sent']);
        $this->assertNull($b['cache_key_sent']);
        $this->assertSame(40, $a['uncached_tokens']);
        $this->assertNull($b['uncached_tokens']);
        $this->assertSame('revision', $a['phase']);
        $this->assertSame(['number_check'], $a['issue_codes']);
    }

    public function test_sampling_400_recovery_is_bounded_and_preserves_429_and_non_param_400(): void
    {
        config([
            'nova-rewrite.gateway.api_key' => 'test',
            'nova-rewrite.gateway.url' => 'https://gateway.test/v1/chat/completions',
            'nova-rewrite.gateway.retry_times' => 3,
            'nova-rewrite.gateway.retry_sleep_ms' => 0,
        ]);

        // 1. 非参数 400 不重发（1 次请求即失败）
        Http::fakeSequence()->push(['error' => ['message' => 'Invalid JSON schema payload.']], 400);
        try {
            (new AiClient)->json('rules', ['k' => 1], stage: 'generation');
            $this->fail('Expected non-param 400 RequestException');
        } catch (\Illuminate\Http\Client\RequestException $e) {
            $this->assertSame(400, $e->response->status());
        }
        Http::assertSentCount(1);

        // 2. 参数 400 去掉 sampling 后重发若遇到 429，严格封顶 2 次调用并正常触发限流冷却
        \Illuminate\Support\Facades\Cache::forget(AiClient::COOLDOWN_KEY);
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fakeSequence()
            ->push(['error' => ['message' => "Unsupported value: 'frequency_penalty' does not support 0.15 with this model."]], 400)
            ->push(['error' => ['message' => 'Rate limit exceeded']], 429)
            ->push(['choices' => [['message' => ['content' => '{"ok":true}']]]], 200);
        try {
            (new AiClient)->json('rules', ['k' => 2], stage: 'generation');
            $this->fail('Expected 429 RequestException after bounded retry');
        } catch (\Illuminate\Http\Client\RequestException $e) {
            $this->assertSame(429, $e->response->status());
        }
        Http::assertSentCount(2);
        $this->assertTrue(\Illuminate\Support\Facades\Cache::has(AiClient::COOLDOWN_KEY));
        \Illuminate\Support\Facades\Cache::forget(AiClient::COOLDOWN_KEY);

        // 3. 参数 400 去掉 sampling 后重发若仍返回参数 400，不得再次循环重发（封顶 2 次）
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fakeSequence()
            ->push(['error' => ['message' => "Unsupported parameter: 'temperature' is not supported."]], 400)
            ->push(['error' => ['message' => "Unsupported parameter: 'temperature' is still rejected."]], 400);
        try {
            (new AiClient)->json('rules', ['k' => 3], stage: 'revision');
            $this->fail('Expected 400 RequestException after bounded single replay');
        } catch (\Illuminate\Http\Client\RequestException $e) {
            $this->assertSame(400, $e->response->status());
        }
        Http::assertSentCount(2);
    }

    public function test_response_format_and_cache_key_are_limited_to_supported_endpoints(): void
    {
        Http::fake();
        foreach (['https://api.openai.com/v1/responses', 'https://gateway.test/v1/chat/completions', 'https://gateway.test/v1/messages'] as $url) {
            $gateway = new GatewayRequest($url, 'test', 'route');
            $gateway->send($gateway->http(60, 10), 'system', 'data', ['temperature' => 0.4, 'frequency_penalty' => 0.1], 500, cacheKey: 'stable');
            $this->assertSame(! str_contains($url, '/v1/messages'), $gateway->lastRequestMeta['cache_key_sent']);
            $this->assertSame(strlen('system'), $gateway->lastRequestMeta['system_bytes']);
            $this->assertSame(strlen('data'), $gateway->lastRequestMeta['user_bytes']);
            $this->assertGreaterThan(strlen('systemdata'), $gateway->lastRequestMeta['payload_bytes']);
        }
        [$responses, $chat, $messages] = Http::recorded()->map(fn ($pair) => $pair[0]->data())->all();
        $this->assertSame('stable', $responses['prompt_cache_key']);
        $this->assertSame('json_object', $responses['text']['format']['type']);
        $this->assertSame(500, $responses['max_output_tokens']);
        $this->assertArrayNotHasKey('frequency_penalty', $responses);
        $this->assertSame('stable', $chat['prompt_cache_key']);
        $this->assertSame(0.1, $chat['frequency_penalty']);
        $this->assertSame($responses['input'], $chat['messages']);
        $this->assertSame('ephemeral', $messages['system'][0]['cache_control']['type']);
        $this->assertArrayNotHasKey('response_format', $messages);
        $this->assertArrayNotHasKey('prompt_cache_key', $messages);
        $this->assertArrayNotHasKey('frequency_penalty', $messages);
    }

    public function test_rejected_prompt_cache_key_is_stripped_cleanly_on_single_replay(): void
    {
        Http::fakeSequence()
            ->push(['error' => ['message' => "Extra inputs are not permitted: 'prompt_cache_key'."]], 400)
            ->push(['choices' => [['message' => ['content' => '{"ok":true}']]]], 200);

        $gateway = new GatewayRequest('https://gateway.test/v1/chat/completions', 'test', 'route');
        $res = $gateway->send($gateway->http(60, 10), 'system', 'data', ['temperature' => 0.3], 500, cacheKey: 'stable');

        $this->assertSame(200, $res->status());
        Http::assertSentCount(2);
        $this->assertSame('stable', Http::recorded()[0][0]->data()['prompt_cache_key']);
        $this->assertArrayNotHasKey('prompt_cache_key', Http::recorded()[1][0]->data());
        $this->assertSame(0.3, Http::recorded()[1][0]->data()['temperature']);
    }

    public function test_streamed_usage_and_text_are_collected_without_leaking_between_calls(): void
    {
        Http::fakeSequence()->push(<<<'SSE'
data: {"choices":[{"delta":{"content":"First"}}]}
data: {"choices":[{"delta":{"content":" part"}}]}
data: {"usage":{"prompt_tokens":123,"prompt_tokens_details":{"cached_tokens":100},"completion_tokens":2}}
data: [DONE]
SSE)->push(['output' => [['content' => [['type' => 'output_text', 'text' => 'A'], ['text' => 'B']]]]]);
        $ai = new AiClient;
        $this->assertSame('First part', $ai->read(Http::get('https://gateway.test'), 'openai-chat'));
        $this->assertSame(100, $ai->lastUsage['cached_tokens']);
        $this->assertSame('AB', $ai->read(Http::get('https://gateway.test'), 'openai-responses'));
        $this->assertNull($ai->lastUsage);
    }
}
