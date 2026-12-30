<?php

namespace Inova\NovaRewrite\Gates;

use Illuminate\Support\Str;

/**
 * 通用跨源事件匹配与标题去重工具：
 * 1. ASCII/引号折叠与缺失空格拼接词拆分（保留 DeRozan/LeBron/McCollum 等正常大小写人名）；
 * 2. 通用英文停用词过滤，并支持各业务站传入领域同义词表、短语替换与追加停用词；
 * 3. 基于 token 交集与 Jaccard 的相似度判定，以及 URL 主域名归一化与白名单匹配。
 */
class StoryMatcher
{
    private const GENERIC_STOPWORDS = [
        'the', 'and', 'for', 'with', 'from', 'that', 'this', 'into', 'over', 'after', 'amid',
        'about', 'against', 'around', 'before', 'between', 'could', 'would', 'should', 'their',
        'there', 'these', 'those', 'what', 'when', 'where', 'which', 'while', 'will', 'have',
        'more', 'most', 'some', 'such', 'than', 'then', 'they', 'been', 'being', 'says', 'said',
        'report', 'reports', 'reported', 'sources', 'source', 'news', 'update', 'updates',
        'notes', 'rumors', 'rumor', 'latest', 'today', 'night', 'week', 'month', 'year',
        'first', 'second', 'third', 'fourth', 'still', 'just', 'back', 'make', 'makes',
        'made', 'gets', 'give', 'gives', 'takes', 'take', 'look', 'looks', 'shows', 'show',
        'how', 'why', 'who', 'are', 'was', 'were', 'has', 'had', 'not', 'but', 'out', 'off',
        'one', 'two', 'three', 'four', 'five', 'new', 'next', 'last', 'high', 'best', 'big',
        'plan', 'plans', 'top', 'stories',
        // 跨垂类通用虚词、人称/情态词、泛动/量词、日历与列表模板词
        'can', 'you', 'your', 'yours', 'our', 'ours', 'its', 'his', 'her', 'hers', 'she', 'him', 'them', 'we', 'us',
        'may', 'might', 'shall', 'must', 'do', 'does', 'did', 'be', 'is', 'whom', 'whose', 'onto', 'upon', 'under', 'within', 'without',
        'during', 'since', 'until', 'beyond', 'toward', 'towards', 'across', 'through', 'every', 'each', 'all', 'both', 'any',
        'other', 'another', 'same', 'many', 'much', 'few', 'less', 'very', 'really', 'actually', 'already', 'ever', 'even', 'also',
        'only', 'own', 'well', 'good', 'better', 'great', 'right', 'left', 'small', 'large',
        'fit', 'fits', 'use', 'uses', 'used', 'using', 'love', 'loves', 'together', 'busy', 'picks', 'pick', 'ideas', 'idea',
        'edition', 'range', 'ranges', 'feet', 'foot', 'pound', 'pounds', 'square', 'inch', 'inches',
        'feel', 'feels', 'face', 'faces', 'test', 'tests', 'turn', 'turns', 'keep', 'keeps', 'change', 'changes',
        'need', 'needs', 'move', 'moves', 'moving', 'work', 'works', 'working', 'run', 'runs', 'span', 'spans',
        'pair', 'pairs', 'leave', 'leaves', 'bring', 'brings', 'find', 'finds', 'help', 'helps', 'live', 'lives', 'life',
        'day', 'days', 'weeks', 'weekly', 'months', 'monthly', 'years', 'annual', 'yearly',
        'guide', 'guides', 'review', 'reviews', 'tip', 'tips', 'way', 'ways', 'step', 'steps', 'check', 'checks',
        'thing', 'things', 'tool', 'tools', 'different', 'people', 'users', 'user', 'team', 'teams', 'family', 'families',
        'get', 'getting', 'go', 'goes', 'going', 'put', 'puts', 'set', 'sets', 'see', 'sees', 'stay', 'stays', 'want', 'wants',
        'part', 'parts', 'real', 'come', 'comes', 'know', 'knows', 'build', 'builds', 'start', 'starts', 'stop', 'stops',
        'reach', 'reaches', 'drive', 'drives', 'hold', 'holds', 'miss', 'misses', 'fall', 'falls', 'climb', 'climbs', 'tops', 'worth', 'versus', 'vs',
        'fix', 'fixes', 'fixed', 'early', 'practice', 'minutes', 'minute', 'hour', 'hours', 'cut', 'cuts', 'giving',
        'choose', 'world', 'control', 'controls', 'delay', 'delays', 'data', 'digital', 'online',
        'color', 'colors', 'colour', 'colours', 'standout', 'tracking', 'watches', 'watch', 'free', 'printable', 'companies',
        'project', 'projects', 'sale', 'sales', 'forward', 'ins',
        'shape', 'shapes', 'activities', 'activity', 'building', 'buildings', 'game', 'games', 'walkthrough', 'walkthroughs',
        'longer', 'shorter', 'faster', 'slower', 'bigger', 'smaller', 'larger', 'higher', 'lower', 'worse', 'cheaper', 'easier', 'harder', 'newer', 'older',
        '2024', '2025', '2026', '2027', '2028',
        'january', 'february', 'march', 'april', 'june', 'july', 'august', 'september', 'october', 'november', 'december',
        'jan', 'feb', 'mar', 'apr', 'jun', 'jul', 'aug', 'sep', 'sept', 'oct', 'nov', 'dec',
    ];

