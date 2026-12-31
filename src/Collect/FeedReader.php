<?php

namespace Inova\NovaRewrite\Collect;

use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Inova\NovaRewrite\Pipeline\HtmlAssembler;
use SimpleXMLElement;
use Throwable;

/**
 * 纯函数式 RSS / Atom 解析器（零业务 Model 依赖）：
 * - 去 BOM/控制字符，仅在 CDATA 之外修复未转义 & 与空布尔属性；
 * - 优先提取 content:encoded 正文；
 * - 按 media:content / enclosure（width 降序）→ 正文 <img> → media:thumbnail 排序候选图；
 * - 未来发布时间夹取到当前时刻，防错时区或排期条目污染时间线。
 */
class FeedReader
{
    /**
     * 解析 RSS 2.0 或 Atom XML 字符串，返回标准化条目列表。
     *
     * @return list<array{
     *   guid: ?string,
     *   byline: ?string,
     *   url: string,
     *   title: string,
     *   summary: string,
     *   content: string,
     *   images: list<string>,
     *   date: ?Carbon
     * }>
     */
    public function parse(string $body): array
    {
        $items = [];

        foreach ($this->rawEntries($body) as $item) {
            $url = trim((string) ($item['url'] ?? ''));
            $title = Str::limit(trim(html_entity_decode(strip_tags((string) ($item['title'] ?? '')), ENT_QUOTES | ENT_HTML5)), 480, '');
            if ($url === '' || $title === '') {
                continue;
            }

            $items[] = [
                'guid' => $item['guid'],
                'byline' => $item['byline'],
                'url' => Str::limit($url, 690, ''),
                'title' => $title,
                'summary' => Str::limit(trim(html_entity_decode(strip_tags((string) ($item['summary'] ?? '')), ENT_QUOTES | ENT_HTML5)), 2000, ''),
                'content' => trim($item['content'] !== '' ? $item['content'] : $item['summary']),
                'images' => $item['images'],
                'date' => $item['date']?->min(Carbon::now()),
            ];
        }

        return $items;
    }

    /** 清理 BOM 与非法控制字符，且仅在 CDATA 之外修补裸 & 与空属性 */
    private function cleanXmlContent(string $xml): string
    {
        $xml = trim($xml);
        $xml = (string) preg_replace('/^\xEF\xBB\xBF/', '', $xml);
        $xml = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $xml);

        $parts = preg_split('/(<!\[CDATA\[.*?\]\]>)/s', $xml, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return $xml;
        }

        foreach ($parts as $i => $part) {
            if (str_starts_with($part, '<![CDATA[')) {
                continue;
            }
            $part = (string) preg_replace('/&(?!(?:[a-zA-Z][a-zA-Z0-9]*|#[0-9]+|#x[0-9a-fA-F]+);)/', '&amp;', $part);
            $part = (string) preg_replace('/(\s+\w+)(?=\s*\/?>)/', '$1=""', $part);
            $parts[$i] = $part;
        }

