<?php

namespace Inova\NovaRewrite\Gates;

class NumberCheck
{
    private const MONTHS = [
        'jan' => '01', 'feb' => '02', 'mar' => '03', 'apr' => '04',
        'may' => '05', 'jun' => '06', 'jul' => '07', 'aug' => '08',
        'sep' => '09', 'oct' => '10', 'nov' => '11', 'dec' => '12',
    ];

    private const NUMBER_WORDS = [
        'zero' => '0', 'one' => '1', 'two' => '2', 'three' => '3', 'four' => '4',
        'five' => '5', 'six' => '6', 'seven' => '7', 'eight' => '8', 'nine' => '9',
        'ten' => '10', 'eleven' => '11', 'twelve' => '12', 'thirteen' => '13', 'fourteen' => '14',
        'fifteen' => '15', 'sixteen' => '16', 'seventeen' => '17', 'eighteen' => '18', 'nineteen' => '19',
        'twenty' => '20',
    ];

    private const DEFAULT_EXEMPT_TERMS = '/\b(?:24\/7|401\(k\)|529\s+plan|s&p\s*500)\b/i';

    public function __construct(
        private readonly ?string $extraExemptPattern = null,
    ) {}

    /** @return list<string> */
    public function issues(string $text, string $facts): array
    {
        $allowed = $this->figures($facts, true);

        return array_map(
            fn ($n) => 'Unverified number or figure: '.$n.'. Use the exact supported value and unit.',
            array_values(array_diff($this->figures($text, false), $allowed))
        );
    }

    /** 用可疑句、相邻上下文及单位亲和度挑选含数字的原文证据，必要时附带前一句主语补全指代。 */
    public function evidence(string $draft, string $facts): array
    {
        $split = static fn (string $text): array => array_values(array_filter(
            array_map('trim', preg_split('/(?<=[.!?])\s+|\R/u', TextTools::blockPlainText($text), -1, PREG_SPLIT_NO_EMPTY) ?: []),
            static fn (string $line): bool => $line !== ''
        ));
        $stopwords = [
            'about' => true, 'after' => true, 'also' => true, 'an' => true, 'and' => true, 'are' => true,
            'before' => true, 'but' => true, 'by' => true, 'for' => true, 'from' => true, 'had' => true,
            'has' => true, 'have' => true, 'her' => true, 'his' => true, 'in' => true, 'into' => true,
            'its' => true, 'less' => true, 'more' => true, 'most' => true, 'not' => true, 'of' => true,
            'on' => true, 'only' => true, 'or' => true, 'over' => true, 'per' => true, 'than' => true,
            'that' => true, 'the' => true, 'their' => true, 'them' => true, 'then' => true, 'there' => true,
            'these' => true, 'they' => true, 'this' => true, 'those' => true, 'to' => true, 'under' => true,
            'was' => true, 'were' => true, 'when' => true, 'where' => true, 'which' => true, 'who' => true,
            'will' => true, 'with' => true, 'would' => true,
        ];
        $terms = static function (string $text) use ($stopwords): array {
            preg_match_all('/[a-z0-9]{2,}/', strtolower($text), $matches);

            $filtered = [];
            foreach ($matches[0] as $token) {
                if (ctype_digit($token) || isset($stopwords[$token])) {
                    continue;
                }
                $filtered[] = $token;
            }

            return array_values(array_unique($filtered));
        };
        $unitsOf = static function (string $text): array {
            preg_match_all('/(?:\$|€|£|%|\b(?:percent|million|billion|thousand|kwh|kw|mph|miles?|weeks?|months?|days?|hours?|minutes?)\b)/i', $text, $m);

            return array_values(array_unique(array_map('strtolower', $m[0])));
        };

        $allowed = $this->figures($facts, true);
        $draftSentences = $split($draft);
        $flaggedIndexes = [];
        $keywords = [];
        $contextKeywords = [];
        $flaggedUnits = [];

        foreach ($draftSentences as $idx => $sentence) {
            if (array_diff($this->figures($sentence, false), $allowed)) {
                $flaggedIndexes[] = $idx;
                $keywords = array_merge($keywords, $terms($sentence));
                $flaggedUnits = array_merge($flaggedUnits, $unitsOf($sentence));
                foreach ([$idx - 1, $idx + 1] as $adj) {
                    if (isset($draftSentences[$adj])) {
                        $contextKeywords = array_merge($contextKeywords, $terms($draftSentences[$adj]));
                    }
                }
            }
        }
        $keywords = array_values(array_unique($keywords));
        $contextKeywords = array_values(array_unique(array_diff($contextKeywords, $keywords)));
        $flaggedUnits = array_values(array_unique($flaggedUnits));

        $factSentences = $split($facts);
        $factTermMap = array_map($terms, $factSentences);
        $scored = [];
        foreach ($factSentences as $idx => $sentence) {
            if (mb_strlen($sentence) > 800 || ! $this->figures($sentence, true)) {
                continue;
            }
            $directHits = count(array_intersect($factTermMap[$idx], $keywords));
            $contextHits = count(array_intersect($factTermMap[$idx], $contextKeywords));
            $neighborTerms = array_merge($factTermMap[$idx - 1] ?? [], $factTermMap[$idx + 1] ?? []);
            $neighborHits = $neighborTerms !== [] ? min(2, count(array_intersect(array_unique($neighborTerms), $keywords))) : 0;
            $unitHits = count(array_intersect($unitsOf($sentence), $flaggedUnits));

            $score = ($directHits * 10) + ($unitHits * 3) + ($contextHits * 2) + $neighborHits;
            $scored[$idx] = ['score' => $score, 'direct' => $directHits, 'sentence' => $sentence];
        }

        uasort($scored, static function (array $a, array $b): int {
            if ($a['score'] !== $b['score']) {
                return $b['score'] <=> $a['score'];
            }

            return $b['direct'] <=> $a['direct'];
        });

        $evidence = [];
        foreach (array_slice(array_keys($scored), 0, 4) as $idx) {
            $entry = $factSentences[$idx];
            $prev = $factSentences[$idx - 1] ?? null;
            $anaphoric = preg_match('/^(?:it|they|this|that|these|those|he|she|its|their|the\s+(?:figure|rate|share|model|company|agency|regulator|automaker|plan|report))\b/i', $entry) === 1;
            if ($prev !== null
                && ($anaphoric || $scored[$idx]['direct'] <= 1)
                && count(array_intersect($factTermMap[$idx - 1], $keywords)) >= 1
                && mb_strlen($prev.' '.$entry) <= 600) {
                $entry = $prev.' '.$entry;
            }
            $evidence[] = $entry;
        }

        return $evidence;
    }

