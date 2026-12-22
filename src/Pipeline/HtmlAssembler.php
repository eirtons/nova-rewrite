<?php

namespace Inova\NovaRewrite\Pipeline;

use Illuminate\Support\Str;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * 统一 HTML 组装与清洗器：
 * 1. Markdown [text](url) 自动转 <a>；
 * 2. 裸文本块按空行自动包裹 <p>...</p>（防止模型偶发 0 个 <p>）；
 * 3. 可选链接白名单过滤（剥离幻觉/未授权链接，保留锚文本）；
 * 4. Symfony HtmlSanitizer 清洗并限制 class 白名单。
 */
class HtmlAssembler
{
    private const BLOCK_TAG = '#^\s*<(?:p|h[2-6]|ul|ol|table|blockquote|aside|figure|div)\b#i';

    private HtmlSanitizer $sanitizer;

    /** @var list<string> */
    private array $allowedClasses;

    /** @param  list<string>|null  $allowedClasses */
    public function __construct(?array $allowedClasses = null, ?int $maxInputLength = null)
    {
        $this->allowedClasses = $allowedClasses ?? (array) config('nova-rewrite.html.allowed_classes', ['example', 'specs', 'tablewrap']);
        $maxLength = $maxInputLength ?? (int) config('nova-rewrite.html.max_input_length', 500000);

        $config = (new HtmlSanitizerConfig)
            ->allowElement('p')->allowElement('br')->allowElement('strong')->allowElement('b')->allowElement('em')->allowElement('i')
            ->allowElement('h2', ['id'])->allowElement('h3', ['id'])
            ->allowElement('ul')->allowElement('ol')->allowElement('li')
            ->allowElement('blockquote')
            ->allowElement('table', ['class'])->allowElement('thead')->allowElement('tbody')->allowElement('tr')->allowElement('th', ['scope'])->allowElement('td')
            ->allowElement('a', ['href', 'title', 'rel'])
            ->forceAttribute('a', 'rel', 'noopener')
            ->allowElement('aside', ['class'])
            ->allowLinkSchemes(['https', 'http', 'mailto'])
            ->allowRelativeLinks()
            ->withMaxInputLength($maxLength);

        $this->sanitizer = new HtmlSanitizer($config);
    }

    /** @param  list<string>|null  $allowedLinks  传入 null 不做链接白名单剥离；传入数组仅保留白名单 href */
    public function clean(?string $html, ?array $allowedLinks = null): string
    {
        $raw = trim((string) $html);
        if ($raw === '') {
            return '';
        }

        // h1 统一降级为 h2
        $raw = (string) preg_replace(['#<h1(\s[^>]*)?>#i', '#</h1>#i'], ['<h2>', '</h2>'], $raw);

        // Markdown 链接转换为 HTML <a>
        $raw = (string) preg_replace_callback(
            '/\[([^\]]+)\]\((https?:\/\/[^\s)]+|\/[^\s)]+)\)/',
            fn ($m) => '<a href="'.e($m[2]).'">'.$m[1].'</a>',
            $raw
        );

        // 裸文本按空行包裹 <p>
        $raw = self::wrapBareParagraphs($raw);

        // 白名单链接过滤
        if ($allowedLinks !== null) {
            $raw = self::filterLinks($raw, $allowedLinks);
        }

        $clean = $this->sanitizer->sanitize($raw);

        return (string) preg_replace_callback(
            '/ class="([^"]*)"/',
            fn ($m) => in_array($m[1], $this->allowedClasses, true) ? $m[0] : '',
            $clean
        );
    }

    /** @param  list<string>|null  $allowedLinks */
    public function mergeLeadAndBody(?string $leadHtml, string $bodyHtml, ?array $allowedLinks = null): string
    {
        $lead = $this->clean($leadHtml, $allowedLinks);
        $body = $this->clean($bodyHtml, $allowedLinks);

        if ($lead === '') {
            return $body;
        }
        if ($body === '') {
            return $lead;
        }

        return $lead."\n\n".$body;
    }

    /**
     * 生成轻量文章结构签名（如 lead:1|h2:2|ul:1|table:0|aside:0），支撑跨篇去模具巡检。
     */
    public static function structureSignature(string $html): string
    {
        $hasLead = preg_match('/^\s*<p\b/i', ltrim($html)) === 1 ? 1 : 0;
        $h2 = preg_match_all('/<h2\b/i', $html) ?: 0;
        $lists = preg_match_all('/<(?:ul|ol)\b/i', $html) ?: 0;
        $tables = preg_match_all('/<table\b/i', $html) ?: 0;
        $asides = preg_match_all('/<aside\b/i', $html) ?: 0;

        return "lead:{$hasLead}|h2:{$h2}|list:{$lists}|table:{$tables}|aside:{$asides}";
    }

    public static function wrapBareParagraphs(string $html): string
    {
        $parts = preg_split('/\R{2,}/', trim($html)) ?: [];
        $out = [];
        foreach ($parts as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            if (! preg_match(self::BLOCK_TAG, $part)) {
                $out[] = '<p>'.$part.'</p>';
            } else {
                $out[] = $part;
            }
        }

        return implode("\n\n", $out);
    }

    /** @param  list<string>  $allowedLinks */
    public static function filterLinks(string $html, array $allowedLinks): string
    {
        $allowed = array_flip(array_map('trim', $allowedLinks));

        return (string) preg_replace_callback(
            '#<a\b[^>]*href=(["\'])([^"\']*)\1[^>]*>(.*?)</a>#is',
            fn ($m) => isset($allowed[trim($m[2])]) ? $m[0] : $m[3],
            $html
        );
    }

    public static function excerpt(?string $html, int $limit = 155): string
    {
        $spaced = (string) preg_replace('#</(?:h[1-6]|p|li|div|blockquote|tr|section|article)>|<br\s*/?>#i', ' ', (string) $html);
        $plain = html_entity_decode(strip_tags($spaced), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $normalized = trim((string) preg_replace('/\s+/u', ' ', $plain));

        return Str::limit($normalized, $limit, '');
    }
}
