<?php

namespace Inova\NovaRewrite\Gates;

class TitleSimilarity
{
    /** @param  iterable<string>  $titles */
    public static function closest(string $title, iterable $titles, float $threshold): ?string
    {
        $normTitle = self::normalize($title);
        $len = strlen($normTitle);
        if ($len === 0) {
            return null;
        }
        $titleWords = self::wordSet($normTitle);

        foreach ($titles as $other) {
            $candidate = self::normalize((string) $other);
            $otherLen = strlen($candidate);
            if ($otherLen === 0) {
                continue;
            }
            if ($candidate === $normTitle) {
                return (string) $other;
            }

            // 综合词级 Jaccard 与字符 similar_text 取较大值，防止同词换序逃逸查重
            $candWords = self::wordSet($candidate);
            $union = count($titleWords + $candWords);
            $jaccardPct = $union > 0 ? (count(array_intersect_key($titleWords, $candWords)) / $union) * 100.0 : 0.0;
            if ($jaccardPct >= $threshold) {
                return (string) $other;
            }

            $total = $len + $otherLen;
            if ((200.0 * min($len, $otherLen) / $total) < $threshold) {
                continue;
            }

            similar_text($candidate, $normTitle, $percent);
            if ($percent >= $threshold) {
                return (string) $other;
            }
        }

        return null;
    }

    private static function normalize(string $title): string
    {
        $clean = mb_strtolower(trim(html_entity_decode(strip_tags($title), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        $clean = (string) preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $clean);

        return trim((string) preg_replace('/\s+/u', ' ', $clean));
    }

    /** @return array<string, true> */
    private static function wordSet(string $normalized): array
    {
        $out = [];
        foreach (explode(' ', $normalized) as $w) {
            if (mb_strlen($w) >= 2) {
                $out[$w] = true;
            }
        }

        return $out;
    }
}