    /** @return list<string> */
    private function figures(string $s, bool $expandDates): array
    {
        $s = (string) preg_replace('#<aside\b[^>]*class=["\']example["\'][^>]*>.*?</aside>#is', ' ', $s);
        $s = strtolower(html_entity_decode(strip_tags(str_replace('>', '> ', $s)), ENT_QUOTES | ENT_HTML5));
        $s = str_replace(['–', '−', '—', ','], ['-', '-', '-', ''], $s);
        $s = (string) preg_replace(self::DEFAULT_EXEMPT_TERMS, ' ', $s);
        if ($this->extraExemptPattern !== null && $this->extraExemptPattern !== '') {
            $s = (string) preg_replace($this->extraExemptPattern, ' ', $s);
        }

        // 优先匹配完整日期、赛季、货币/单位区间与 +/-plus 表达，避免裸数字跨量纲误放行。
        $month = '\b(?:jan(?:uary)?|feb(?:ruary)?|mar(?:ch)?|apr(?:il)?|may|june?|july?|aug(?:ust)?|sep(?:t(?:ember)?)?|oct(?:ober)?|nov(?:ember)?|dec(?:ember)?)\.?';
        $day = '(?:0?[1-9]|[12]\d|3[01])(?:st|nd|rd|th)?\b';
        $pattern = <<<'REGEX'
~ \b\d{4}-\d{2}-\d{2}\b
 | \b(?:19|20)\d{2}[-/](?:(?:19|20)?\d{2})\b
 | MONTH \s+ DAY(?:-DAY)?(?:\s+(?:19|20)\d{2}\b)?
 | \bDAY(?:-DAY)? \s+ MONTH(?:\s+(?:19|20)\d{2}\b)?
 | \b\d+[- ]years?[- ]old\b | \baged?\s+\d+\b
 | (?:[€£$]\s*|(?:eur|gbp|usd)\s+)\d+(?:\.\d+)?\s*(?:-|to)\s*(?:(?:more\s+than|over|up\s+to|under|about|nearly|around)\s+)?(?:[€£$]\s*|(?:eur|gbp|usd)\s+)?\d+(?:\.\d+)?(?:\+|-plus|\s+plus(?=\s+(?!a\b)))?(?:\s*(?:million|billion|thousand|m\b))?
 | \b\d+(?:\.\d+)?\s*(?:-|to)\s*(?:(?:more\s+than|over|up\s+to|under|about|nearly|around)\s+)?\d+(?:\.\d+)?(?:\+|-plus|\s+plus(?=\s+(?!a\b)))?(?:\s*|-)(?:weeks?|months?|days?|hours?|minutes?|miles?|kwh|kw|percent|%)
 | \d+\s*[-:]\s*\d+
 | (?:(?:more\s+than|over)\s+)?(?:[€£$]\s*|(?:eur|gbp|usd)\s+)\d+(?:\.\d+)?(?:\+|-plus|\s+plus(?=\s+(?!a\b)))?(?:\s*(?:million|billion|thousand|m\b))?
 | (?:(?:more\s+than|over)\s+)?\d+(?:\.\d+)?(?:\+|-plus|\s+plus(?=\s+(?!a\b)))?
   (?:(?:\s*|-)(?:weeks?|months?|days?|hours?|minutes?|miles?|kwh|kw)|\s*(?:million|billion|thousand|m\b|percent|%))?
~ux
REGEX;
        preg_match_all(str_replace(['MONTH', 'DAY'], [$month, $day], $pattern), $s, $matches);

        $out = [];
        foreach ($matches[0] as $raw) {
            foreach ($this->normalize(trim($raw), $expandDates) as $token) {
                $out[] = $token;
            }
        }

        if ($expandDates) {
            $wordAlternation = implode('|', array_keys(self::NUMBER_WORDS));
            if (preg_match_all('/\b('.$wordAlternation.')\b/', $s, $wm)) {
                foreach ($wm[1] as $word) {
                    $out[] = self::NUMBER_WORDS[$word];
                }
            }
            if (preg_match_all('/\b('.$wordAlternation.')(?:\s+|-)(weeks?|months?|days?|hours?|minutes?|miles?|percent)\b/', $s, $wum, PREG_SET_ORDER)) {
                foreach ($wum as $match) {
                    $out[] = self::NUMBER_WORDS[$match[1]].$this->normalizeUnit($match[2]);
                }
            }
        }

        return array_values(array_unique($out));
    }

