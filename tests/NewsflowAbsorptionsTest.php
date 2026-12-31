<?php

namespace Inova\NovaRewrite\Tests;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Inova\NovaRewrite\Collect\FeedReader;
use Inova\NovaRewrite\Collect\PageText;
use Inova\NovaRewrite\Collect\StockImageProcessor;
use Inova\NovaRewrite\Gates\GateResult;
use Inova\NovaRewrite\Gates\OriginalityGate;
use Inova\NovaRewrite\Gates\PublishGate;
use Inova\NovaRewrite\Gates\TextTools;
use Inova\NovaRewrite\Gates\TitleSimilarity;
use Inova\NovaRewrite\Pipeline\AiClient;
use Inova\NovaRewrite\Pipeline\HtmlAssembler;
use Inova\NovaRewrite\Rules\RuleSet;
use Inova\NovaRewrite\Rules\Wordlists;
use Inova\NovaRewrite\Support\UrlNormalizer;
use RuntimeException;

class NewsflowAbsorptionsTest extends TestCase
{
    private function cleanBody(): string
    {
        return '<p>Regional operators opened twelve upgraded charging bays in October with updated power meters and public billing signage.</p>'
            .'<h2>Corridor Capacity Changes</h2>'
            .'<p>Crews installed liquid-cooled dispensers at highway plazas serving commuter sedans and commercial delivery vans. Local officials published inspection logs showing stable load balancing during evening rush hours. Drivers paid through tap cards or mobile wallets without mandatory account registration. Maintenance teams staged spare connectors at depot hubs along the route.</p>'
            .'<p>Municipal planners coordinated parking lane markings, curb lighting, and snow-clearing clearance around every pedestal. Fleet managers tested overnight turnaround times using standard adapters before booking winter routes. Emergency shutoff switches sit beside each transformer cabinet with reflective labeling for rapid access.</p>'
            .'<h2>Grid Connection Timeline</h2>'
            .'<p>Utility engineers scheduled transformer upgrades across three substations before winter demand peaks arrive. Procurement filings list switchgear deliveries over the next two quarters while fiber telemetry links undergo final commissioning.</p>';
    }

    public function test_url_normalizer_preserves_dot_keys_decodes_entities_and_encodes_remote_urls(): void
    {
        $norm = UrlNormalizer::normalize('https://example.com/news/item?foo.bar=1&amp;utm_referrer=x&amp;spm=123&amp;igshid=abc');
        $this->assertSame('https://example.com/news/item/?foo.bar=1', $norm);

        $encoded = UrlNormalizer::encodeRemote('https://cdn.example.com/img/café photo%201.jpg');
        $this->assertSame('https://cdn.example.com/img/caf%C3%A9%20photo%201.jpg', $encoded);
        $this->assertNull(UrlNormalizer::encodeRemote('ftp://example.com/file.jpg'));
    }

