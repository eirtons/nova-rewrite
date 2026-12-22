<?php

namespace Inova\NovaRewrite\Tests;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Inova\NovaRewrite\Gates\GateResult;
use Inova\NovaRewrite\Gates\PublishGate;
use Inova\NovaRewrite\Pipeline\AiClient;
use Inova\NovaRewrite\Pipeline\ArticleRenderer;
use Inova\NovaRewrite\Pipeline\HtmlAssembler;
use Inova\NovaRewrite\Support\UrlNormalizer;
use RuntimeException;

class V11EnhancementsTest extends TestCase
{
    public function test_url_normalizer_strips_tracking_params_and_sorts_query(): void
    {
        $a = UrlNormalizer::normalize('HTTPS://Example.COM:443//news/item?b=2&utm_source=x&msclkid=9&a=1#frag');
        $b = UrlNormalizer::normalize('https://example.com/news/item/?a=1&b=2&fbclid=z');

        $this->assertSame('https://example.com/news/item/?a=1&b=2', $a);
        $this->assertSame($a, $b);
        $this->assertSame(UrlNormalizer::hash($a), UrlNormalizer::hash($b));
    }

    public function test_article_renderer_injects_unique_h2_ids_and_wraps_tables(): void
    {
        $res = app(ArticleRenderer::class)->render(
            '<h2>Overview</h2><p>A</p><h2>Overview</h2><table><tr><td>1</td></tr></table>'
        );

        $this->assertSame('overview', $res['toc'][0]['id']);
        $this->assertSame('overview-2', $res['toc'][1]['id']);
        $this->assertStringContainsString('<h2 id="overview">Overview</h2>', $res['html']);
        $this->assertStringContainsString('<h2 id="overview-2">Overview</h2>', $res['html']);
        $this->assertStringContainsString('<div class="tablewrap"><table>', $res['html']);
        $this->assertSame(1, substr_count($res['html'], 'tablewrap'));
    }

    public function test_title_pattern_detection_incomplete_title_metadata_and_background(): void
    {
        $recent = [
            'Grid Plans: North Corridor',
            'Battery Plans: West Hub',
            'Charging Plans: East Zone',
            'Policy Plans: South Line',
            'Transit Plans: Central Park',
        ];
        $patterns = PublishGate::overusedTitlePatterns($recent);
        $this->assertContains('colon', $patterns);
        $this->assertContains('verb:plans', $patterns);
        $this->assertSame('colon', PublishGate::matchesTitlePattern('Costs: New Update', $patterns));
        $this->assertTrue(PublishGate::incompleteTitle('Operators announce upgrade to the'));
        $this->assertFalse(PublishGate::incompleteTitle('Operators upgrade twelve highway stations'));

        $issues = app(PublishGate::class)->metadataIssues('Too short', 'Short', $recent, $patterns);
        $this->assertNotEmpty($issues);

        $this->assertTrue(PublishGate::isLightweightStyleOnly(new GateResult('needs_revision', [
            ['rule' => 'ai_cliche', 'severity' => 'revise', 'message' => 'x'],
        ])));
        $this->assertFalse(PublishGate::isLightweightStyleOnly(new GateResult('needs_revision', [
            ['rule' => 'number_check', 'severity' => 'revise', 'message' => 'x'],
        ])));

        $cleanBg = PublishGate::cleanBackground([
            'key' => 'placeholder',
            'agency' => 'EPA',
            'empty' => 'n/a',
        ]);
        $this->assertSame(['agency' => 'EPA'], $cleanBg);
    }

    public function test_html_assembler_forces_noopener_and_matches_paired_quotes(): void
    {
        $html = app(HtmlAssembler::class)->clean(
            '<p><a href=\'https://ok.test/a\'>OK</a> and <a href="https://bad.test/b">Bad</a></p>',
            ['https://ok.test/a']
        );

        $this->assertStringContainsString('href="https://ok.test/a"', $html);
        $this->assertStringContainsString('rel="noopener"', $html);
        $this->assertStringNotContainsString('bad.test', $html);
        $this->assertStringContainsString('Bad', $html);
    }

    public function test_ai_client_detects_structured_refusal(): void
    {
        config()->set('nova-rewrite.gateway.api_key', 'test-key');
        config()->set('nova-rewrite.gateway.retry_times', 0);

        Http::fake([
            '*' => Http::response([
                'choices' => [[
                    'message' => ['refusal' => 'Cannot fulfill this request.'],
                ]],
            ]),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('结构化拒答');
        app(AiClient::class)->json('sys', ['a' => 1], 500, null, 'metadata');
    }

    public function test_ai_client_cools_down_on_5xx(): void
    {
        config()->set('nova-rewrite.gateway.api_key', 'test-key');
        config()->set('nova-rewrite.gateway.retry_times', 0);
        Cache::forget(AiClient::TRANSPORT_COOLDOWN_KEY);

        Http::fake(['*' => Http::response([], 503)]);
        try {
            app(AiClient::class)->json('sys', ['a' => 1], 500, null, 'metadata');
        } catch (\Throwable) {
            // expected
        }
        $this->assertTrue(Cache::has(AiClient::TRANSPORT_COOLDOWN_KEY));
    }
}
