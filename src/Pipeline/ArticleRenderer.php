<?php

namespace Inova\NovaRewrite\Pipeline;

use Illuminate\Support\Str;

/**
 * 文章正文渲染与广告变现增强（100% 通用、零垂类依赖）：
 * 1. render()：为每个 <h2> 注入唯一稳定的 slug 锚点并返回 toc 列表，将原生 <table> 包裹在 <div class="tablewrap"> 中防横向溢出；
 * 2. splitForAdSlots()：在顶层闭合段落边界按最小词数间隔将正文安全切分为 1 ~ N+1 段（严保不劈开 table/ul/ol/figure/blockquote/aside/div 等嵌套块，且末段不足最小垫底词数时不强切），供各站插入 1 ~ 3 个文中广告位；
 * 3. optimizeInlineImages()：剥离源站残留的 fetchpriority 与无效追踪/破图外链，补齐 loading="lazy" decoding="async"，并对本地 WebP/图片自动探测多档响应式变体（兼容 -560/-320、-560w/-320w 与 -md/-sm）补齐 srcset/sizes 及真实 width/height（默认降档 src 至中档防移动端解码超配）。
 */
class ArticleRenderer
{
    private const DEFAULT_INLINE_SIZES = '(max-width: 767px) calc(100vw - 32px), 560px';

    /** @var array<string, array{variants: array<int, array{url: string, width: int, height: int}>, dims: array{0: int, 1: int}|null}> */
    private static array $inlineImageMemo = [];

    public static function flushInlineImageMemo(): void
    {
        self::$inlineImageMemo = [];
    }

    /** @return array{html: string, toc: list<array{id: string, label: string}>} */
    public function render(string $bodyHtml, bool $optimizeImages = true): array
    {
        $toc = [];
        $used = [];

        $html = (string) preg_replace_callback('#<h2(\s[^>]*)?>(.*?)</h2>#is', function (array $m) use (&$toc, &$used): string {
            $attrs = (string) ($m[1] ?? '');
            $inner = (string) $m[2];
            $label = trim(html_entity_decode(strip_tags($inner), ENT_QUOTES | ENT_HTML5));

            $id = '';
            if (preg_match('/\bid=(["\'])([^"\']+)\1/i', $attrs, $idMatch)) {
                $id = Str::slug($idMatch[2]);
            }
            if ($id === '') {
                $id = Str::slug($label) ?: 'section';
            }

            $base = $id;
            $n = 2;
            while (isset($used[$id])) {
                $id = $base.'-'.$n++;
            }
            $used[$id] = true;
            $toc[] = ['id' => $id, 'label' => $label];

            return '<h2 id="'.e($id).'">'.$inner.'</h2>';
        }, $bodyHtml);

        $html = (string) preg_replace('#(?<!tablewrap">)<table\b(.*?)</table>#is', '<div class="tablewrap"><table$1</table></div>', $html);

        if ($optimizeImages) {
            $html = self::optimizeInlineImages($html);
        }

        return ['html' => $html, 'toc' => $toc];
    }