        return implode('', $parts);
    }

    /** 严格解析失败时自动转义裸 & 后重试一次。 */
    private function parseXml(string $body): SimpleXMLElement
    {
        try {
            return new SimpleXMLElement($body, LIBXML_NOCDATA | LIBXML_NONET);
        } catch (Throwable) {
            $escaped = (string) preg_replace('/&(?!(?:[a-zA-Z][a-zA-Z0-9]*|#[0-9]+|#x[0-9a-fA-F]+);)/', '&amp;', $body);

            return new SimpleXMLElement($escaped, LIBXML_NOCDATA | LIBXML_NONET);
        }
    }

    /** 保留长链接与原始发布时间。content 仅含明确提供的正文，不用摘要补齐。
     *
     * @return iterable<array{guid: ?string, byline: ?string, url: ?string, title: ?string, summary: ?string, content: string, images: list<string>, date: ?Carbon}>
     */
    public function rawEntries(string $body): iterable
    {
        $xml = $this->parseXml($this->cleanXmlContent($body));
        foreach ($xml->channel->item ?? [] as $item) {
            $summary = (string) $item->description;
            $encoded = (string) ($item->children('content', true)->encoded ?? '');

            yield [
                'guid' => ((string) $item->guid) ?: null,
                'byline' => $this->byline((string) $item->children('dc', true)->creator, (string) $item->author),
                'url' => trim((string) $item->link) ?: null,
                'title' => (string) $item->title,
                'summary' => $summary,
                'content' => $encoded,
                'images' => $this->extractImages($item, $encoded, $summary),
                'date' => $this->date((string) ($item->pubDate ?: $item->children('dc', true)->date)),
            ];
        }

        foreach ($xml->entry ?? [] as $entry) {
            $link = null;
            foreach ($entry->link as $l) {
                if ((string) $l['rel'] === '' || (string) $l['rel'] === 'alternate') {
                    $link = (string) $l['href'];
                    break;
                }
            }
            $summary = (string) ($entry->summary ?: $entry->content);
            $content = (string) $entry->content;

            yield [
                'guid' => ((string) $entry->id) ?: null,
                'byline' => $this->byline((string) $entry->author->name, (string) $xml->author->name),
                'url' => $link,
                'title' => (string) $entry->title,
                'summary' => $summary,
                'content' => $content,
                'images' => $this->extractImages($entry, $content, $summary),
                'date' => $this->date((string) ($entry->published ?: $entry->updated)),
            ];
        }
    }

    private function byline(string ...$values): ?string
    {
        foreach ($values as $value) {
            $value = trim((string) preg_replace('/\s+/u', ' ', strip_tags($value)));
            if ($value !== '') {
                return $value;
            }
        }

        return null;
    }

    /** @return list<string> 高清优先排序：media:content → enclosure → 正文 <img> → media:thumbnail */
    private function extractImages(SimpleXMLElement $item, string $content, string $summary): array
    {
        $high = [];
        $low = [];
        $media = $item->children('media', true);

        if (isset($media->content)) {
            $typed = [];
            $untyped = [];
            foreach ($media->content as $mc) {
                $attrs = $mc->attributes();
                $type = (string) ($attrs->type ?? '');
                $medium = (string) ($attrs->medium ?? '');
                $width = (int) ($attrs->width ?? 0);
                $url = html_entity_decode((string) ($attrs->url ?? ''), ENT_QUOTES | ENT_HTML5);
                if (! $this->isValidImage($url)) {
                    continue;
                }
                if (str_contains($type, 'image') || $medium === 'image') {
                    $typed[] = ['url' => $url, 'width' => $width];
                } elseif ($type === '' && $medium === '') {
                    $untyped[] = ['url' => $url, 'width' => $width];
                }
            }
            usort($typed, static fn (array $a, array $b): int => $b['width'] <=> $a['width']);
            usort($untyped, static fn (array $a, array $b): int => $b['width'] <=> $a['width']);
            foreach (array_merge($typed, $untyped) as $row) {
                $high[] = $row['url'];
            }
        }

        if (isset($item->enclosure)) {
            foreach ($item->enclosure as $enc) {
                $attrs = $enc->attributes();
                $url = html_entity_decode((string) ($attrs->url ?? ''), ENT_QUOTES | ENT_HTML5);
                if (str_contains((string) ($attrs->type ?? ''), 'image') && $this->isValidImage($url)) {
                    $high[] = $url;
                }
            }
        }

        foreach (array_filter([$summary, $content]) as $chunk) {
            $decoded = html_entity_decode($chunk, ENT_QUOTES | ENT_HTML5);
            if (preg_match('/<img[^>]+src=["\']([^"\']+)["\'][^>]*>/i', $decoded, $m)) {
                $imgUrl = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5);
                if ($this->isValidImage($imgUrl)) {
                    $low[] = $imgUrl;
                }
            }
        }

        if (isset($media->thumbnail)) {
            $thumbs = [];
            foreach ($media->thumbnail as $thumb) {
                $attrs = $thumb->attributes();
                $url = html_entity_decode((string) ($attrs->url ?? ''), ENT_QUOTES | ENT_HTML5);
                if ($this->isValidImage($url)) {
                    $thumbs[] = ['url' => $url, 'width' => (int) ($attrs->width ?? 0)];
                }
            }
            usort($thumbs, static fn (array $a, array $b): int => $b['width'] <=> $a['width']);
            foreach ($thumbs as $row) {
                $low[] = $row['url'];
            }
        }

        return array_values(array_unique(array_merge($high, $low)));
    }

    private function isValidImage(string $url): bool
    {
        return $url !== '' && ! str_starts_with($url, 'data:') && ! HtmlAssembler::isInvalidImageUrl($url);
    }

    private function date(string $value): ?Carbon
    {
        try {
            return $value !== '' ? Carbon::parse($value) : null;
        } catch (Throwable) {
            return null;
        }
    }
}
