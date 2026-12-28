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
        $a = GatewayRequest::metrics(PromptBlocks::writerPrefix(), 'revise', 100, 60, [['code' => 'number_check'], 'private']);
        $b = GatewayRequest::metrics(PromptBlocks::writerPrefix(true), 'revision', null, null);
        $this->assertSame($a['prefix_hash'], $b['prefix_hash']);
        $this->assertNotSame($a['prompt_version'], $b['prompt_version']);
        $this->assertSame(40, $a['uncached_tokens']);
        $this->assertNull($b['uncached_tokens']);
        $this->assertSame('revision', $a['phase']);
        $this->assertSame(['number_check'], $a['issue_codes']);
    }

    public function test_response_format_and_cache_key_are_limited_to_supported_endpoints(): void
    {
        Http::fake();
        foreach (['https://api.openai.com/v1/responses', 'https://gateway.test/v1/chat/completions', 'https://gateway.test/v1/messages'] as $url) {
            $gateway = new GatewayRequest($url, 'test', 'route');
            $gateway->send($gateway->http(60, 10), 'system', 'data', ['temperature' => 0.4, 'frequency_penalty' => 0.1], 500, cacheKey: 'stable');
        }
        [$responses, $chat, $messages] = Http::recorded()->map(fn ($pair) => $pair[0]->data())->all();
        $this->assertSame('stable', $responses['prompt_cache_key']);
        $this->assertSame('json_object', $responses['text']['format']['type']);
        $this->assertSame(500, $responses['max_output_tokens']);
        $this->assertArrayNotHasKey('frequency_penalty', $responses);
        $this->assertArrayNotHasKey('prompt_cache_key', $chat);
        $this->assertSame(0.1, $chat['frequency_penalty']);
        $this->assertSame($responses['input'], $chat['messages']);
        $this->assertSame('ephemeral', $messages['system'][0]['cache_control']['type']);
        $this->assertArrayNotHasKey('response_format', $messages);
        $this->assertArrayNotHasKey('frequency_penalty', $messages);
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
