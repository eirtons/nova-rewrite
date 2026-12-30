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
        $split = preg_replace(['/([a-z]{3,})([A-Z])/', '/(\.)([A-Z])/'], '$1 $2', $ascii) ?? $ascii;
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
}