    /** @return list<string> */
    private function normalize(string $raw, bool $expandDates): array
    {
        $m = '(?:jan(?:uary)?|feb(?:ruary)?|mar(?:ch)?|apr(?:il)?|may|june?|july?|aug(?:ust)?|sep(?:t(?:ember)?)?|oct(?:ober)?|nov(?:ember)?|dec(?:ember)?)\.?';
        $d = '((?:0?[1-9]|[12]\d|3[01]))(?:st|nd|rd|th)?';
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $raw, $g)) {
            $base = "date:{$g[1]}-{$g[2]}-{$g[3]}";

            return $expandDates ? [$base, "date:{$g[2]}-{$g[3]}", $g[1]] : [$base];
        }
        if (preg_match('/^((?:19|20)\d{2})[-\/]((?:19|20)?(\d{2}))$/', $raw, $g)) {
            $season = "season:{$g[1]}-{$g[3]}";

            return $expandDates ? [$season, $g[1], substr($g[1], 0, 2).$g[3]] : [$season];
        }
        if (preg_match('/^('.$m.')\s+'.$d.'(?:-'.$d.')?(?:\s+((?:19|20)\d{2}))?$/', $raw, $g)) {
            return $this->expandMonthDate($g[1], $g[2], $g[3] ?? null, $g[4] ?? null, $expandDates);
        }
        if (preg_match('/^'.$d.'(?:-'.$d.')?\s+('.$m.')(?:\s+((?:19|20)\d{2}))?$/', $raw, $g)) {
            return $this->expandMonthDate($g[3], $g[1], $g[2] ?? null, $g[4] ?? null, $expandDates);
        }
        if (preg_match('/^(\d+)[- ]years?[- ]old$/', $raw, $g) || preg_match('/^aged?\s+(\d+)$/', $raw, $g)) {
            return ['age:'.$g[1]];
        }

        // 货币区间
        if (preg_match('/^([€£$]|eur|gbp|usd)\s*(\d+(?:\.\d+)?)\s*(?:-|to)\s*(?:(more\s+than|over)|(?:up\s+to|under|about|nearly|around))?\s*(?:([€£$]|eur|gbp|usd)\s*)?(\d+(?:\.\d+)?)(\+|-plus|\s+plus)?(?:\s*(million|billion|thousand|m))?$/u', $raw, $g)) {
            $cur1 = $g[1];
            $hasOver = $g[3] !== '';
            $cur2 = $g[4] !== '' ? $g[4] : $cur1;
            $scale = isset($g[7]) && $g[7] !== '' ? $this->normalizeUnit($g[7]) : '';
            $tokens = [
                $cur1.$g[2].$scale,
                $cur2.$g[5].$scale,
            ];
            if (! empty($g[6]) || ($hasOver && $expandDates)) {
                $tokens[] = $cur2.$g[5].'+'.$scale;
            }

            return array_values(array_unique($tokens));
        }

        // 时长/里程/能量/百分比区间（排除 3-0 week 这类降序/含零战绩误贴单位）
        if (preg_match('/^(\d+(?:\.\d+)?)\s*(?:-|to)\s*(?:(more\s+than|over)|(?:up\s+to|under|about|nearly|around))?\s*(\d+(?:\.\d+)?)(\+|-plus|\s+plus)?(?:\s*|-)(weeks?|months?|days?|hours?|minutes?|miles?|kwh|kw|percent|%)$/u', $raw, $g)) {
            if ((float) $g[1] > (float) $g[3] || ((float) $g[3] == 0.0 && (float) $g[1] > 0.0)) {
                return [$g[1].'-'.$g[3]];
            }
            $hasOver = $g[2] !== '';
            $unit = $this->normalizeUnit($g[5]);
            $hasPlus = ! empty($g[4]);
            $tokens = [
                $g[1].$unit,
                $g[3].($hasPlus ? '+' : '').$unit,
            ];
            if ($hasPlus && $expandDates) {
                $tokens[] = $g[3].$unit;
            }
            if ($hasOver && $expandDates) {
                $tokens[] = $g[3].'+'.$unit;
            }

            return array_values(array_unique($tokens));
        }

        // 单值含 "more than / over" 前缀或 +/-plus 后缀（支持 3-week 连字符修饰形式）
        if (preg_match('/^(?:(more\s+than|over)\s+)?([€£$]|eur|gbp|usd)?\s*(\d+(?:\.\d+)?)(\+|-plus|\s+plus)?(?:(?:\s*|-)(weeks?|months?|days?|hours?|minutes?|miles?|kwh|kw)|\s*(million|billion|thousand|m|percent|%))?$/u', $raw, $g)) {
            $hasOver = ! empty($g[1]);
            $cur = $g[2] ?? '';
            $num = $g[3];
            $hasPlus = ! empty($g[4]);
            $rawUnit = ($g[5] ?? '') !== '' ? $g[5] : ($g[6] ?? '');
            $unit = $rawUnit !== '' ? $this->normalizeUnit($rawUnit) : '';

            $base = $cur.$num.$unit;
            $plusToken = $cur.$num.'+'.$unit;

            if ($hasPlus) {
                return $expandDates ? [$plusToken, $base] : [$plusToken];
            }
            if ($hasOver && $expandDates) {
                return [$base, $plusToken];
            }

            return [$base];
        }

        return [(string) preg_replace('/\s+/', '', $raw)];
    }

    private function normalizeUnit(string $unit): string
    {
        return match ($unit) {
            'm', 'million' => 'million',
            'week', 'weeks' => 'week',
            'month', 'months' => 'month',
            'day', 'days' => 'day',
            'hour', 'hours' => 'hour',
            'minute', 'minutes' => 'minute',
            'mile', 'miles' => 'mile',
            '%', 'percent' => '%',
            default => $unit,
        };
    }

    /** @return list<string> */
    private function expandMonthDate(string $monthWord, string $day1, ?string $day2, ?string $year, bool $expandDates): array
    {
        $mm = self::MONTHS[substr($monthWord, 0, 3)];
        $days = array_filter([$day1, $day2], fn ($d) => $d !== null && $d !== '');
        $tokens = [];
        foreach ($days as $day) {
            $dd = str_pad($day, 2, '0', STR_PAD_LEFT);
            if (! empty($year)) {
                $tokens[] = "date:{$year}-{$mm}-{$dd}";
                if ($expandDates) {
                    $tokens[] = "date:{$mm}-{$dd}";
                }
            } else {
                $tokens[] = "date:{$mm}-{$dd}";
            }
        }
        if (! empty($year) && $expandDates) {
            $tokens[] = $year;
        }

        return $tokens;
    }
}
