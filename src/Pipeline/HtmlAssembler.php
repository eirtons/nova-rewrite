<?php

namespace Inova\NovaRewrite\Pipeline;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Support\Str;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * 统一 HTML 组装与清洗器：
 * 1. Markdown [text](url) 自动转 <a>（不动图片语法 ![alt](url)）；
 * 2. 块级切片后将裸文本按空行包裹 <p>...</p>（防止单换行紧贴 <h2> 时漏包）；
 * 3. 可选链接白名单过滤（剥离幻觉/未授权链接，保留锚文本）；
 * 4. 采集去噪（removeNoise / forRewrite）、配图补回（restoreImages）与删句挽救（removeSentencesContaining）；
 * 5. Symfony HtmlSanitizer 清洗并限制 class 白名单。
 */
class HtmlAssembler
{
    private const BLOCK_TAG = '#^\s*<(?:p|h[1-6]|ul|ol|table|blockquote|aside|figure|div|pre|hr|img)\b#i';

    private const NOISE_TAGS = ['form', 'input', 'select', 'option', 'textarea', 'button', 'fieldset', 'script', 'style', 'noscript', 'iframe', 'svg', 'object', 'embed'];

    private const REWRITE_ATTRIBUTES = ['href', 'src', 'alt', 'title'];

    /** 通用跟踪像素、表情图标与广告信标图片 URL 黑名单 */
    public const INVALID_IMAGE_PATTERNS = [
        '/cts\.businesswire\.com\/ct\/CT/i',
        '/1x1\./i',
        '/pixel\./i',
        '/tracking\./i',
        '/tracker\./i',
        '/beacon\./i',
        '/analytics\./i',
        '/doubleclick\./i',
        '/googletagmanager\./i',
        '/google-analytics\./i',
        '/facebook\.com\/tr/i',
        '/s\.w\.org\/images\/core\/emoji\//i',
        '/\/wp-includes\/images\/smilies\//i',
        '/gravatar\.com\/avatar\//i',
        '/[?&]thumb_prefix=headshot/i',
        '/image_handler\.aspx[^"\']*image_path=(?:&|$)/i',
        '/\.gif(\?|$)/i',
        '/\.svg(\?|$)/i',
    ];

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
            ->allowElement('code')->allowElement('pre')->allowElement('kbd')->allowElement('samp')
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

        // Markdown 链接转换为 HTML <a>（负向零宽断言保护 ![alt](url) 图片语法）
        $raw = (string) preg_replace_callback(
            '/(?<!!)\[([^\[\]\n]{1,200})\]\((https?:\/\/[^\s)"]+|\/[^\s)"]+)\)/u',
            fn ($m) => '<a href="'.e($m[2]).'">'.$m[1].'</a>',
            $raw
        );

        // 裸文本按空行包裹 <p>
        $raw = self::wrapBareParagraphs($raw);

        // 在 HtmlSanitizer 转义直引号前规范化 <blockquote> 归因与悬空逗号
        $raw = self::normalizeBlockquotes($raw);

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

