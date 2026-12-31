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

    public function test_batch_rate_limit_applies_to_single_fetch_by_domain(): void
    {
        Fetch::recordRateLimit('https://www.test.example/rss', '1200');
        $this->assertTrue(Fetch::coolingDown('https://test.example/page'));
        $this->assertFalse(Fetch::coolingDown('https://other.example/page'));
        $this->travel(1201)->seconds();
        $this->assertFalse(Fetch::coolingDown('https://test.example/page'));
    }

    public function test_existing_document_uses_same_title_and_word_budget_as_raw_html(): void
    {
        $html = '<h1>Heading</h1><article class="newsletter"><div class="blueconic-article__wrapper">'
            .'<p>Sign up for a magazine.</p></div><p>One two three four five six seven eight.</p></article>';
        $dom = new \DOMDocument;
        $dom->loadHTML($html);
        $reader = app(PageText::class);
        $result = $reader->parseDocument($dom, 4, 5);
        $this->assertSame(['text' => 'One two three four five', 'title' => 'Heading'], $result);
        $this->assertSame($result, $reader->parse($html, 4, 5));
    }

    public function test_raw_entries_keep_future_date_and_full_url_without_changing_normalized_feed(): void
    {
        $url = 'https://example.org/'.str_repeat('a', 700);
        $date = now()->addDay()->toRfc2822String();
        $xml = "<rss><channel><item><title>Example</title><link>{$url}</link><pubDate>{$date}</pubDate></item></channel></rss>";
        $reader = app(FeedReader::class);
        $raw = iterator_to_array($reader->rawEntries($xml))[0];
        $this->assertSame($url, $raw['url']);
        $this->assertTrue($raw['date']->isFuture());
        $item = $reader->parse($xml)[0];
        $this->assertSame(690, strlen($item['url']));
        $this->assertFalse($item['date']->isFuture());

        $xml = '<rss xmlns:content="http://purl.org/rss/1.0/modules/content/"><channel>'
            .'<item><title>A</title><link>https://example.org/a</link><description>Same</description></item>'
            .'<item><description>Same</description><content:encoded>Same</content:encoded></item></channel></rss>';
        $this->assertSame(['', 'Same'], array_column(iterator_to_array($reader->rawEntries($xml)), 'content'));
        $this->assertSame('Same', $reader->parse($xml)[0]['content']);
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

    public function test_fetch_get_with_retry_marks_404_and_410_unreachable_but_not_curl_timeout(): void
    {
        $serverCode = <<<'PHP'
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if (! $server) { exit(1); }
echo stream_socket_get_name($server, false)."\n";
fflush(STDOUT);
while ($conn = @stream_socket_accept($server, 10)) {
    $req = (string) fread($conn, 4096);
    if (str_contains($req, ' /429 ')) {
        fwrite($conn, "HTTP/1.1 429 Too Many Requests\r\nRetry-After: 1200\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
        fclose($conn);
    } elseif (str_contains($req, ' /404 ')) {
        fwrite($conn, "HTTP/1.1 404 Not Found\r\nContent-Length: 9\r\nConnection: close\r\n\r\nnot found");
        fclose($conn);
    } elseif (str_contains($req, ' /410 ')) {
        fwrite($conn, "HTTP/1.1 410 Gone\r\nContent-Length: 4\r\nConnection: close\r\n\r\ngone");
        fclose($conn);
    } elseif (str_contains($req, ' /timeout ')) {
        usleep(1_500_000);
        @fclose($conn);
    } else {
        fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\nok");
        fclose($conn);
    }
}
PHP;

        $cmd = escapeshellarg(PHP_BINARY).' -r '.escapeshellarg($serverCode);
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($proc);

        try {
            fclose($pipes[0]);
            $addr = trim((string) fgets($pipes[1]));
            $this->assertNotSame('', $addr);

            // 明确终态 404 / 410 标记 unreachable=true
            $res404 = Fetch::getWithRetry("http://{$addr}/404", [
                'max_retries' => 1,
                'timeout' => 2,
                'connect_timeout' => 1,
                'retry_sleep' => false,
            ]);
            $this->assertFalse($res404['ok']);
            $this->assertSame(404, $res404['status']);
            $this->assertTrue($res404['unreachable']);

            $res410 = Fetch::getWithRetry("http://{$addr}/410", [
                'max_retries' => 1,
                'timeout' => 2,
                'connect_timeout' => 1,
                'retry_sleep' => false,
            ]);
            $this->assertFalse($res410['ok']);
            $this->assertSame(410, $res410['status']);
            $this->assertTrue($res410['unreachable']);

            $limited = "http://{$addr}/429";
            $other = "http://{$addr}/ok";
            $batch = Fetch::getBatch([$limited, $other], ['concurrency' => 1]);
            $this->assertSame(429, $batch[$limited]['status']);
            $this->assertSame(429, $batch[$other]['status']);
            $this->travel(1000)->seconds();
            $this->assertSame(429, Fetch::getWithRetry($other)['status']);
            $this->travel(201)->seconds();
            $this->assertSame(429, Fetch::getWithRetry($limited)['status']);
            $this->assertTrue(Fetch::coolingDown($other));
            $this->travel(1201)->seconds();
            $this->assertTrue(Fetch::getWithRetry($other)['ok']);

            // 瞬时超时（cURL error 28）不得标记 unreachable=true
            $resTimeout = Fetch::getWithRetry("http://{$addr}/timeout", [
                'max_retries' => 1,
                'timeout' => 1,
                'connect_timeout' => 1,
                'retry_sleep' => false,
            ]);
            $this->assertFalse($resTimeout['ok']);
            $this->assertSame(0, $resTimeout['status']);
            $this->assertStringContainsString('[28]', $resTimeout['error']);
            $this->assertFalse($resTimeout['unreachable']);
        } finally {
            foreach ([1, 2] as $idx) {
                if (isset($pipes[$idx]) && is_resource($pipes[$idx])) {
                    fclose($pipes[$idx]);
                }
            }
            proc_terminate($proc);
            proc_close($proc);
        }
    }

    public function test_feed_reader_preserves_rss_and_atom_byline(): void
    {
        $reader = new FeedReader;
        $item = '<title>Test</title><link>https://example.org</link>';
        $xml = '<rss xmlns:dc="http://purl.org/dc/elements/1.1/"><channel><item>'.$item.'<dc:creator>Alex &amp; Lee</dc:creator></item><item>'.$item.'<author>Pat</author></item></channel></rss>';
        $this->assertSame(['Alex & Lee', 'Pat'], array_column($reader->parse($xml), 'byline'));
        $atom = '<feed xmlns="http://www.w3.org/2005/Atom"><entry><title>Test</title><link href="https://example.org"/><author><name>Alex</name></author></entry></feed>';
        $this->assertSame('Alex', $reader->parse($atom)[0]['byline']);
    }
}
