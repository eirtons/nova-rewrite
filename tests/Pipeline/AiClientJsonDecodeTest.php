<?php

namespace Inova\NovaRewrite\Tests\Pipeline;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Inova\NovaRewrite\Pipeline\AiClient;
use Inova\NovaRewrite\Tests\TestCase;
use RuntimeException;

class AiClientJsonDecodeTest extends TestCase
{
    public function test_decodes_multiline_pretty_json_with_unescaped_html_newlines_and_tabs(): void
    {
        $raw = "{\n  \"title\": \"Grid Operators Cut Evening Tariffs\",\n  \"body_html\": \"<p>First line.</p>\n\t<p>Second line with 'quote' and \\'escaped apostrophe\\'.</p>\",\n  \"tags\": [\"energy\",],\n}";

        $decoded = AiClient::decodeJsonObject($raw);

        $this->assertSame('Grid Operators Cut Evening Tariffs', $decoded['title']);
        $this->assertSame("<p>First line.</p>\n\t<p>Second line with 'quote' and 'escaped apostrophe'.</p>", $decoded['body_html']);
        $this->assertSame(['energy'], $decoded['tags']);
    }

    public function test_preserves_trailing_comma_patterns_inside_valid_strings_and_strips_prose_around_braces(): void
    {
        $raw = "\xEF\xBB\xBFNote: the config {ignored} stays unchanged.\n```json\n{\"note\": \"Keep {, } intact\", \"items\": [1, 2, ]}\n```\nDone {trailing}.";

        $decoded = AiClient::decodeJsonObject($raw);

        $this->assertSame('Keep {, } intact', $decoded['note']);
        $this->assertSame([1, 2], $decoded['items']);
    }

    public function test_does_not_guess_or_truncate_broken_json_and_diagnoses_safely(): void
    {
        $broken = "{\"title\": \"Unclosed\", \"body\": \"<p>Hello";
        $diag = AiClient::diagnoseJsonFailure($broken);

        $this->assertSame(strlen($broken), $diag['response_bytes']);
        $this->assertTrue($diag['has_open_brace']);
        $this->assertFalse($diag['has_close_brace']);
        $this->assertTrue($diag['starts_with_brace']);
        $this->assertFalse($diag['ends_with_brace']);
        $this->assertFalse($diag['had_code_fence']);

        $this->expectException(RuntimeException::class);
        AiClient::decodeJsonObject($broken);
    }

    public function test_ai_client_logs_safe_json_diagnostics_without_raw_text_and_never_swallows_refusals(): void
    {
        config([
            'nova-rewrite.gateway.api_key' => 'secret-gateway-key',
            'nova-rewrite.gateway.url' => 'https://gateway.test/v1/chat/completions',
            'nova-rewrite.gateway.retry_times' => 0,
        ]);

        Log::spy();
        Http::fakeSequence()
            ->push(['choices' => [['message' => ['content' => '{"title": "Broken", "body": unquoted value}']]]], 200)
            ->push(['choices' => [['message' => ['content' => "I'm sorry, I cannot assist with rewriting this article."]]]], 200);

        $client = new AiClient;
        try {
            $client->json('system', ['prompt' => 'sensitive source text'], stage: 'revision');
            $this->fail('Expected RuntimeException on malformed JSON');
        } catch (RuntimeException) {
        }

        Log::shouldHaveReceived('log')->withArgs(function (string $level, string $event, array $ctx): bool {
            if ($level !== 'warning' || $event !== 'nova_rewrite.ai_call' || ($ctx['failure'] ?? null) !== 'invalid_json') {
                return false;
            }
            $serialized = json_encode($ctx);

            return isset($ctx['json_error']['json_error_code'], $ctx['json_error']['response_bytes'])
                && $ctx['json_error']['starts_with_brace'] === true
                && $ctx['json_error']['ends_with_brace'] === true
                && ! str_contains((string) $serialized, 'unquoted value')
                && ! str_contains((string) $serialized, 'sensitive source text')
                && ! str_contains((string) $serialized, 'secret-gateway-key');
        });

        try {
            $client->json('system', ['prompt' => 'test'], stage: 'generation');
            $this->fail('Expected RuntimeException on refusal');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('拒答', $e->getMessage());
        }
    }
}
