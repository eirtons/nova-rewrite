<?php

namespace Inova\NovaRewrite\Gates;

class TitleSimilarity
{
    /** @param  iterable<string>  $titles */
    public static function closest(string $title, iterable $titles, float $threshold): ?string
    {
        $title = mb_strtolower($title);
        $len = strlen($title);
        if ($len === 0) {
            return null;
        }
        $freq = count_chars($title, 1);

        foreach ($titles as $other) {
            $candidate = mb_strtolower((string) $other);
            $otherLen = strlen($candidate);
            $total = $len + $otherLen;

            if ($total === 0 || (200.0 * min($len, $otherLen) / $total) < $threshold) {
                continue;
            }

            $upperMatch = 0;
            foreach (count_chars($candidate, 1) as $byte => $count) {
                if (isset($freq[$byte])) {
                    $upperMatch += min($freq[$byte], $count);
                }
            }
            if ((200.0 * $upperMatch / $total) < $threshold) {
                continue;
            }

            similar_text($candidate, $title, $percent);
            if ($percent >= $threshold) {
                return (string) $other;
            }
        }

        return null;
    }
}