    /**
     * 规范化 <blockquote>：剥离引号前残留的 "Name said:" 内联归因，并将引号末尾悬空逗号规整为句号。
     */
    public static function normalizeBlockquotes(string $html): string
    {
        if (! str_contains(strtolower($html), '<blockquote')) {
            return $html;
        }

        return (string) preg_replace_callback(
            '#(<blockquote\b[^>]*>)(.*?)(</blockquote>)#is',
            static function (array $m): string {
                $inner = $m[2];
                $inner = (string) preg_replace(
                    '/^(\s*(?:<p\b[^>]*>)?)\s*[A-Z][A-Za-z.\'’\-\s]{1,45}\b(?:said|says|wrote|added|noted|explained|advised|warned|recalled)\s*[:,]\s*(?=["“\'‘])/u',
                    '$1',
                    $inner,
                    1
                );
                $inner = (string) preg_replace(
                    '/(?<=\S),\s*(["”\'’]?\s*(?:<\/p>\s*)?)$/u',
                    '.$1',
                    $inner,
                    1
                );

                return $m[1].$inner.$m[3];
            },
            $html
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
        $trimmed = trim($html);
        if ($trimmed === '') {
            return '';
        }

        // 先按完整块级标签（反向引用匹配同名闭合标签）切分，保护嵌套 blockquote/aside 不被拆断
        $out = [];
        $cursor = 0;
        preg_match_all('/<(p|h[1-6]|ul|ol|table|blockquote|aside|figure|div|pre)\b[^>]*>[\s\S]*?<\/\1>/iu', $trimmed, $blocks, PREG_OFFSET_CAPTURE);
        $wrapGap = static function (string $gap) use (&$out): void {
            $gap = trim($gap);
            if ($gap === '') {
                return;
            }
            foreach (preg_split('/\R{2,}/u', $gap) ?: [] as $para) {
                $para = trim($para);
                if ($para !== '') {
                    $out[] = preg_match(self::BLOCK_TAG, $para) ? $para : '<p>'.$para.'</p>';
                }
            }
        };

        foreach ($blocks[0] ?? [] as [$blockHtml, $offset]) {
            if ($offset > $cursor) {
                $wrapGap(substr($trimmed, $cursor, $offset - $cursor));
            }
            $out[] = trim($blockHtml);
            $cursor = $offset + strlen($blockHtml);
        }

        if ($cursor < strlen($trimmed)) {
            $wrapGap(substr($trimmed, $cursor));
        }

        return implode("\n\n", $out);
    }

    /** 采集入库前去噪：移除交互/脚本标签、原站推广块、跟踪像素与危险属性 */
    public static function removeNoise(string $html): string
    {
        return self::transformDom($html, false);
    }

    /** 送入 AI 改写前去噪：除 removeNoise 外仅保留 href/src/alt/title，显著压缩输入 token */
    public static function forRewrite(string $html): string
    {
        return self::transformDom($html, true);
    }

    public static function isInvalidImageUrl(string $url): bool
    {
        foreach (self::INVALID_IMAGE_PATTERNS as $pattern) {
            if (preg_match($pattern, $url) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * 将单个 <img> 标签收敛为白名单属性，彻底清除源站 data-* / wp-image-* / srcset / EXIF 等残留痕迹。
     */
    public static function sanitizeImageTag(string $imgTag): string
    {
        if (preg_match('/\bsrc=(["\'])([^"\']+)\1/i', $imgTag, $srcMatch) !== 1) {
            return '';
        }

        $src = trim(html_entity_decode($srcMatch[2], ENT_QUOTES | ENT_HTML5));
        if ($src === '') {
            return '';
        }

        $attrs = ['src="'.htmlspecialchars($src, ENT_QUOTES | ENT_HTML5, 'UTF-8').'"'];

        if (preg_match('/\balt=(["\'])(.*?)\1/is', $imgTag, $altMatch) === 1) {
            $alt = trim(preg_replace('/\s+/u', ' ', html_entity_decode($altMatch[2], ENT_QUOTES | ENT_HTML5)) ?? '');
            if ($alt !== '') {
                $attrs[] = 'alt="'.htmlspecialchars($alt, ENT_QUOTES | ENT_HTML5, 'UTF-8').'"';
            }
        }

        foreach (['width', 'height'] as $dim) {
            if (preg_match('/\b'.$dim.'=(["\'])(\d+)\1/i', $imgTag, $dimMatch) === 1 && (int) $dimMatch[2] > 0) {
                $attrs[] = $dim.'="'.(int) $dimMatch[2].'"';
            }
        }

        if (preg_match('/\bloading=(["\'])(lazy|eager)\1/i', $imgTag, $loadMatch) === 1) {
            $attrs[] = 'loading="'.strtolower($loadMatch[2]).'"';
        }

        return '<img '.implode(' ', $attrs).'>';
    }

    /** 剥离正文全部 <img> 与随之变空的 <figure> 容器（适用于全面切换图库池、禁带源站版权图的站点） */
    public static function stripImages(string $html): string
    {
        if (! str_contains(strtolower($html), '<img') && ! str_contains(strtolower($html), '<figure')) {
            return $html;
        }

        $cleaned = (string) preg_replace('/<img\b[^>]*>/i', '', $html);
        $cleaned = (string) preg_replace('/<figure\b[^>]*>\s*(?:<figcaption\b[^>]*>[\s\S]*?<\/figcaption>\s*)?<\/figure>/i', '', $cleaned);
        $cleaned = (string) preg_replace('/<p\b[^>]*>\s*<\/p>/i', '', $cleaned);

        return trim($cleaned);
    }

    /**
     * 把改写稿中丢失的原文配图按 src 比对后均匀插回段落之间（已保留的不动）。
     * 自动按白名单清洗 <img> 属性并限制正文总图数上限（默认 4 张，传 0 不限）。
     */
    public static function restoreImages(string $source, string $rewritten, int $maxImages = 4): string
    {
        preg_match_all('/<img\b[^>]*>/i', $source, $matches);
        $seenSrc = [];
        $missing = [];
        foreach ($matches[0] as $img) {
            if (preg_match('/\bsrc=(["\'])([^"\']+)\1/i', $img, $src) !== 1) {
                continue;
            }
            $url = trim($src[2]);
            if ($url === '' || isset($seenSrc[$url]) || str_contains($rewritten, $url)) {
                continue;
            }
            $seenSrc[$url] = true;
            $cleanImg = self::sanitizeImageTag($img);
            if ($cleanImg !== '') {
                $missing[] = $cleanImg;
            }
        }

        if ($missing === []) {
            return $rewritten;
        }

        if ($maxImages > 0) {
            $existingCount = preg_match_all('/<img\b[^>]*>/i', $rewritten);
            $budget = max(0, $maxImages - (int) $existingCount);
            if ($budget === 0) {
                return $rewritten;
            }
            $missing = array_slice($missing, 0, $budget);
        }

        $paragraphs = preg_split('/(?<=<\/p>)/i', $rewritten, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $count = count($paragraphs);
        $step = max(1, intdiv($count, count($missing) + 1));
        foreach (array_reverse($missing, true) as $i => $img) {
            $at = min($count, 1 + $i * $step);
            array_splice($paragraphs, $at, 0, ['<figure>'.$img.'</figure>']);
        }

        return implode('', $paragraphs);
    }

    /**
     * 删掉正文中含指定关键词的句子（标题含该词整块删除），并修复被拆断的内联闭合标签。
     * 供宿主管线在改写稿偶发引入违禁词时做句级挽救，避免整篇付费改写作废。
     */
    public static function removeSentencesContaining(string $html, string $keyword): string
    {
        $keyword = trim($keyword);
        if ($keyword === '') {
            return $html;
        }

        $quoted = preg_quote($keyword, '/');
        $prefix = preg_match('/^[\p{L}\p{N}_]/u', $keyword) === 1 ? '\b' : '';
        $suffix = preg_match('/[\p{L}\p{N}_]$/u', $keyword) === 1 ? '\b' : '';
        $pattern = '/'.$prefix.$quoted.$suffix.'/iu';

        return (string) preg_replace_callback('/<(p|li|h[1-6]|blockquote|figcaption|td)\b([^>]*)>(.*?)<\/\1>/isu', function (array $m) use ($pattern): string {
            $plain = mb_strtolower(trim(html_entity_decode(strip_tags($m[3]), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            if (! preg_match($pattern, $plain)) {
                return $m[0];
            }
            if (str_starts_with(strtolower($m[1]), 'h')) {
                return '';
            }

            $sentences = preg_split('/[.!?](?:<\/[a-z0-9]+>)*\K\s+(?=[A-Z0-9"“‘(<])/iu', $m[3]) ?: [$m[3]];
            $kept = [];
            $removedAny = false;

            foreach ($sentences as $sentence) {
                $sPlain = mb_strtolower(trim(html_entity_decode(strip_tags($sentence), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
                if (! preg_match($pattern, $sPlain)) {
                    $kept[] = $sentence;

                    continue;
                }
                $removedAny = true;
                if ($kept !== [] && preg_match_all('/<\/([a-z0-9]+)>/i', $sentence, $closes)) {
                    foreach ($closes[1] as $tag) {
                        if (preg_match('/<'.preg_quote($tag, '/').'\b/i', $sentence) !== 1) {
                            $kept[array_key_last($kept)] .= "</{$tag}>";
                        }
                    }
                }
            }

            if ($kept === []) {
                return '';
            }

            $inner = implode(' ', $kept);
            if ($removedAny && str_contains($inner, '<')) {
                $inner = self::balanceInlineHtml($inner);
            }

            return "<{$m[1]}{$m[2]}>{$inner}</{$m[1]}>";
        }, $html);
    }

    private static function transformDom(string $html, bool $stripAttributes): string
    {
        if (trim($html) === '') {
            return $html;
        }

        $doc = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"><div id="__nova_root">'.$html.'</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $xpath = new DOMXPath($doc);
        $root = $xpath->query('//*[@id="__nova_root"]')->item(0);
        if (! $root instanceof DOMElement) {
            return $html;
        }

        foreach (iterator_to_array($xpath->query('.//'.implode(' | .//', self::NOISE_TAGS), $root) ?: []) as $node) {
            $node->parentNode?->removeChild($node);
        }

        self::removeSourcePromos($xpath, $root);

        foreach (iterator_to_array($xpath->query('.//img', $root) ?: []) as $img) {
            if (! $img instanceof DOMElement) {
                continue;
            }
            $src = trim($img->getAttribute('src'));
            if ($src !== '' && self::isInvalidImageUrl($src)) {
                $img->parentNode?->removeChild($img);

                continue;
            }
            $img->removeAttribute('fetchpriority');
        }

        foreach ($xpath->query('.//*[@*]', $root) ?: [] as $element) {
            if (! $element instanceof DOMElement) {
                continue;
            }
            foreach (iterator_to_array($element->attributes) as $attr) {
                $name = strtolower($attr->name);
                $val = trim($attr->value);

                if (str_starts_with($name, 'on') || $name === 'srcdoc') {
                    $element->removeAttribute($attr->name);
                } elseif (in_array($name, ['href', 'src'], true) && preg_match('/^(?:javascript|vbscript):/i', $val) === 1) {
                    $element->removeAttribute($attr->name);
                } elseif ($name === 'style' && preg_match('/position\s*:\s*(?:fixed|sticky)/i', $val) === 1) {
                    $element->removeAttribute($attr->name);
                } elseif ($stripAttributes && ! in_array($name, self::REWRITE_ATTRIBUTES, true)) {
                    $element->removeAttribute($attr->name);
                }
            }
        }

        $out = '';
        foreach ($root->childNodes as $child) {
            $out .= $doc->saveHTML($child);
        }

        return $out;
    }

    private static function removeSourcePromos(DOMXPath $xpath, DOMElement $root): void
    {
        $promoPattern = '/(?:^|[\s_-])(?:newsletter|subscribe|subscription|signup|cta|preferred-sources?)(?:[\s_-]|$)/i';
        $remove = [];

        foreach ($xpath->query('.//*[@class or @aria-label or @id]', $root) ?: [] as $el) {
            $marker = $el->getAttribute('class').' '.$el->getAttribute('aria-label').' '.$el->getAttribute('id');
            if (preg_match($promoPattern, $marker) === 1) {
                $remove[] = $el;
            }
        }

        foreach ($xpath->query('.//h2 | .//h3 | .//h4 | .//p', $root) ?: [] as $el) {
            $text = trim((string) preg_replace('/\s+/u', ' ', (string) $el->textContent));
            if (preg_match('/^The post .+ appeared first on .+$/u', $text) === 1) {
                $remove[] = $el;
            } elseif ($el->nodeName !== 'p' && preg_match('/^(Read more|Related( articles| posts| stories)?|More from)\b.{0,80}:?$/iu', $text) === 1) {
                $remove[] = $el;
                $next = $el->nextSibling;
                while ($next !== null && $next->nodeType !== XML_ELEMENT_NODE) {
                    $next = $next->nextSibling;
                }
                if ($next instanceof DOMElement && in_array($next->nodeName, ['ul', 'ol'], true)) {
                    $remove[] = $next;
                }
            }
        }

        $rootLen = mb_strlen(trim((string) $root->textContent));
        foreach ($remove as $node) {
            if (mb_strlen(trim((string) $node->textContent)) * 2 > $rootLen) {
                continue;
            }
            $node->parentNode?->removeChild($node);
        }
    }

    private static function balanceInlineHtml(string $fragment): string
    {
        $doc = new DOMDocument;
        $prev = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"><div id="__bal">'.$fragment.'</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        $root = (new DOMXPath($doc))->query('//*[@id="__bal"]')->item(0);
        if (! $root instanceof DOMElement) {
            return $fragment;
        }

        $out = '';
        foreach ($root->childNodes as $child) {
            $out .= $doc->saveHTML($child);
        }

        return $out;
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