    public static function normalizeDomain(?string $url): ?string
    {
        if (! is_string($url) || trim($url) === '') {
            return null;
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($host === '') {
            return null;
        }

        return preg_replace('/^www\./', '', $host) ?? $host;
    }

    /**
     * 判断给定 URL 的主域名是否命中指定域名表（精确或子域名匹配）。
     *
     * @param  list<string>  $domains
     */
    public static function matchesDomain(?string $url, array $domains): bool
    {
        $domain = self::normalizeDomain($url);
        if ($domain === null) {
            return false;
        }

        foreach ($domains as $candidate) {
            $norm = strtolower(trim($candidate));
            if ($norm === '') {
                continue;
            }
            $norm = preg_replace('/^www\./', '', $norm) ?? $norm;
            if ($domain === $norm || str_ends_with($domain, '.'.$norm)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 提取归一化且去停用词的标题 token 列表，支持业务侧注入同义词表与短语映射。
     *
     * @param  array<string, string>  $synonyms  小写词映射为规范词（如 ['boston' => 'celtics']）
     * @param  array<string, string>  $phraseReplacements  多词短语替换（如 ['golden state' => 'warriors']）
     * @param  list<string>  $extraStopwords  额外垂类停用词（小写）
     * @return list<string>
     */
    public static function tokens(
        string $title,
        array $synonyms = [],
        array $phraseReplacements = [],
        array $extraStopwords = [],
    ): array {
        $ascii = Str::ascii(str_replace(["\u{2018}", "\u{2019}", "'s", "'"], ["'", "'", '', ''], $title));
        // 先折叠千分位逗号（如 $1,700 -> $1700、1,048,575 -> 1048575），消灭 000/700 伪数字撞词
        $ascii = preg_replace('/(?<=\d),(?=\d{3}(?!\d))/', '', $ascii) ?? $ascii;
        // 仅在首词以小写开头时拆分漏空格词（保留 SharePoint/PowerShell 等品牌驼峰完整词元）
        $split = preg_replace(['/\b([a-z]{3,})([A-Z])/', '/(\.)([A-Z])/'], '$1 $2', $ascii) ?? $ascii;
        $lower = strtolower($split);

        if ($phraseReplacements !== []) {
            $lower = strtr($lower, array_change_key_case($phraseReplacements, CASE_LOWER));
        }

        $stopwordSet = array_flip(self::GENERIC_STOPWORDS);
        foreach ($extraStopwords as $sw) {
            $normSw = strtolower(trim($sw));
            if ($normSw !== '') {
                $stopwordSet[$normSw] = true;
            }
        }

        $synonymMap = $synonyms !== [] ? array_change_key_case($synonyms, CASE_LOWER) : [];

        $parts = preg_split('/[^a-z0-9]+/', $lower) ?: [];
        $tokens = [];

        foreach ($parts as $part) {
            if (strlen($part) < 2) {
                continue;
            }
            if (isset($synonymMap[$part])) {
                $mapped = strtolower(trim((string) $synonymMap[$part]));
                if ($mapped !== '') {
                    $tokens[$mapped] = true;
                }

                continue;
            }
            if (strlen($part) < 3 && ! ctype_digit($part)) {
                continue;
            }
            if (isset($stopwordSet[$part])) {
                continue;
            }
            $tokens[$part] = true;
        }

        return array_map('strval', array_keys($tokens));
    }

    /**
     * 计算两组 token 的交集与 Jaccard 相似度，并返回命中的共享词供业务层做二次规则判定。
     *
     * @param  list<string>  $a
     * @param  list<string>  $b
     * @return array{matched: bool, shared: int, jaccard: float, common: list<string>}
     */
    public static function similarity(array $a, array $b, int $minShared = 2, float $minJaccard = 0.14): array
    {
        if ($a === [] || $b === []) {
            return ['matched' => false, 'shared' => 0, 'jaccard' => 0.0, 'common' => []];
        }

        $common = array_values(array_intersect($a, $b));
        $shared = count($common);
        $union = count(array_unique(array_merge($a, $b)));
        $jaccard = $union > 0 ? $shared / $union : 0.0;

        return [
            'matched' => $shared >= $minShared && $jaccard >= $minJaccard,
            'shared' => $shared,
            'jaccard' => $jaccard,
            'common' => $common,
        ];
    }

    /**
     * 跨源/同源同事件判定（供宿主采集入队前与落库前双层调用，零垂类硬编码）：
     * - 折叠千分位数字并过滤通用停用词及可选 domain_tokens；
     * - 忽略 1–2 位榜单小数字对核心词交集的虚增，并对互斥数字+低重合实施负门控；
     * - URL slug 仅作同源域参考而不单独判重（消除同栏目列表/月报误并）。
     *
     * @param  array{
     *   source_title_a?: ?string,
     *   source_title_b?: ?string,
     *   source_url_a?: ?string,
     *   source_url_b?: ?string,
     *   synonyms?: array<string, string>,
     *   phrase_replacements?: array<string, string>,
     *   extra_stopwords?: list<string>,
     *   domain_tokens?: list<string>,
     * }  $opts
     * @return array{same_event: bool, score: float, shared: int, jaccard: float, overlap_coeff: float, common: list<string>, reason: string}
     */
    public static function isSameEvent(string $titleA, string $titleB, array $opts = []): array
    {
        $urlA = trim((string) ($opts['source_url_a'] ?? ''));
        $urlB = trim((string) ($opts['source_url_b'] ?? ''));
        if ($urlA !== '' && $urlB !== '') {
            $normA = \Inova\NovaRewrite\Support\UrlNormalizer::normalize($urlA);
            $normB = \Inova\NovaRewrite\Support\UrlNormalizer::normalize($urlB);
            if ($normA !== '' && $normA === $normB) {
                $core = self::coreTokens($titleA, $opts);

                return [
                    'same_event' => true,
                    'score' => 1.0,
                    'shared' => count($core),
                    'jaccard' => 1.0,
                    'overlap_coeff' => 1.0,
                    'common' => $core,
                    'reason' => 'same_url',
                ];
            }
        }

        $srcTitleA = trim((string) ($opts['source_title_a'] ?? ''));
        $srcTitleB = trim((string) ($opts['source_title_b'] ?? ''));

        // 连载/分卷序号互斥负门控：Chapter 4 vs 5、Part 1 vs 2、Episode 2 vs 3 直接判定不同事件
        if (self::hasSeriesIndexConflict(
            [$titleA, $srcTitleA, self::urlSlugText($urlA)],
            [$titleB, $srcTitleB, self::urlSlugText($urlB)]
        )) {
            return [
                'same_event' => false,
                'score' => 0.0,
                'shared' => 0,
                'jaccard' => 0.0,
                'overlap_coeff' => 0.0,
                'common' => [],
                'reason' => 'series_index_conflict',
            ];
        }

        $synonyms = (array) ($opts['synonyms'] ?? []);
        $phrases = (array) ($opts['phrase_replacements'] ?? []);
        $extraStop = array_merge(
            array_values((array) ($opts['extra_stopwords'] ?? [])),
            array_values((array) ($opts['domain_tokens'] ?? []))
        );

        $allA = self::tokens($titleA, $synonyms, $phrases, (array) ($opts['extra_stopwords'] ?? []));
        $allB = self::tokens($titleB, $synonyms, $phrases, (array) ($opts['extra_stopwords'] ?? []));
        $coreA = self::filterCoreTokens($allA, $extraStop);
        $coreB = self::filterCoreTokens($allB, $extraStop);

        $stats = self::pairMetrics($coreA, $coreB);
        $numsA = self::extractModelAndNumberTokens($titleA, $phrases, (array) ($opts['extra_stopwords'] ?? []));
        $numsB = self::extractModelAndNumberTokens($titleB, $phrases, (array) ($opts['extra_stopwords'] ?? []));
        // 相近数值（如 $350M vs $345M 误差 <= 15% 的非年份金额）不触发 numConflict 豁免；产品型号（如 11a vs 6、s25 vs s24）须精确匹配
        $numConflict = $numsA !== [] && $numsB !== [] && ! self::hasCompatibleNumbers($numsA, $numsB);

        $titleHit = ($stats['shared'] >= 3 && $stats['jaccard'] >= 0.27 && $stats['overlap_coeff'] >= 0.42)
            || ($stats['shared'] >= 2 && $stats['jaccard'] >= 0.40 && $stats['overlap_coeff'] >= 0.65 && ! $numConflict);

        if ($numConflict && $stats['jaccard'] < 0.50) {
            $titleHit = false;
        }

        if ($titleHit) {
            return [
                'same_event' => true,
                'score' => round(min(1.0, ($stats['jaccard'] * 0.65) + ($stats['overlap_coeff'] * 0.35)), 4),
                'shared' => $stats['shared'],
                'jaccard' => round($stats['jaccard'], 4),
                'overlap_coeff' => round($stats['overlap_coeff'], 4),
                'common' => $stats['common'],
                'reason' => 'title_match',
            ];
        }

        if ($srcTitleA !== '' && $srcTitleB !== '') {
            // 剥离相同的 "专栏/系列名:" 前缀（如 "The Nancy Meyers Project: ..." / "Power Automate: ..."），防系列连载误判同事件
            [$cmpSrcA, $cmpSrcB] = self::stripSharedColonSeriesPrefix($srcTitleA, $srcTitleB);
            $srcCoreA = self::coreTokens($cmpSrcA, $opts);
            $srcCoreB = self::coreTokens($cmpSrcB, $opts);
            $srcStats = self::pairMetrics($srcCoreA, $srcCoreB);
            $srcHit = ($srcStats['shared'] >= 3 && $srcStats['jaccard'] >= 0.50 && $srcStats['overlap_coeff'] >= 0.70)
                || ($srcStats['shared'] >= 4 && $srcStats['jaccard'] >= 0.40 && $srcStats['overlap_coeff'] >= 0.55)
                || ($srcStats['shared'] >= 4 && $srcStats['jaccard'] >= 0.35 && $srcStats['overlap_coeff'] >= 0.65);

            // 极短源题（<=3 核心词且 jaccard >= 0.60, ov >= 0.85）或共享 >= 2 个源题专名锚点时，只要改写题也有交集即判定同事件
            if (! $srcHit && $stats['shared'] >= 1) {
                $minSrc = min(count($srcCoreA), count($srcCoreB));
                if ($srcStats['shared'] >= 2 && $minSrc > 0 && $minSrc <= 3 && $srcStats['jaccard'] >= 0.60 && $srcStats['overlap_coeff'] >= 0.85) {
                    $srcHit = true;
                } elseif (count(self::sharedProperAnchors($cmpSrcA, $cmpSrcB, $extraStop)) >= 2) {
                    $srcHit = true;
                }
            }

            if ($srcHit) {
                return [
                    'same_event' => true,
                    'score' => round(min(1.0, ($srcStats['jaccard'] * 0.65) + ($srcStats['overlap_coeff'] * 0.35)), 4),
                    'shared' => $srcStats['shared'],
                    'jaccard' => round($srcStats['jaccard'], 4),
                    'overlap_coeff' => round($srcStats['overlap_coeff'], 4),
                    'common' => $srcStats['common'],
                    'reason' => 'source_title_match',
                ];
            }
        }

        return [
            'same_event' => false,
            'score' => round(min(1.0, ($stats['jaccard'] * 0.65) + ($stats['overlap_coeff'] * 0.35)), 4),
            'shared' => $stats['shared'],
            'jaccard' => round($stats['jaccard'], 4),
            'overlap_coeff' => round($stats['overlap_coeff'], 4),
            'common' => $stats['common'],
            'reason' => 'none',
        ];
    }

    /**
     * 生成稳定的轻量事件指纹（16 位 ASCII 十六进制，供宿主缓存锁与数据库索引使用）。
     *
     * @param  array{
     *   synonyms?: array<string, string>,
     *   phrase_replacements?: array<string, string>,
     *   extra_stopwords?: list<string>,
     *   domain_tokens?: list<string>,
     * }  $opts
     */
    public static function eventFingerprint(string $title, array $opts = []): string
    {
        $core = self::coreTokens($title, $opts);
        if ($core === []) {
            $core = self::tokens(
                $title,
                (array) ($opts['synonyms'] ?? []),
                (array) ($opts['phrase_replacements'] ?? []),
                (array) ($opts['extra_stopwords'] ?? [])
            );
        }
        if ($core === []) {
            return '';
        }

        sort($core, SORT_STRING);

        return substr(sha1(implode('|', array_slice($core, 0, 8))), 0, 16);
    }

    /**
     * @param  array<string, mixed>  $opts
     * @return list<string>
     */
    private static function coreTokens(string $title, array $opts): array
    {
        $extraStop = array_merge(
            array_values((array) ($opts['extra_stopwords'] ?? [])),
            array_values((array) ($opts['domain_tokens'] ?? []))
        );
        $toks = self::tokens(
            $title,
            (array) ($opts['synonyms'] ?? []),
            (array) ($opts['phrase_replacements'] ?? [])
        );

        return self::filterCoreTokens($toks, $extraStop);
    }

    /**
     * @param  list<string>  $tokens
     * @param  list<string>  $extraStop
     * @return list<string>
     */
    private static function filterCoreTokens(array $tokens, array $extraStop): array
    {
        $drop = [];
        foreach ($extraStop as $w) {
            $norm = strtolower(trim((string) $w));
            if ($norm !== '') {
                $drop[$norm] = true;
            }
        }

        $out = [];
        foreach ($tokens as $t) {
            if (isset($drop[$t])) {
                continue;
            }
            if (preg_match('/^\d{1,2}$/', $t) === 1) {
                continue;
            }
            $out[] = $t;
        }

        return $out;
    }

    /**
     * @param  list<string>  $a
     * @param  list<string>  $b
     * @return array{shared: int, jaccard: float, overlap_coeff: float, common: list<string>}
     */
    private static function pairMetrics(array $a, array $b): array
    {
        if ($a === [] || $b === []) {
            return ['shared' => 0, 'jaccard' => 0.0, 'overlap_coeff' => 0.0, 'common' => []];
        }

        $common = array_values(array_intersect($a, $b));
        $shared = count($common);
        $union = count(array_unique(array_merge($a, $b)));
        $minLen = min(count($a), count($b));

        return [
            'shared' => $shared,
            'jaccard' => $union > 0 ? $shared / $union : 0.0,
            'overlap_coeff' => $minLen > 0 ? $shared / $minLen : 0.0,
            'common' => $common,
        ];
    }

    /** @return array{0: string, 1: string} */
    private static function stripSharedColonSeriesPrefix(string $a, string $b): array
    {
        if (! str_contains($a, ':') || ! str_contains($b, ':')) {
            return [$a, $b];
        }

        [$prefixA, $restA] = explode(':', $a, 2);
        [$prefixB, $restB] = explode(':', $b, 2);
        $normA = strtolower(trim((string) preg_replace('/\s+/', ' ', $prefixA)));
        $normB = strtolower(trim((string) preg_replace('/\s+/', ' ', $prefixB)));

        if ($normA !== '' && $normA === $normB && trim($restA) !== '' && trim($restB) !== '') {
            return [trim($restA), trim($restB)];
        }

        return [$a, $b];
    }

    /**
     * @param  list<string>  $textsA
     * @param  list<string>  $textsB
     */
    private static function hasSeriesIndexConflict(array $textsA, array $textsB): bool
    {
        $mapA = self::extractSeriesIndices($textsA);
        $mapB = self::extractSeriesIndices($textsB);
        if ($mapA === [] || $mapB === []) {
            return false;
        }

        foreach ($mapA as $label => $valsA) {
            if (! isset($mapB[$label])) {
                continue;
            }
            if (array_intersect($valsA, $mapB[$label]) === []) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $texts
     * @return array<string, list<int>>
     */
    private static function extractSeriesIndices(array $texts): array
    {
        $aliases = ['pt' => 'part', 'ch' => 'chapter', 'ep' => 'episode', 'volume' => 'vol'];
        $roman = ['I' => 1, 'II' => 2, 'III' => 3, 'IV' => 4, 'V' => 5, 'VI' => 6, 'VII' => 7, 'VIII' => 8, 'IX' => 9, 'X' => 10];
        $out = [];

        foreach ($texts as $text) {
            if (trim($text) === '') {
                continue;
            }
            if (preg_match_all('/\b(part|pt|chapter|ch|episode|ep|vol|volume|week|day|round|stage|season|level|step)\s*[:#.-]?\s*(\d+)\b/i', $text, $m, PREG_SET_ORDER)) {
                foreach ($m as $hit) {
                    $label = strtolower($hit[1]);
                    $label = $aliases[$label] ?? $label;
                    $out[$label][] = (int) $hit[2];
                }
            }
            if (preg_match_all('/\b(Part|Chapter|Episode|Vol|Volume)\s+(II|III|IV|V|VI|VII|VIII|IX|X)\b/', $text, $rm, PREG_SET_ORDER)) {
                foreach ($rm as $hit) {
                    $label = strtolower($hit[1]);
                    $label = $aliases[$label] ?? $label;
                    $out[$label][] = $roman[$hit[2]];
                }
            }
        }

        foreach ($out as $k => $vals) {
            $out[$k] = array_values(array_unique($vals));
        }

        return $out;
    }

    private static function urlSlugText(string $url): string
    {
        if ($url === '') {
            return '';
        }
        $path = (string) parse_url($url, PHP_URL_PATH);

        return str_replace(['/', '-', '_'], ' ', $path);
    }

    /**
     * 提取标题中的纯数字与字母数字型号词（如 "6"、"11a"、"s25"、"m4"），忽略年份与序数词。
     *
     * @param  array<string, string>  $phraseReplacements
     * @param  list<string>  $extraStopwords
     * @return list<string>
     */
    private static function extractModelAndNumberTokens(string $title, array $phraseReplacements = [], array $extraStopwords = []): array
    {
        $ascii = Str::ascii(str_replace(["\u{2018}", "\u{2019}", "'s", "'"], ["'", "'", '', ''], $title));
        $ascii = preg_replace('/(?<=\d),(?=\d{3}(?!\d))/', '', $ascii) ?? $ascii;
        $split = preg_replace(['/\b([a-z]{3,})([A-Z])/', '/(\.)([A-Z])/'], '$1 $2', $ascii) ?? $ascii;
        $lower = strtolower($split);
        if ($phraseReplacements !== []) {
            $lower = strtr($lower, array_change_key_case($phraseReplacements, CASE_LOWER));
        }

        $stop = array_flip(array_merge(self::GENERIC_STOPWORDS, array_map('strtolower', $extraStopwords)));
        preg_match_all('/\b(?:\d+|[a-z]{1,3}\d+[a-z]?|\d+[a-z]{1,3})\b/', $lower, $matches);
        $tokens = [];
        foreach ($matches[0] as $part) {
            if (isset($stop[$part])) {
                continue;
            }
            if (preg_match('/^\d+(?:st|nd|rd|th)$/', $part) === 1) {
                continue;
            }
            if (ctype_digit($part)) {
                $val = (int) $part;
                if ($val >= 1900 && $val <= 2099) {
                    continue;
                }
            }
            $tokens[] = $part;
        }

        return array_values(array_unique($tokens));
    }

    /**
     * @param  list<string>  $numsA
     * @param  list<string>  $numsB
     */
    private static function hasCompatibleNumbers(array $numsA, array $numsB, float $tolerance = 0.15): bool
    {
        if (array_intersect($numsA, $numsB) !== []) {
            return true;
        }

        foreach ($numsA as $a) {
            if (! ctype_digit($a)) {
                continue;
            }
            $va = (int) $a;
            if ($va < 10 || ($va >= 1900 && $va <= 2099)) {
                continue;
            }
            foreach ($numsB as $b) {
                if (! ctype_digit($b)) {
                    continue;
                }
                $vb = (int) $b;
                if ($vb < 10 || ($vb >= 1900 && $vb <= 2099)) {
                    continue;
                }
                if ((abs($va - $vb) / max($va, $vb)) <= $tolerance) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * 提取两个源标题共有的首字母大写专名锚点（用于捕捉跨改写换皮的同一人物/机构事件）。
     *
     * @param  list<string>  $extraStop
     * @return list<string>
     */
    private static function sharedProperAnchors(string $titleA, string $titleB, array $extraStop = []): array
    {
        $stop = array_flip(array_merge(self::GENERIC_STOPWORDS, array_map('strtolower', $extraStop)));
        $extract = static function (string $t) use ($stop): array {
            $ascii = Str::ascii(str_replace(["\u{2018}", "\u{2019}", "'s", "'"], ["'", "'", '', ''], $t));
            preg_match_all('/\b[A-Z][a-z]{3,}\b/u', $ascii, $m);
            $anchors = [];
            foreach ($m[0] as $word) {
                $low = strtolower($word);
                if (! isset($stop[$low])) {
                    $anchors[$low] = true;
                }
            }

            return array_keys($anchors);
        };

        return array_values(array_intersect($extract($titleA), $extract($titleB)));
    }
}
