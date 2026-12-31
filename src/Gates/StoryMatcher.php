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
        // 型号/版本数字冲突不得被高 Jaccard 豁免；15% 容差仅限同量纲金额/比例/物理量
        $modelConflict = ($numsA['models'] !== [] && $numsB['models'] !== []
            && array_intersect($numsA['models'], $numsB['models']) === [])
            || self::hasHardQuantityConflict($numsA['quantities'], $numsB['quantities']);
        $hasNumsA = $numsA['models'] !== [] || $numsA['quantities'] !== [];
        $hasNumsB = $numsB['models'] !== [] || $numsB['quantities'] !== [];
        $numConflict = $modelConflict
            || ($hasNumsA && $hasNumsB && ! self::hasCompatibleNumbers($numsA, $numsB));

        $cmpSrcA = '';
        $cmpSrcB = '';
        $srcModelConflict = false;
        $srcNumConflict = false;
        if ($srcTitleA !== '' && $srcTitleB !== '') {
            // 剥离相同的 "专栏/系列名:" 前缀（如 "The Nancy Meyers Project: ..." / "Power Automate: ..."），防系列连载误判同事件
            [$cmpSrcA, $cmpSrcB] = self::stripSharedColonSeriesPrefix($srcTitleA, $srcTitleB);
            $srcNumsA = self::extractModelAndNumberTokens($cmpSrcA, $phrases, (array) ($opts['extra_stopwords'] ?? []));
            $srcNumsB = self::extractModelAndNumberTokens($cmpSrcB, $phrases, (array) ($opts['extra_stopwords'] ?? []));
            $srcModelConflict = ($srcNumsA['models'] !== [] && $srcNumsB['models'] !== []
                && array_intersect($srcNumsA['models'], $srcNumsB['models']) === [])
                || self::hasHardQuantityConflict($srcNumsA['quantities'], $srcNumsB['quantities']);
            $srcHasNumsA = $srcNumsA['models'] !== [] || $srcNumsA['quantities'] !== [];
            $srcHasNumsB = $srcNumsB['models'] !== [] || $srcNumsB['quantities'] !== [];
            $srcNumConflict = $srcModelConflict
                || ($srcHasNumsA && $srcHasNumsB && ! self::hasCompatibleNumbers($srcNumsA, $srcNumsB));
        }

        $titleHit = ($stats['shared'] >= 3 && $stats['jaccard'] >= 0.27 && $stats['overlap_coeff'] >= 0.42)
            || ($stats['shared'] >= 2 && $stats['jaccard'] >= 0.40 && $stats['overlap_coeff'] >= 0.65 && ! $numConflict);

        if ($modelConflict || $srcModelConflict || ($numConflict && $stats['jaccard'] < 0.50)) {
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

            if ($modelConflict || $srcModelConflict || $srcNumConflict) {
                $srcHit = false;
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
            if (preg_match_all('/\b(part|pt|chapter|ch|episode|ep|vol|volume|week|day|round|stage|phase|act|season|level|step)\s*[:#.-]?\s*(\d+)\b/i', $text, $m, PREG_SET_ORDER)) {
                foreach ($m as $hit) {
                    $label = strtolower($hit[1]);
                    $label = $aliases[$label] ?? $label;
                    $out[$label][] = (int) $hit[2];
                }
            }
            if (preg_match_all('/\b(Part|Pt|Chapter|Ch|Episode|Ep|Vol|Volume|Phase|Stage|Round|Act)\.?\s+(I|II|III|IV|V|VI|VII|VIII|IX|X)\b(?![\'’])/u', $text, $rm, PREG_SET_ORDER)) {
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
     * 分离提取标题中的「带明确金额/比例/量纲的数值」与「裸型号/版本号词元」，忽略年份与序数词。
     *
     * @param  array<string, string>  $phraseReplacements
     * @param  list<string>  $extraStopwords
     * @return array{models: list<string>, quantities: list<array{dim: string, value: float}>}
     */
    private static function extractModelAndNumberTokens(string $title, array $phraseReplacements = [], array $extraStopwords = []): array
    {
        // 在 Str::ascii 折叠前保护常见非 ASCII 货币符号，避免 £/€/¥ 被转写丢量纲
        $preserved = str_replace(['£', '€', '¥'], [' GBP ', ' EUR ', ' JPY '], $title);
        $ascii = Str::ascii(str_replace(["\u{2018}", "\u{2019}", "'s", "'"], ["'", "'", '', ''], $preserved));
        $ascii = preg_replace('/(?<=\d),(?=\d{3}(?!\d))/', '', $ascii) ?? $ascii;
        $split = preg_replace(['/\b([a-z]{3,})([A-Z])/', '/(\.)([A-Z])/'], '$1 $2', $ascii) ?? $ascii;
        $lower = strtolower($split);
        if ($phraseReplacements !== []) {
            $lower = strtr($lower, array_change_key_case($phraseReplacements, CASE_LOWER));
        }

        $scaleMultipliers = [
            'k' => 1e3,
            'thousand' => 1e3,
            'm' => 1e6,
            'mn' => 1e6,
            'million' => 1e6,
            'b' => 1e9,
            'bn' => 1e9,
            'billion' => 1e9,
            't' => 1e12,
            'tn' => 1e12,
            'trillion' => 1e12,
        ];
        $currencyMap = [
            '$' => 'usd', 'usd' => 'usd', 'dollar' => 'usd', 'dollars' => 'usd',
            'gbp' => 'gbp', 'pound' => 'gbp', 'pounds' => 'gbp',
            'eur' => 'eur', 'euro' => 'eur', 'euros' => 'eur',
            'jpy' => 'jpy', 'yen' => 'jpy',
            'cad' => 'cad', 'aud' => 'aud',
        ];
        $unitMap = [
            'km' => ['length:m', 1000.0], 'kilometer' => ['length:m', 1000.0], 'kilometers' => ['length:m', 1000.0],
            'kilometre' => ['length:m', 1000.0], 'kilometres' => ['length:m', 1000.0],
            'cm' => ['length:m', 0.01], 'mm' => ['length:m', 0.001],
            'mi' => ['length:mi', 1.0], 'mile' => ['length:mi', 1.0], 'miles' => ['length:mi', 1.0],
            'ft' => ['length:ft', 1.0], 'foot' => ['length:ft', 1.0], 'feet' => ['length:ft', 1.0],
            'inch' => ['length:in', 1.0], 'inches' => ['length:in', 1.0],
            'sqft' => ['area:sqft', 1.0], 'sq ft' => ['area:sqft', 1.0], 'square foot' => ['area:sqft', 1.0], 'square feet' => ['area:sqft', 1.0],
            'kg' => ['mass:kg', 1.0], 'kilogram' => ['mass:kg', 1.0], 'kilograms' => ['mass:kg', 1.0],
            'lb' => ['mass:lb', 1.0], 'lbs' => ['mass:lb', 1.0],
            'oz' => ['mass:oz', 1.0], 'ounce' => ['mass:oz', 1.0], 'ounces' => ['mass:oz', 1.0],
            'wh' => ['energy:wh', 1.0], 'kwh' => ['energy:wh', 1e3], 'mwh' => ['energy:wh', 1e6], 'gwh' => ['energy:wh', 1e9],
            'watt' => ['power:w', 1.0], 'watts' => ['power:w', 1.0], 'kw' => ['power:w', 1e3], 'mw' => ['power:w', 1e6], 'gw' => ['power:w', 1e9],
            'mph' => ['speed:mph', 1.0], 'kmh' => ['speed:kmh', 1.0], 'kph' => ['speed:kmh', 1.0], 'km/h' => ['speed:kmh', 1.0],
            'mah' => ['charge:mah', 1.0], 'volt' => ['voltage:v', 1.0], 'volts' => ['voltage:v', 1.0],
            'amp' => ['current:a', 1.0], 'amps' => ['current:a', 1.0],
            'hz' => ['freq:hz', 1.0], 'khz' => ['freq:hz', 1e3], 'mhz' => ['freq:hz', 1e6], 'ghz' => ['freq:hz', 1e9],
            'kb' => ['data:b', 1e3], 'mb' => ['data:b', 1e6], 'gb' => ['data:b', 1e9], 'tb' => ['data:b', 1e12],
            'mbps' => ['rate:mbps', 1.0], 'gbps' => ['rate:mbps', 1e3],
            'mpg' => ['eff:mpg', 1.0], 'hp' => ['power:hp', 1.0], 'horsepower' => ['power:hp', 1.0],
            'psi' => ['pressure:psi', 1.0],
            'acre' => ['area:acre', 1.0], 'acres' => ['area:acre', 1.0], 'hectare' => ['area:ha', 1.0], 'hectares' => ['area:ha', 1.0],
            'gallon' => ['vol:gal', 1.0], 'gallons' => ['vol:gal', 1.0], 'liter' => ['vol:l', 1.0], 'liters' => ['vol:l', 1.0], 'litre' => ['vol:l', 1.0], 'litres' => ['vol:l', 1.0],
            'sec' => ['time:sec', 1.0], 'secs' => ['time:sec', 1.0], 'second' => ['time:sec', 1.0], 'seconds' => ['time:sec', 1.0],
            'min' => ['time:min', 1.0], 'mins' => ['time:min', 1.0], 'minute' => ['time:min', 1.0], 'minutes' => ['time:min', 1.0],
            'hr' => ['time:hour', 1.0], 'hrs' => ['time:hour', 1.0], 'hour' => ['time:hour', 1.0], 'hours' => ['time:hour', 1.0],
            'day' => ['time:day', 1.0], 'days' => ['time:day', 1.0],
            'week' => ['time:week', 1.0], 'weeks' => ['time:week', 1.0],
            'month' => ['time:month', 1.0], 'months' => ['time:month', 1.0],
            'yr' => ['time:year', 1.0], 'yrs' => ['time:year', 1.0], 'year' => ['time:year', 1.0], 'years' => ['time:year', 1.0],
        ];

        $quantities = [];
        $masked = $lower;

        // 1a. 前置货币金额：$350M / $345 Million / $1.2B / GBP 50 / EUR 120 million
        $masked = (string) preg_replace_callback(
            '/(?:(?<![a-z0-9])(\$)|\b(usd|gbp|eur|jpy|cad|aud))\s*(\d+(?:\.\d+)?)\s*(k|thousand|m|mn|million|b|bn|billion|t|tn|trillion)?\b/i',
            static function (array $m) use (&$quantities, $currencyMap, $scaleMultipliers): string {
                $curRaw = strtolower($m[1] !== '' ? $m[1] : $m[2]);
                $cur = $currencyMap[$curRaw] ?? $curRaw;
                $scale = strtolower($m[4] ?? '');
                $mult = $scale !== '' ? ($scaleMultipliers[$scale] ?? 1.0) : 1.0;
                $quantities[] = ['dim' => 'currency:'.$cur, 'value' => ((float) $m[3]) * $mult];

                return ' ';
            },
            $masked
        );

        // 1b. 后置货币金额：350 million dollars / 50 pounds / 100 euros
        $masked = (string) preg_replace_callback(
            '/\b(\d+(?:\.\d+)?)\s*(k|thousand|m|mn|million|b|bn|billion|t|tn|trillion)?\s*(dollars?|usd|pounds?|gbp|euros?|eur|yen|jpy)\b/i',
            static function (array $m) use (&$quantities, $currencyMap, $scaleMultipliers): string {
                $cur = $currencyMap[strtolower($m[3])] ?? strtolower($m[3]);
                $scale = strtolower($m[2] ?? '');
                $mult = $scale !== '' ? ($scaleMultipliers[$scale] ?? 1.0) : 1.0;
                $quantities[] = ['dim' => 'currency:'.$cur, 'value' => ((float) $m[1]) * $mult];

                return ' ';
            },
            $masked
        );

        // 2. 比例：73% / 12.5 percent / 30 pct
        $masked = (string) preg_replace_callback(
            '/\b(\d+(?:\.\d+)?)\s*(%|percent\b|pct\b)/i',
            static function (array $m) use (&$quantities): string {
                $quantities[] = ['dim' => 'percent', 'value' => (float) $m[1]];

                return ' ';
            },
            $masked
        );

        // 3. 无货币符号但带明确量级后缀：350m / 345m / 350 million / 1.2b / 1.25 billion / 500k（避开 4k/8k 分辨率、7b/70b 模型参数与 3M/4M 单字公司或型号词）
        $masked = (string) preg_replace_callback(
            '/\b(?:(\d+(?:\.\d+)?)\s*(thousand|mn|million|bn|billion|tn|trillion)|(\d+\.\d+|[1-9]\d+)(m)|([1-9]\d+)(k)|(\d+\.\d+|[1-9]\d{2,})(b))\b/i',
            static function (array $m) use (&$quantities, $scaleMultipliers): string {
                if ($m[1] !== '') {
                    $num = (float) $m[1];
                    $scale = strtolower($m[2]);
                } elseif ($m[3] !== '') {
                    $num = (float) $m[3];
                    $scale = strtolower($m[4]);
                } elseif ($m[5] !== '') {
                    $num = (float) $m[5];
                    $scale = strtolower($m[6]);
                } else {
                    $num = (float) $m[7];
                    $scale = strtolower($m[8]);
                }
                $quantities[] = ['dim' => 'scale', 'value' => $num * ($scaleMultipliers[$scale] ?? 1.0)];

                return ' ';
            },
            $masked
        );

        // 4. 明确物理/计量单位（绝不收裸 a/g/s/t/v/w 与介词 in，防误吞 9a/5g/Windows 10 in 2026）
        $masked = (string) preg_replace_callback(
            '/\b(\d+(?:\.\d+)?)\s*(square\s+feet|square\s+foot|sq\s+ft|sqft|kilometers?|kilometres?|km\/h|kmh|kph|km|cm|mm|miles?|mi|feet|foot|ft|inch(?:es)?|kilograms?|kg|lbs?|ounces?|oz|gwh|mwh|kwh|wh|watts?|gw|mw|kw|mph|mah|volts?|amps?|ghz|mhz|khz|hz|tb|gb|mb|kb|gbps|mbps|mpg|horsepower|hp|psi|acres?|hectares?|gallons?|liters?|litres?|seconds?|secs?|minutes?|mins?|hours?|hrs?|days?|weeks?|months?|years?|yrs?)\b/i',
            static function (array $m) use (&$quantities, $unitMap): string {
                $unit = (string) preg_replace('/\s+/', ' ', strtolower(trim($m[2])));
                if (isset($unitMap[$unit])) {
                    [$dim, $mult] = $unitMap[$unit];
                    $quantities[] = ['dim' => $dim, 'value' => ((float) $m[1]) * $mult];
                }

                return ' ';
            },
            $masked
        );

        // 5. 剩余纯数字/版本号/字母数字型号词（如 16、15、9a、9、10、11、4070、4080、5.1、s25、m4）
        $stop = array_flip(array_merge(self::GENERIC_STOPWORDS, array_map('strtolower', $extraStopwords)));
        preg_match_all('/\b(?:\d+(?:\.\d+)+|\d+|[a-z]{1,3}\d+[a-z]?|\d+[a-z]{1,3})\b/', $masked, $matches);
        $models = [];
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
            $models[] = $part;
        }

        return [
            'models' => array_values(array_unique($models)),
            'quantities' => $quantities,
        ];
    }

    /**
     * 比较两组标题数值/型号画像是否兼容：
     * - 型号/版本号必须精确一致，绝不套 15% 容差；
     * - 15% 容差仅限同量纲金额/比例/物理量。
     *
     * @param  array{models: list<string>, quantities: list<array{dim: string, value: float}>}  $numsA
     * @param  array{models: list<string>, quantities: list<array{dim: string, value: float}>}  $numsB
     */
    private static function hasCompatibleNumbers(array $numsA, array $numsB, float $tolerance = 0.15): bool
    {
        $hasModelA = $numsA['models'] !== [];
        $hasModelB = $numsB['models'] !== [];
        if ($hasModelA && $hasModelB) {
            if (array_intersect($numsA['models'], $numsB['models']) === []) {
                return false;
            }
            if ($numsA['quantities'] === [] || $numsB['quantities'] === []) {
                return true;
            }
        }

        $hasQtyA = $numsA['quantities'] !== [];
        $hasQtyB = $numsB['quantities'] !== [];
        if ($hasQtyA && $hasQtyB) {
            foreach ($numsA['quantities'] as $qa) {
                foreach ($numsB['quantities'] as $qb) {
                    $sameOrComparableDim = $qa['dim'] === $qb['dim']
                        || ($qa['dim'] === 'scale' && str_starts_with($qb['dim'], 'currency:'))
                        || ($qb['dim'] === 'scale' && str_starts_with($qa['dim'], 'currency:'));
                    if (! $sameOrComparableDim) {
                        continue;
                    }
                    $maxAbs = max(abs($qa['value']), abs($qb['value']));
                    if ($maxAbs == 0.0 || (abs($qa['value'] - $qb['value']) / $maxAbs) <= $tolerance) {
                        return true;
                    }
                }
            }

            return false;
        }

        return false;
    }

    /**
     * 判断两组明确带量纲数值是否存在跨币种（如 USD vs EUR）或同量纲跨数量级（>=10 倍，如 $350M vs $345K）硬冲突。
     * 不同维度（如 $2,000 与 5%、$350M 与 350 million、300 miles 与 480 km）不判硬冲突。
     *
     * @param  list<array{dim: string, value: float}>  $qtyA
     * @param  list<array{dim: string, value: float}>  $qtyB
     */
    private static function hasHardQuantityConflict(array $qtyA, array $qtyB): bool
    {
        if ($qtyA === [] || $qtyB === []) {
            return false;
        }

        // 1. 两侧均显式给出币种且无任何共有币种（如 $350M vs €345M）→ 硬冲突
        $currenciesA = [];
        foreach ($qtyA as $qa) {
            if (str_starts_with($qa['dim'], 'currency:')) {
                $currenciesA[$qa['dim']] = true;
            }
        }
        $currenciesB = [];
        foreach ($qtyB as $qb) {
            if (str_starts_with($qb['dim'], 'currency:')) {
                $currenciesB[$qb['dim']] = true;
            }
        }
        if ($currenciesA !== [] && $currenciesB !== [] && array_intersect_key($currenciesA, $currenciesB) === []) {
            return true;
        }

        // 2. 两侧共有同一量纲时，检查该量纲是否全部相差 >= 10 倍（如 $350M vs $345K）
        $byDimA = [];
        foreach ($qtyA as $qa) {
            $byDimA[$qa['dim']][] = abs($qa['value']);
        }
        $byDimB = [];
        foreach ($qtyB as $qb) {
            $byDimB[$qb['dim']][] = abs($qb['value']);
        }

        foreach (array_intersect(array_keys($byDimA), array_keys($byDimB)) as $sharedDim) {
            $hasReasonablePair = false;
            foreach ($byDimA[$sharedDim] as $a) {
                foreach ($byDimB[$sharedDim] as $b) {
                    if ($a == 0.0 && $b == 0.0) {
                        $hasReasonablePair = true;
                        break 2;
                    }
                    if ($a > 0.0 && $b > 0.0 && (max($a, $b) / min($a, $b)) < 10.0) {
                        $hasReasonablePair = true;
                        break 2;
                    }
                }
            }
            if (! $hasReasonablePair) {
                return true;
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