    public function test_html_assembler_fixes_markdown_images_single_newline_paragraphs_noise_and_sentence_rescue(): void
    {
        $assembler = new HtmlAssembler;

        // 保护 ![alt](url) 不被转成 <a>
        $md = '![Chart](https://cdn.example.com/a.png) and [Link](https://example.com/ok)';
        $this->assertStringNotContainsString('<a href="https://cdn.example.com/a.png"', $assembler->clean($md));
        $this->assertStringContainsString('<a href="https://example.com/ok" rel="noopener">Link</a>', $assembler->clean($md));

        // 单换行紧贴 <h2> 也能包裹裸段落；嵌套 blockquote/aside 不被拆断
        $wrapped = HtmlAssembler::wrapBareParagraphs("<h2>Heading</h2>\nBare line right after heading.\n\n<p>Second.</p>");
        $this->assertStringContainsString('<p>Bare line right after heading.</p>', $wrapped);

        $nested = '<blockquote><p>Quote.</p></blockquote>'."\nMiddle text.\n\n".'<aside class="example"><p>A.</p><p>B.</p></aside>';
        $wrappedNested = HtmlAssembler::wrapBareParagraphs($nested);
        $this->assertStringContainsString('<blockquote><p>Quote.</p></blockquote>', $wrappedNested);
        $this->assertStringContainsString('<p>Middle text.</p>', $wrappedNested);
        $this->assertStringContainsString('<aside class="example"><p>A.</p><p>B.</p></aside>', $wrappedNested);

        // removeNoise & forRewrite
        $dirty = '<div class="newsletter"><p>Subscribe now</p></div><form><input name="x"></form><p class="prose" data-id="1" onclick="alert(1)">Clean article body text that is much longer than the promo banner block <img src="https://cdn.example.com/pixel.gif" alt="p"><img src="https://cdn.example.com/photo.jpg" alt="ok" class="hero" fetchpriority="high"></p>';
        $cleaned = HtmlAssembler::removeNoise($dirty);
        $this->assertStringNotContainsString('<form', $cleaned);
        $this->assertStringNotContainsString('Subscribe now', $cleaned);
        $this->assertStringNotContainsString('pixel.gif', $cleaned);
        $this->assertStringNotContainsString('onclick=', $cleaned);
        $this->assertStringNotContainsString('fetchpriority=', $cleaned);

        $forRewrite = HtmlAssembler::forRewrite($dirty);
        $this->assertStringNotContainsString('data-id=', $forRewrite);
        $this->assertStringNotContainsString('class="hero"', $forRewrite);
        $this->assertStringContainsString('src="https://cdn.example.com/photo.jpg"', $forRewrite);

        // restoreImages
        $restored = HtmlAssembler::restoreImages(
            '<p>A</p><img src="https://cdn.example.com/keep.jpg"><img src="https://cdn.example.com/miss.jpg">',
            '<p>One.</p><p>Two.</p><img src="https://cdn.example.com/keep.jpg">'
        );
        $this->assertSame(1, substr_count($restored, 'keep.jpg'));
        $this->assertSame(1, substr_count($restored, 'miss.jpg'));
        $this->assertStringContainsString('<figure><img src="https://cdn.example.com/miss.jpg"></figure>', $restored);

        // removeSentencesContaining（含内联标签闭合保护）
        $rescued = HtmlAssembler::removeSentencesContaining(
            '<p>First safe sentence. <em>Second bannedword line.</em> Third safe sentence.</p><h2>Bannedword Heading</h2>',
            'bannedword'
        );
        $this->assertStringContainsString('First safe sentence.', $rescued);
        $this->assertStringContainsString('Third safe sentence.', $rescued);
        $this->assertStringNotContainsString('bannedword', strtolower($rescued));
        $this->assertStringContainsString('<p>Second.</p>', $assembler->clean("<h2>H</h2>\n\n<p>Second.</p>"));
        $this->assertSame(
            '<blockquote><p>“Keep winter brakes inspected early.”</p></blockquote>',
            $assembler->clean('<blockquote><p>Jones said: “Keep winter brakes inspected early,”</p></blockquote>')
        );
    }

    public function test_unicode_words_title_jaccard_and_originality_inverted_index_with_quote_exemption(): void
    {
        $words = TextTools::words("Müller's café opened in José's district");
        $this->assertContains("müller's", $words);
        $this->assertContains('café', $words);
        $this->assertContains("josé's", $words);

        // 同词换序命中词级 Jaccard
        $match = TitleSimilarity::closest(
            'Regional Charging Stations Open Across Northern Corridor',
            ['Northern Corridor Across Open Regional Charging Stations'],
            72.0
        );
        $this->assertNotNull($match);

        // 4-gram 倒排返回具体重合短语
        $orig = new OriginalityGate;
        $detail = $orig->longestCommonWordRunDetail(
            ['one', 'two', 'three', 'four', 'five', 'six', 'seven'],
            ['zero', 'two', 'three', 'four', 'five', 'six', 'eight']
        );
        $this->assertSame(5, $detail['len']);
        $this->assertSame('two three four five six', $detail['phrase']);

        // 与源文匹配的双引号直接引语自动豁免
        $quote = 'The grid expansion remains ahead of schedule across all three northern counties this winter.';
        $check = $orig->check(
            'Fresh Headline About Corridor Buildout',
            '<p>Officials confirmed the update. "'.$quote.'" More stations arrive later.</p>',
            [['title' => 'Original', 'text' => 'Earlier note: "'.$quote.'" End note.']]
        );
        $this->assertSame(0.0, $check['metrics']['sources'][0]['shingle8']);
    }