    /**
     * 在顶层段落（depth=0 的 </p>）边界将正文安全切分为至多 $maxSlots + 1 段，用于插入 1 ~ $maxSlots 个文中广告位。
     *
     * - 不经过 DOMDocument 重序列化，100% 保持原 HTML 字节与实体不失真；
     * - 位于 table / ul / ol / dl / blockquote / figure / aside / details / div / section 容器内部的 </p> 绝不切分；
     * - 第 1 个广告位在累计满 $firstSlotWords 词后的首个顶层 </p> 切入（落入移动端第二屏起点高可见区）；
     * - 后续广告位需距上一广告位至少间隔 $gapWords 词，且切点之后剩余全文仍至少有 $minTailWords 词垫底（防止广告紧贴文末 Sources 或两个广告扎堆踩 AdSense 密度红线）。
     *
     * @return non-empty-list<string> 至少返回 1 个元素；返回 K 个元素表示有 K-1 个合法文中广告插槽落点
     */
    public static function splitForAdSlots(
        ?string $html,
        int $maxSlots = 1,
        int $firstSlotWords = 45,
        int $gapWords = 260,
        int $minTailWords = 80,
    ): array {
        $html = trim((string) $html);
        if ($html === '' || $maxSlots <= 0) {
            return [$html];
        }

        $unwrapped = self::unwrapSingleContainer($html);

        $tokenPattern = '#<(/?)(table|ul|ol|dl|blockquote|figure|div|section|aside|details)\b[^>]*>|</p\s*>#i';
        if (! preg_match_all($tokenPattern, $unwrapped, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            return [$html];
        }

        $totalWords = self::countWords($unwrapped);
        if ($totalWords < ($firstSlotWords + $minTailWords)) {
            return [$html];
        }

        $depth = 0;
        $cuts = [];
        $lastCutOffset = 0;

        foreach ($matches as $match) {
            if (isset($match[2]) && $match[2][0] !== '') {
                $depth = max(0, $depth + ($match[1][0] === '/' ? -1 : 1));

                continue;
            }

            if ($depth !== 0) {
                continue;
            }

            $offset = $match[0][1] + strlen($match[0][0]);
            $requiredSinceLast = $cuts === [] ? $firstSlotWords : $gapWords;
            $segmentWords = self::countWords(substr($unwrapped, $lastCutOffset, $offset - $lastCutOffset));
            if ($segmentWords < $requiredSinceLast) {
                continue;
            }

            $remainingWords = self::countWords(substr($unwrapped, $offset));
            if ($remainingWords < $minTailWords) {
                break;
            }

            $cuts[] = $offset;
            $lastCutOffset = $offset;

            if (count($cuts) >= $maxSlots) {
                break;
            }
        }

        if ($cuts === []) {
            return [$html];
        }

        $chunks = [];
        $cursor = 0;
        foreach ($cuts as $cut) {
            $chunks[] = substr($unwrapped, $cursor, $cut - $cursor);
            $cursor = $cut;
        }
        $tail = substr($unwrapped, $cursor);
        if (trim($tail) !== '') {
            $chunks[] = $tail;
        }

        return $chunks !== [] ? $chunks : [$html];
    }

    /**
     * 规范化正文内插图：
     * - 剔除命中 HtmlAssembler::isInvalidImageUrl 的追踪像素 / .svg / .gif / 空破图及随之变空的 <figure>；
     * - 移除源站残留的 fetchpriority（避免正文配图与首屏 LCP 图和 gpt.js 争抢首屏带宽）；
     * - 补齐 loading="lazy" 与 decoding="async"；
     * - 对本地路径图片（如 /stock/、/articles/、/storage/）自动探测磁盘上的多档 WebP 变体
     *   （自动兼容 -320/-560、-320w/-560w 及 -sm/-md）补齐 srcset/sizes 与真实像素 width/height，
     *   并在存在中档（560w / -md）时将默认 src 降档至中档以减少移动端位图解码内存。
     *
     * @param  list<string>  $localPrefixes
     */
    public static function optimizeInlineImages(
        ?string $html,
        ?string $publicRoot = null,
        string $sizes = self::DEFAULT_INLINE_SIZES,
        array $localPrefixes = ['/stock/', '/articles/', '/storage/'],
    ): string {
        $html = (string) $html;
        if (! str_contains($html, '<img')) {
            return $html;
        }

        $root = $publicRoot ?? ((function_exists('app') && app()->bound('path.public')) ? public_path() : null);
        $removedAny = false;

        $result = (string) preg_replace_callback('/<img\b[^>]*>/i', static function (array $m) use ($root, $sizes, $localPrefixes, &$removedAny): string {
            $tag = $m[0];
            $src = '';

            if (preg_match('/\bsrc=(["\'])([^"\']*)\1/i', $tag, $srcMatch) === 1) {
                $src = html_entity_decode(trim($srcMatch[2]), ENT_QUOTES | ENT_HTML5);
                if ($src === '' || HtmlAssembler::isInvalidImageUrl($src)) {
                    $removedAny = true;

                    return '';
                }
            }

            if (stripos($tag, 'fetchpriority') !== false) {
                $tag = (string) preg_replace('/\s+fetchpriority\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>\/]+)/i', '', $tag);
            }

            $inject = '';
            if (preg_match('/(?<=\s)loading\s*=/i', $tag) !== 1) {
                $inject .= ' loading="lazy"';
            }
            if (preg_match('/(?<=\s)decoding\s*=/i', $tag) !== 1) {
                $inject .= ' decoding="async"';
            }

            $pathOnly = (string) parse_url($src, PHP_URL_PATH);
            $isLocal = false;
            foreach ($localPrefixes as $prefix) {
                if ($prefix !== '' && str_starts_with($pathOnly, $prefix)) {
                    $isLocal = true;
                    break;
                }
            }

            if ($isLocal && $root !== null && ! str_contains($pathOnly, '..')) {
                $probed = self::probeLocalInlineImage($root, $pathOnly);

                if (count($probed['variants']) >= 2 && preg_match('/(?<=\s)srcset\s*=/i', $tag) !== 1) {
                    $srcsetParts = [];
                    foreach ($probed['variants'] as $w => $item) {
                        $srcsetParts[] = htmlspecialchars($item['url'], ENT_QUOTES | ENT_HTML5, 'UTF-8').' '.$w.'w';
                    }
                    $safeSizes = htmlspecialchars($sizes, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    $inject .= ' srcset="'.implode(', ', $srcsetParts).'" sizes="'.$safeSizes.'"';
                }

                // 优先取 <=600 且 >360 的中档（如 560w / -md）作为回退 src，降低无 srcset WebView 的解码像素
                $preferred = null;
                foreach ($probed['variants'] as $w => $item) {
                    if ($w > 360 && $w <= 640) {
                        $preferred = $item;
                    }
                }
                if ($preferred !== null && preg_match('/(?<=\s)srcset\s*=/i', $tag) !== 1) {
                    $mdUrl = htmlspecialchars($preferred['url'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    $tag = (string) preg_replace('/\bsrc=(["\'])[^"\']*\1/i', 'src="'.$mdUrl.'"', $tag, 1);
                    $tag = self::setOrInjectDimensions($tag, $inject, $preferred['width'], $preferred['height']);
                } elseif ($probed['dims'] !== null) {
                    $hasW = preg_match('/(?<=\s)width\s*=/i', $tag) === 1;
                    $hasH = preg_match('/(?<=\s)height\s*=/i', $tag) === 1;
                    if (! $hasW) {
                        $inject .= ' width="'.$probed['dims'][0].'"';
                    }
                    if (! $hasH) {
                        $inject .= ' height="'.$probed['dims'][1].'"';
                    }
                }
            }

            return $inject === '' ? $tag : (string) preg_replace('/\s*\/?>$/', $inject.'$0', $tag, 1);
        }, $html);

        if ($removedAny) {
            $result = (string) preg_replace('/<figure\b[^>]*>\s*<\/figure>/i', '', $result);
        }

        return $result;
    }

    private static function setOrInjectDimensions(string $tag, string &$inject, int $w, int $h): string
    {
        if (preg_match('/(?<=\s)width\s*=/i', $tag) === 1) {
            $tag = (string) preg_replace('/(?<=\s)width\s*=\s*(?:"[^"]*"|\'[^\']*\'|\d+)/i', 'width="'.$w.'"', $tag, 1);
        } else {
            $inject .= ' width="'.$w.'"';
        }

        if (preg_match('/(?<=\s)height\s*=/i', $tag) === 1) {
            $tag = (string) preg_replace('/(?<=\s)height\s*=\s*(?:"[^"]*"|\'[^\']*\'|\d+)/i', 'height="'.$h.'"', $tag, 1);
        } else {
            $inject .= ' height="'.$h.'"';
        }

        return $tag;
    }

    /**
     * @return array{variants: array<int, array{url: string, width: int, height: int}>, dims: array{0: int, 1: int}|null}
     */
    private static function probeLocalInlineImage(string $publicRoot, string $urlPath): array
    {
        $key = rtrim($publicRoot, '/').'|'.$urlPath;
        if (isset(self::$inlineImageMemo[$key])) {
            return self::$inlineImageMemo[$key];
        }

        $rel = ltrim($urlPath, '/');
        $mainFile = rtrim($publicRoot, '/').'/'.$rel;
        $dims = null;
        if (is_file($mainFile)) {
            $sz = @getimagesize($mainFile);
            if (is_array($sz) && ($sz[0] ?? 0) > 0 && ($sz[1] ?? 0) > 0) {
                $dims = [(int) $sz[0], (int) $sz[1]];
            }
        }

        $variants = [];
        $lower = strtolower($rel);
        $isWebpMain = str_ends_with($lower, '.webp')
            && ! preg_match('/(?:-(?:320|480|560|640|768|800|1280)w?|-sm|-md)\.webp$/i', $rel);

        if ($isWebpMain) {
            $candidates = [
                $rel,
                (string) preg_replace('/\.webp$/i', '-560.webp', $rel),
                (string) preg_replace('/\.webp$/i', '-560w.webp', $rel),
                (string) preg_replace('/\.webp$/i', '-md.webp', $rel),
                (string) preg_replace('/\.webp$/i', '-320.webp', $rel),
                (string) preg_replace('/\.webp$/i', '-320w.webp', $rel),
                (string) preg_replace('/\.webp$/i', '-sm.webp', $rel),
            ];

            foreach (array_unique($candidates) as $candRel) {
                $full = rtrim($publicRoot, '/').'/'.$candRel;
                if (! is_file($full)) {
                    continue;
                }
                $sz = @getimagesize($full);
                if (! is_array($sz) || ($sz[0] ?? 0) <= 0 || ($sz[1] ?? 0) <= 0) {
                    continue;
                }
                $w = (int) $sz[0];
                if (! isset($variants[$w])) {
                    $variants[$w] = [
                        'url'    => '/'.$candRel,
                        'width'  => $w,
                        'height' => (int) $sz[1],
                    ];
                }
            }
            ksort($variants);
        }

        return self::$inlineImageMemo[$key] = [
            'variants' => $variants,
            'dims'     => $dims,
        ];
    }

    /** 若整篇正文被唯一一层 <div> / <article> / <section> 包裹，剥开外层以便识别顶层段落边界 */
    private static function unwrapSingleContainer(string $html): string
    {
        if (preg_match('#^\s*<(div|article|section)\b[^>]*>([\s\S]*)</\1>\s*$#i', $html, $m) !== 1) {
            return $html;
        }

        $tag = strtolower($m[1]);
        $inner = $m[2];
        // 确保外层闭合标签不是提前在半路闭合的兄弟容器
        $opens = preg_match_all('#<'.$tag.'\b[^>]*>#i', $inner) ?: 0;
        $closes = preg_match_all('#</'.$tag.'\s*>#i', $inner) ?: 0;

        return $opens === $closes ? trim($inner) : $html;
    }

    private static function countWords(string $htmlFragment): int
    {
        $plain = trim(html_entity_decode(strip_tags($htmlFragment), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($plain === '') {
            return 0;
        }

        $tokens = preg_split('/\s+/u', $plain, -1, PREG_SPLIT_NO_EMPTY);

        return is_array($tokens) ? count($tokens) : 0;
    }
}
