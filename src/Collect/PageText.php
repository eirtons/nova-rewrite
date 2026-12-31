<?php

namespace Inova\NovaRewrite\Collect;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Inova\NovaRewrite\Pipeline\HtmlAssembler;

/**
 * 通用 HTML 正文提取器：自动剥离导航、页脚、脚本与推广块，保留表格上下文并按词数截断。
 */
class PageText
{
    public const MIN_WORDS = 150;

    public const MAX_WORDS = 2500;

    /** @return array{text: ?string, title: string} */
    public function parse(string $html, int $minWords = self::MIN_WORDS, int $maxWords = self::MAX_WORDS): array
    {
        $dom = new DOMDocument;
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET);
        libxml_clear_errors();

        return $this->parseDocument($dom, $minWords, $maxWords);
    }

    /**
     * 复用宿主已经加载的 DOM。提取会移除导航并转写表格，请先完成其他读取。
     *
     * @return array{text: ?string, title: string}
     */
    public function parseDocument(DOMDocument $dom, int $minWords = self::MIN_WORDS, int $maxWords = self::MAX_WORDS): array
    {
        $xpath = new DOMXPath($dom);

        $title = trim((string) preg_replace('/\s+/u', ' ', (string) $xpath->evaluate('string(//h1)')))
            ?: trim((string) preg_replace('/\s*[|\-–—]\s*[^|\-–—]+$/u', '', trim((string) $xpath->evaluate('string(//title)'))));

        foreach ($xpath->query('//script|//style|//noscript|//nav[not(.//main or .//article)]|//footer[not(.//main or .//article)]') ?: [] as $junk) {
            $junk->parentNode?->removeChild($junk);
        }

        $text = $this->extract($xpath, $dom, $minWords);
        $words = preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return [
            'text' => count($words) >= $minWords ? $this->truncate($text, $maxWords) : null,
            'title' => $title,
        ];
    }

    public function truncate(string $text, int $max): string
    {
        $out = [];
        $count = 0;
        foreach (explode("\n", $text) as $line) {
            $n = str_word_count($line);
            if ($count + $n > $max) {
                if ($out === []) {
                    $words = preg_split('/\s+/u', trim($line), -1, PREG_SPLIT_NO_EMPTY) ?: [];
                    $out[] = implode(' ', array_slice($words, 0, $max));
                }
                break;
            }
            $out[] = $line;
            $count += $n;
        }

        return implode("\n", $out);
    }

    private function extract(DOMXPath $xpath, DOMDocument $dom, int $minWords): string
    {
        $scope = $dom->documentElement;
        $best = 0;
        $candidates = $xpath->query('//article|//main|//div[contains(@class,"content") or contains(@class,"post") or contains(@class,"entry") or contains(@class,"article")]');
        foreach ($candidates ?: [] as $candidate) {
            $words = 0;
            foreach ($xpath->query('.//p', $candidate) ?: [] as $p) {
                $words += str_word_count($p->textContent);
            }
            if ($words > $best) {
                $best = $words;
                $scope = $candidate;
            }
        }

        $total = 0;
        foreach ($xpath->query('//p') ?: [] as $p) {
            $total += str_word_count($p->textContent);
        }
        if ($best < max($minWords, $total * 0.5)) {
            $scope = $xpath->query('//body')->item(0) ?? $dom->documentElement;
        }

        // 将表格转成可读行，保留数据上下文
        foreach (iterator_to_array($xpath->query('.//table', $scope) ?: []) as $table) {
            $rows = [];
            foreach ($xpath->query('.//tr', $table) ?: [] as $tr) {
                $cells = [];
                foreach ($xpath->query('./td|./th', $tr) ?: [] as $cell) {
                    $val = trim((string) preg_replace('/\s+/u', ' ', (string) $cell->textContent));
                    if ($val !== '') {
                        $cells[] = $val;
                    }
                }
                if ($cells !== []) {
                    $rows[] = implode(' | ', $cells);
                }
            }
            if ($rows !== []) {
                $pNode = $dom->createElement('p', htmlspecialchars(implode("\n", $rows), ENT_XML1));
                $table->parentNode?->replaceChild($pNode, $table);
            }
        }

        $paragraphs = [];
        $scopeWords = str_word_count((string) $scope->textContent);
        foreach ($xpath->query('.//p|.//h2|.//h3|.//li', $scope) ?: [] as $node) {
            $text = trim((string) preg_replace('/\s+/u', ' ', (string) $node->textContent));
            if (str_word_count($text) >= 5 && ! $this->isPromo($node, $text, $scope, $scopeWords)) {
                $paragraphs[] = $text;
            }
        }

        return implode("\n", array_unique($paragraphs));
    }

    private function isPromo(DOMNode $node, string $text, DOMNode $scope, int $scopeWords): bool
    {
        if (preg_match('/^The post .+ appeared first on .+$/u', $text) === 1) {
            return true;
        }
        if ($node->nodeName !== 'p' && preg_match('/^(Read more|Related( articles| posts| stories)?|More from|Shop now)\b/iu', $text) === 1) {
            return true;
        }

        for ($el = $node; $el instanceof DOMElement && ! $el->isSameNode($scope); $el = $el->parentNode) {
            $marker = $el->getAttribute('class').' '.$el->getAttribute('aria-label').' '.$el->getAttribute('id');
            if (preg_match('/(?:^|[\s_-])(?:newsletter|subscribe|subscription|signup|cta|preferred-sources?|promo|advert|blueconic|sidebar|comment|related)(?:[\s_-]|$)/i', $marker) === 1
                && str_word_count((string) $el->textContent) < $scopeWords / 2) {
                return true;
            }
        }

        return false;
    }

    /** 从 HTML 的 og:image / twitter:image / link[rel=image_src] 提取高清封面图候选 */
    public static function extractCoverImage(string $html, string $baseUrl = ''): ?string
    {
        if (trim($html) === '') {
            return null;
        }

        $dom = new DOMDocument;
        $prev = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $xpath = new DOMXPath($dom);

        $queries = [
            ['//meta[@property="og:image:secure_url"]/@content', true],
            ['//meta[@property="og:image"]/@content', true],
            ['//meta[@name="og:image"]/@content', true],
            ['//meta[@name="twitter:image"]/@content', true],
            ['//meta[@property="twitter:image"]/@content', true],
            ['//meta[@name="twitter:image:src"]/@content', true],
            ['//link[@rel="image_src"]/@href', true],
        ];

        foreach ($queries as [$query]) {
            $nodes = $xpath->query($query);
            if (! $nodes || $nodes->length === 0) {
                continue;
            }
            $raw = trim(html_entity_decode((string) $nodes->item(0)?->nodeValue, ENT_QUOTES | ENT_HTML5));
            if ($raw === '' || str_starts_with($raw, 'data:')) {
                continue;
            }
            $resolved = $baseUrl !== '' && ! preg_match('#^https?://#i', $raw)
                ? (string) UriResolver::resolve(new Uri($baseUrl), new Uri($raw))
                : $raw;
            if (! HtmlAssembler::isInvalidImageUrl($resolved)) {
                return $resolved;
            }
        }

        return null;
    }

    /** 将懒加载 img（data-src / data-lazy-src / data-original）提升为真实 src，丢弃仅含 data: 占位符的图 */
    public static function promoteLazyImages(string $html): string
    {
        return (string) preg_replace_callback('/<img\b[^>]*>/i', static function (array $match): string {
            $tag = $match[0];
            foreach (['data-src', 'data-lazy-src', 'data-original'] as $attr) {
                if (preg_match('/\s'.$attr.'=(["\'])(?!data:)([^"\']+)\1/i', $tag, $lazy)) {
                    $candidate = trim($lazy[2]);
                    if (preg_match('/^(?:javascript|vbscript):/i', $candidate) === 1) {
                        continue;
                    }
                    $tag = (string) preg_replace('/\s(src|'.$attr.')=(["\'])[^"\']*\2/i', '', $tag);
                    $tag = '<img src="'.$candidate.'"'.substr($tag, 4);
                    break;
                }
            }
            $tag = (string) preg_replace('/\sdata-(lazy-)?srcset=(["\'])[^"\']*\2/i', '', $tag);

            return preg_match('/\ssrc=(["\'])(?!data:)[^"\']+\1/i', $tag) === 1 ? $tag : '';
        }, $html);
    }
}