    public function test_publish_gate_catches_new_rules_and_skips_quoted_first_person(): void
    {
        $this->assertSame('1.9.1', Wordlists::RULES_VERSION);
        $catalogIds = array_column(app(RuleSet::class)->catalog(), 'id');
        foreach (['foreign_script', 'placeholder', 'first_person', 'heading_hierarchy', 'unverified_100_percent', 'bland_title_suffix'] as $id) {
            $this->assertContains($id, $catalogIds);
        }

        // 引号内的第一人称不误报
        $quoted = app(PublishGate::class)->check([
            'title' => 'Engineers Publish Field Report On Bay Capacity',
            'body_html' => $this->cleanBody().'<p>The contractor wrote, "We tested every connector overnight during freezing conditions."</p>',
            'min_words' => 100,
        ]);
        $this->assertTrue($quoted->passed(), json_encode($quoted->issues));

        // 真实违规全部命中
        $bad = app(PublishGate::class)->check([
            'title' => 'Bad Draft With Multiple Violations',
            'body_html' => '<h3>Early Subhead</h3>'.$this->cleanBody()
                .'<p>We tested the charger and found NaN percent gain with 100% uptime and 中文泄露.</p>',
            'facts_text' => 'Twelve bays opened in October.',
            'min_words' => 100,
        ]);
        $rules = array_column($bad->issues, 'rule');
        $this->assertContains('heading_hierarchy', $rules);
        $this->assertContains('first_person', $rules);
        $this->assertContains('placeholder', $rules);
        $this->assertContains('unverified_100_percent', $rules);
        $this->assertContains('foreign_script', $rules);

        // 温和型 AI 常用词 >= 3 次触发
        $fillers = app(PublishGate::class)->check([
            'title' => 'Operators Plan Robust Station Expansion Next Quarter',
            'body_html' => $this->cleanBody().'<p>Furthermore, the robust plan will leverage existing lines.</p>',
            'min_words' => 100,
        ]);
        $this->assertContains('ai_cliche', array_column($fillers->issues, 'rule'));

        // 修订后孤立短重合（<=14词）降级为 warning，>=15词及缺料审计腔/元报道指代必阻断
        $mildPartition = PublishGate::partitionAfterRevision(new GateResult(
            'needs_revision',
            [['rule' => 'overlap', 'severity' => 'revise', 'message' => 'run=14']],
            ['sources' => [['shingle8' => 0.02, 'shingle5' => 0.08, 'common_run' => 14]]]
        ));
        $this->assertSame([], $mildPartition['blocking']);
        $this->assertCount(1, $mildPartition['warnings']);

        $hardPartition = PublishGate::partitionAfterRevision(new GateResult(
            'needs_revision',
            [
                ['rule' => 'overlap', 'severity' => 'revise', 'message' => 'run=15'],
                ['rule' => 'missing_info_meta', 'severity' => 'revise', 'message' => 'meta'],
                ['rule' => 'meta_outlet', 'severity' => 'revise', 'message' => 'outlet'],
            ],
            ['sources' => [['shingle8' => 0.02, 'shingle5' => 0.08, 'common_run' => 15]]]
        ));
        $this->assertCount(3, $hardPartition['blocking']);
        $this->assertSame([], $hardPartition['warnings']);
    }

