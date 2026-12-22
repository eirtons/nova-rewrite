<?php

namespace Inova\NovaRewrite\Collect;

use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use SimpleXMLElement;
use Throwable;

/**
 * 纯函数式 RSS / Atom 解析器（零业务 Model 依赖，自带未转义 & 自动修复容错）。
 */
class FeedReader
{
    /**
     * 解析 RSS 2.0 或 Atom XML 字符串，返回标准化条目列表。
     *
     * @return list<array{
     *   guid: ?string,
     *   url: string,
     *   title: string,
     *   summary: string,
     *   date: ?Carbon
     * }>
     */
    public function parse(string $body): array
    {
        $xml = $this->parseXml($body);
        $items = [];

        foreach ($this->rawItems($xml) as $item) {
            $url = trim((string) ($item['url'] ?? ''));
            $title = Str::limit(trim(html_entity_decode(strip_tags((string) ($item['title'] ?? '')), ENT_QUOTES | ENT_HTML5)), 480, '');
            if ($url === '' || $title === '') {
                continue;
            }

            $items[] = [
                'guid' => $item['guid'],
                'url' => Str::limit($url, 690, ''),
                'title' => $title,
                'summary' => Str::limit(trim(html_entity_decode(strip_tags((string) ($item['summary'] ?? '')), ENT_QUOTES | ENT_HTML5)), 2000, ''),
                'date' => $item['date'],
            ];
        }

        return $items;
    }

    /** 有的 feed 在属性里写了未转义的 &，严格解析失败时自动转义后重试一次。 */
    private function parseXml(string $body): SimpleXMLElement
    {
        try {
            return new SimpleXMLElement($body, LIBXML_NOCDATA | LIBXML_NONET);
        } catch (Throwable) {
            $escaped = (string) preg_replace('/&(?!(?:[a-zA-Z][a-zA-Z0-9]*|#[0-9]+|#x[0-9a-fA-F]+);)/', '&amp;', $body);

            return new SimpleXMLElement($escaped, LIBXML_NOCDATA | LIBXML_NONET);
        }
    }

    /** @return iterable<array{guid: ?string, url: ?string, title: ?string, summary: ?string, date: ?Carbon}> */
    private function rawItems(SimpleXMLElement $xml): iterable
    {
        foreach ($xml->channel->item ?? [] as $item) {
            yield [
                'guid' => ((string) $item->guid) ?: null,
                'url' => trim((string) $item->link) ?: null,
                'title' => (string) $item->title,
                'summary' => (string) $item->description,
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
            yield [
                'guid' => ((string) $entry->id) ?: null,
                'url' => $link,
                'title' => (string) $entry->title,
                'summary' => (string) ($entry->summary ?: $entry->content),
                'date' => $this->date((string) ($entry->published ?: $entry->updated)),
            ];
        }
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
