<?php

namespace Inova\NovaRewrite\Tests\Collect;

use Inova\NovaRewrite\Collect\FeedReader;
use Inova\NovaRewrite\Collect\Fetch;
use Inova\NovaRewrite\Collect\PageText;
use Inova\NovaRewrite\Tests\TestCase;
use RuntimeException;

class CollectUtilitiesTest extends TestCase
{
    public function test_fetch_resolves_strips_utm_uses_dynamic_ua_and_blocks_disallowed_urls(): void
    {
        config()->set('app.url', 'https://demo.example.com');

        $this->assertSame('NovaRewrite/1.0 (+https://demo.example.com)', Fetch::userAgent());
        $this->assertSame(
            'https://news.example.org/story?id=42',
            Fetch::resolve('https://news.example.org/list', '/story?id=42&utm_source=rss&fbclid=abc#top')
        );
        $this->assertSame('news.example.org', Fetch::validate('https://news.example.org/a', ['news.example.org']));

        $this->expectException(RuntimeException::class);
        Fetch::validate('http://127.0.0.1/admin', ['127.0.0.1']);
    }

    public function test_feed_reader_parses_rss_and_atom_with_unescaped_ampersand(): void
    {
        $rss = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0"><channel><item>
  <guid>g1</guid>
  <title>Alpha & Beta Launch</title>
  <link>https://example.org/alpha</link>
  <description><![CDATA[<p>Quick summary here.</p>]]></description>
  <pubDate>Mon, 21 Dec 2026 10:00:00 GMT</pubDate>
</item></channel></rss>
XML;

        $items = app(FeedReader::class)->parse($rss);
        $this->assertCount(1, $items);
        $this->assertSame('Alpha & Beta Launch', $items[0]['title']);
        $this->assertSame('Quick summary here.', $items[0]['summary']);

        $atom = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<feed xmlns="http://www.w3.org/2005/Atom">
  <entry>
    <id>tag:1</id>
    <title>Atom Headline</title>
    <link rel="alternate" href="https://example.org/atom"/>
    <summary>Atom summary text</summary>
    <published>2026-12-21T12:00:00Z</published>
  </entry>
</feed>
XML;
        $atomItems = app(FeedReader::class)->parse($atom);
        $this->assertCount(1, $atomItems);
        $this->assertSame('https://example.org/atom', $atomItems[0]['url']);
    }

    public function test_page_text_extracts_article_and_filters_junk(): void
    {
        $html = <<<'HTML'
<html><head><title>Ignored | Site</title></head><body>
  <nav><p>Navigation link text should never appear inside extracted content output.</p></nav>
  <article>
    <h1>Electric Grid Upgrade Announced</h1>
    <p>Regional operators confirmed a major substation expansion serving commuter corridors across three northern counties this winter season.</p>
    <p>Engineers installed high-capacity transformers and digital protection relays designed to stabilize evening demand spikes across residential neighborhoods.</p>
    <div class="newsletter"><p>Subscribe to our weekly newsletter for exclusive updates and member deals.</p></div>
  </article>
  <footer><p>Copyright notice text that must not enter the article body.</p></footer>
</body></html>
HTML;

        $parsed = app(PageText::class)->parse($html, 20);
        $this->assertSame('Electric Grid Upgrade Announced', $parsed['title']);
        $this->assertNotNull($parsed['text']);
        $this->assertStringContainsString('substation expansion', $parsed['text']);
        $this->assertStringNotContainsString('Navigation link text', $parsed['text']);
        $this->assertStringNotContainsString('newsletter', $parsed['text']);
        $this->assertStringNotContainsString('Copyright notice', $parsed['text']);
    }

    public function test_fetch_get_batch_handles_empty_input_and_unreachable_urls_gracefully(): void
    {
        $this->assertSame([], Fetch::getBatch([]));
        $this->assertSame([], Fetch::getBatch(['', '']));

        $res = Fetch::getBatch(['http://127.0.0.1:1/unreachable'], [
            'concurrency' => 2,
            'timeout' => 2,
            'connect_timeout' => 1,
        ]);
        $this->assertArrayHasKey('http://127.0.0.1:1/unreachable', $res);
        $this->assertFalse($res['http://127.0.0.1:1/unreachable']['ok']);
        $this->assertSame('', $res['http://127.0.0.1:1/unreachable']['body']);
        $this->assertNotSame('', $res['http://127.0.0.1:1/unreachable']['error']);
    }

    public function test_fetch_get_with_retry_returns_structured_failure_for_unreachable_url(): void
    {
        $res = Fetch::getWithRetry('http://127.0.0.1:1/rss.xml', [
            'max_retries' => 1,
            'timeout' => 2,
            'connect_timeout' => 1,
            'retry_sleep' => false,
        ]);

        $this->assertFalse($res['ok']);
        $this->assertSame(0, $res['status']);
        $this->assertSame('', $res['body']);
        $this->assertNotSame('', $res['error']);
        $this->assertArrayHasKey('unreachable', $res);
    }
}