    public function test_feed_reader_extracts_content_encoded_sorted_images_and_clamps_future_date(): void
    {
        $future = Carbon::now()->addDays(5)->toRfc7231String();
        $rss = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:media="http://search.yahoo.com/mrss/">
  <channel><item>
    <title>Power & Grid Update</title>
    <link>https://example.org/post</link>
    <description>Short summary</description>
    <content:encoded><![CDATA[<p>Full body text with &amp; entity.</p>]]></content:encoded>
    <media:thumbnail url="https://cdn.example.org/tiny.jpg" width="125"/>
    <media:content url="https://cdn.example.org/small.jpg" type="image/jpeg" width="600"/>
    <media:content url="https://cdn.example.org/large.jpg" type="image/jpeg" width="1280"/>
    <media:content url="https://cdn.example.org/icon.svg" type="image/svg+xml" width="2000"/>
    <pubDate>{$future}</pubDate>
  </item></channel>
</rss>
XML;

        $items = app(FeedReader::class)->parse($rss);
        $this->assertCount(1, $items);
        $this->assertStringContainsString('Full body text', $items[0]['content']);
        $this->assertSame([
            'https://cdn.example.org/large.jpg',
            'https://cdn.example.org/small.jpg',
            'https://cdn.example.org/tiny.jpg',
        ], $items[0]['images']);
        $this->assertTrue($items[0]['date']->lessThanOrEqualTo(Carbon::now()->addSecond()));
    }

    public function test_page_text_cover_image_and_lazy_image_promotion(): void
    {
        $html = '<html><head><meta property="og:image" content="/media/hero.jpg"></head><body></body></html>';
        $this->assertSame('https://example.org/media/hero.jpg', PageText::extractCoverImage($html, 'https://example.org/news/1'));

        $lazy = '<img src="data:image/gif;base64,R0lGOD" data-lazy-src="https://cdn.example.org/real.webp" data-srcset="x"><img src="data:image/png;base64,abc">';
        $promoted = PageText::promoteLazyImages($lazy);
        $this->assertSame('<img src="https://cdn.example.org/real.webp">', $promoted);
    }

    public function test_stock_image_processor_rejects_svg_and_expands_upgrade_urls(): void
    {
        $upgraded = StockImageProcessor::expandUpgradeUrls('https://blog.example.com/wp-content/uploads/hero-300x200.jpg');
        $this->assertSame([
            'https://blog.example.com/wp-content/uploads/hero.jpg',
            'https://blog.example.com/wp-content/uploads/hero-300x200.jpg',
        ], $upgraded);

        $queryUp = StockImageProcessor::expandUpgradeUrls('https://cdn.example.com/photo.jpg?w=300&h=200');
        $this->assertSame('https://cdn.example.com/photo.jpg?w=1280', $queryUp[0]);

        $signed = StockImageProcessor::expandUpgradeUrls('https://cdn.example.com/photo.jpg?w=300&sig=abc123');
        $this->assertSame(['https://cdn.example.com/photo.jpg?w=300&sig=abc123'], $signed);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('SVG');
        app(StockImageProcessor::class)->processBinary('<svg xmlns="http://www.w3.org/2000/svg"></svg>');
    }

    public function test_ai_client_supports_anthropic_usage_sse_and_helpers(): void
    {
        $this->assertSame('ok', AiClient::extractStringField(['  ', 'ok']));
        $this->assertSame('<p>One.</p>', AiClient::truncateAtParagraph('<p>One.</p><p>Two very long line.</p>', 14));

        config()->set('nova-rewrite.gateway.api_key', 'test-key');
        config()->set('nova-rewrite.gateway.url', 'https://api.example.com/v1/messages');
        config()->set('nova-rewrite.gateway.retry_times', 0);

        Http::fake([
            'api.example.com/v1/messages' => Http::sequence()
                ->push([
                    'content' => [['type' => 'text', 'text' => '{"title":"Hello"}']],
                    'usage' => ['input_tokens' => 10, 'cache_read_input_tokens' => 90, 'output_tokens' => 20],
                ])
                ->push(
                    "data: {\"type\":\"content_block_delta\",\"delta\":{\"text\":\"{\\\"title\\\":\"}}\n"
                    ."data: {\"type\":\"content_block_delta\",\"delta\":{\"text\":\"\\\"SSE\\\"}\"}}\n"
                    ."data: [DONE]\n",
                    200,
                    ['Content-Type' => 'text/event-stream']
                ),
        ]);

        $client = app(AiClient::class);
        $data = $client->json('static sys', ['k' => 'v'], 500, null, 'metadata');
        $this->assertSame(['title' => 'Hello'], $data);
        $this->assertSame(['input_tokens' => 100, 'cached_tokens' => 90, 'output_tokens' => 20], $client->lastUsage);

        // SSE 响应兜底
        $sse = $client->json('static sys', ['k' => 'v'], 500, null, 'metadata');
        $this->assertSame(['title' => 'SSE'], $sse);
    }

