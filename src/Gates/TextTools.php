<?php

namespace Inova\NovaRewrite\Gates;

class TextTools
{
    /** 块级闭合标签补换行后再剥标签，防止 H2 或表格单元格粘连 */
    public static function blockPlainText(string $html): string
    {
        $withBreaks = (string) preg_replace(
            '#</(?:h[1-6]|p|li|td|th|tr|blockquote|aside|div)>|<br\s*/?>#i',
            "$0\n",
            $html
        );
        $plain = html_entity_decode(strip_tags(str_replace('>', '> ', $withBreaks)), ENT_QUOTES | ENT_HTML5);
        $plain = (string) preg_replace("/[ \t]+/u", ' ', $plain);
        $plain = (string) preg_replace("/[ \t]*\R[ \t]*/u", "\n", $plain);
        $plain = (string) preg_replace("/\n{2,}/u", "\n", $plain);

        return trim($plain);
    }

    /** 剔除 <table> 与 <figure>，仅保留叙事正文（用于单篇自重复与归因密度检测） */
    public static function narrativeHtml(string $html): string
    {
        return (string) preg_replace('#<figure\b.*?</figure>|<table\b.*?</table>#is', ' ', $html);
    }

    /**
     * 统一正文词数口径（以字母开头的连续词，含 ' ’ -；与 str_word_count 区分，避免数字与连字符跨环节口径不一致）。
     */
    public static function wordCount(string $html): int
    {
        return (int) preg_match_all("/(?<![A-Za-z0-9])[A-Za-z][A-Za-z0-9'’-]*/u", self::blockPlainText($html));
    }

    /** 剥离双引号直接引语（供第一人称实测检测防误杀直接引语） */
    public static function stripQuotedSpans(string $text): string
    {
        $normalized = str_replace(['“', '”', '‘', '’'], ['"', '"', "'", "'"], $text);

        return (string) preg_replace('/"[^"]{4,500}"/u', ' ', $normalized);
    }

    /** 剥离同时出现在参考文本中的双引号直接引语（自动引语豁免） */
    public static function stripMatchingQuotes(string $text, string $reference): string
    {
        $normText = str_replace(['“', '”', '‘', '’'], ['"', '"', "'", "'"], $text);
        $refNorm = mb_strtolower(str_replace(['“', '”', '‘', '’'], ['"', '"', "'", "'"], $reference));

        return (string) preg_replace_callback('/"([^"]{12,350})"/u', function (array $m) use ($refNorm): string {
            $core = trim(rtrim(mb_strtolower($m[1]), '.,;:!?'));
            if ($core !== '' && str_contains($refNorm, $core)) {
                return ' ';
            }

            return $m[0];
        }, $normText);
    }

    /**
     * @param  list<string>  $exemptPhrases
     * @return array<int, string>
     */
    public static function words(string $text, array $exemptPhrases = []): array
    {
        $plain = mb_strtolower(str_replace('’', "'", self::blockPlainText($text)));

        foreach ($exemptPhrases as $i => $phrase) {
            if ($phrase !== '') {
                $plain = str_ireplace($phrase, " _exempt{$i}_ ", $plain);
            }
        }

        // 支持完整 Unicode 字母（重音地名/人名）与撇号词，避免截断分词
        preg_match_all('/[\p{L}\p{N}_]+(?:\'[\p{L}]+)?/u', $plain, $m);

        return $m[0];
    }

    /** @return array<string, true> */
    public static function shingles(array $words, int $n): array
    {
        $total = count($words);
        if ($total < $n) {
            return [];
        }
        $out = [];
        for ($i = 0; $i <= $total - $n; $i++) {
            $out[implode(' ', array_slice($words, $i, $n))] = true;
        }

        return $out;
    }

    /**
     * 统计单篇叙事正文（剔除 <table>）中的 8-gram 重复频次，专抓跨段复读。
     *
     * @param  list<string>  $exemptPhrases
     * @return array{max_count: int, phrase: string, repeated: array<string, int>}
     */
    public static function repeat8Gram(string $bodyHtml, int $minCount = 3, array $exemptPhrases = []): array
    {
        $words = self::words(self::narrativeHtml($bodyHtml), $exemptPhrases);
        $total = count($words);
        if ($total < 8) {
            return ['max_count' => 0, 'phrase' => '', 'repeated' => []];
        }

        $counts = [];
        for ($i = 0; $i <= $total - 8; $i++) {
            $gram = implode(' ', array_slice($words, $i, 8));
            $counts[$gram] = ($counts[$gram] ?? 0) + 1;
        }

        $repeated = array_filter($counts, fn (int $c) => $c >= $minCount);
        arsort($repeated);
        $topPhrase = (string) (array_key_first($repeated) ?? '');
        $maxCount = $counts !== [] ? max($counts) : 0;

        return [
            'max_count' => $maxCount,
            'phrase' => $topPhrase,
            'repeated' => array_slice($repeated, 0, 5, true),
        ];
    }

    /** @return array<int, string> */
    public static function sentences(string $html): array
    {
        $plain = self::blockPlainText($html);
        if ($plain === '') {
            return [];
        }

        $sentences = [];
        foreach (preg_split('/\R+/u', $plain) ?: [] as $block) {
            $block = trim($block);
            if ($block === '') {
                continue;
            }
            foreach (preg_split('/(?<=[.!?])\s+(?=[A-Z0-9"“])/', $block) ?: [] as $s) {
                $s = trim($s);
                if (str_word_count($s) >= 6) {
                    $sentences[] = $s;
                }
            }
        }

        return $sentences;
    }

    /** @return array<int, string> */
    public static function paragraphs(string $html): array
    {
        preg_match_all('#<p\b[^>]*>(.*?)</p>#is', $html, $m);

        return array_values(array_filter(array_map(
            fn ($p) => trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($p), ENT_QUOTES | ENT_HTML5))),
            $m[1] ?? []
        )));
    }
}