    public function test_extract_model_and_anti_homogenization_prompt_block(): void
    {
        $block = \Inova\NovaRewrite\Rules\PromptBlocks::antiHomogenizationBlock();
        $this->assertSame($block, \Inova\NovaRewrite\Rules\PromptBlocks::antiHomogenizationBlock());
        $this->assertStringContainsString('That distinction matters', $block);
        $this->assertStringContainsString('the reported details do not specify', $block);

        config()->set('nova-rewrite.gateway.api_key', 'test-key');
        config()->set('nova-rewrite.gateway.url', 'https://api.example.com/v1/chat/completions');
        config()->set('nova-rewrite.gateway.model', 'main-model');
        config()->set('nova-rewrite.gateway.extract_model', 'fast-extract');
        config()->set('nova-rewrite.gateway.retry_times', 0);

        Http::fake([
            'api.example.com/v1/chat/completions' => Http::response([
                'choices' => [['message' => ['content' => '{"ok":true}']]],
            ]),
        ]);

        $this->assertSame(['agency' => 'EPA'], PublishGate::cleanBackground([
            'agency' => '  EPA.  ',
            'key' => 'placeholder',
        ]));

        $this->assertNull(PublishGate::formulaicCloserIssue('<p>Body.</p><p>For readers, the timeline starts Friday.</p>', []));
        $this->assertNotNull(PublishGate::formulaicCloserIssue(
            '<p>Body.</p><p>For readers, the timeline starts Friday.</p>',
            ['<p>A.</p><p>For buyers, prices change next week.</p>', '<p>B.</p><p>For fans, tickets open Monday.</p>']
        ));

        // JSON 容错：尾逗号、非法控制字符、裸换行
        $this->assertSame(['a' => 1, 'b' => [2]], AiClient::decodeJsonObject("{\"a\":1,\"b\":[2,],}\x07"));
        $this->assertSame(['title' => "Line1\nLine2"], AiClient::decodeJsonObject("{\"title\":\"Line1\nLine2\"}"));

        app(AiClient::class)->json('sys', ['a' => 1], 300, null, 'extraction');
        Http::assertSent(fn ($req) => ($req->data()['model'] ?? null) === 'fast-extract');
    }

    public function test_html_assembler_preserves_code_tags_and_strips_dangerous_attributes(): void
    {
        $assembler = app(\Inova\NovaRewrite\Pipeline\HtmlAssembler::class);
        $html = '<p>Run <code class="language-php" onclick="alert(1)">artisan test</code> or press <kbd>Ctrl+C</kbd>.</p>'
            .'<pre data-x="1"><code>APP_ENV=local</code></pre>'
            .'<ul><li>Output: <samp>PASS</samp></li></ul>'
            .'<script>alert(1)</script>';

        $cleaned = $assembler->clean($html);
        $decoded = html_entity_decode($cleaned, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        $this->assertStringContainsString('<code>artisan test</code>', $decoded);
        $this->assertStringContainsString('<kbd>Ctrl+C</kbd>', $decoded);
        $this->assertStringContainsString('<pre><code>APP_ENV=local</code></pre>', $decoded);
        $this->assertStringContainsString('<samp>PASS</samp>', $decoded);
        $this->assertStringNotContainsString('<p></p><pre>', $cleaned);
        $this->assertStringNotContainsString('onclick', $cleaned);
        $this->assertStringNotContainsString('language-php', $cleaned);
        $this->assertStringNotContainsString('<script>', $cleaned);
    }
}
