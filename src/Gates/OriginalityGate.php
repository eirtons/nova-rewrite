<?php

namespace Inova\NovaRewrite\Gates;

use Inova\NovaRewrite\Rules\RuleSet;
use Inova\NovaRewrite\Support\ContentConfig;

class OriginalityGate
{
    private const OVERLAP_FIX = 'Too much wording matches an earlier publication. Rewrite every sentence listed with this problem in your own words and structure; keep the article length.';

    public function __construct(
        private readonly ?ContentConfig $config = null,
        private readonly ?RuleSet $rules = null,
    ) {}

    /**
     * @param  array<int, array{title: string, text: string}>  $sources
     * @param  array<int, string>  $allowedQuotes
     * @param  array<int, string>  $siteTexts
     * @return array{metrics: array<string, mixed>, issues: array<int, array<string, mixed>>}
     */
    public function check(string $title, string $bodyHtml, array $sources, array $allowedQuotes = [], array $siteTexts = []): array
    {
        $cfg = ($this->config ?? new ContentConfig)->gates();
        $exempt = ($this->rules ?? new RuleSet)->exemptPhrases();
        $body = $this->withoutQuotes(TextTools::narrativeHtml($bodyHtml), $allowedQuotes);

        $articleWords = TextTools::words($body, $exempt);
        $a8 = TextTools::shingles($articleWords, 8);
        $a5 = TextTools::shingles($articleWords, 5);
        $union = [];
        $allSource8 = [];
        $allSource5 = [];
        $flaggedSentences = 0;
        $issues = [];
        $metrics = ['sources' => []];

        // 一次遍历汇总全部超标来源，防止修订完第一源后又撞第二源耗尽配额。
        foreach ($sources as $i => $source) {
            $sourceWords = TextTools::words((string) ($source['text'] ?? ''), $exempt);
            $s8 = TextTools::shingles($sourceWords, 8);
            $s5 = TextTools::shingles($sourceWords, 5);
            $allSource8 += $s8;
            $allSource5 += $s5;
            $shared8 = array_intersect_key($a8, $s8);
            $union += $shared8;

            $c8 = count($a8) ? count($shared8) / count($a8) : 0.0;
            $c5 = count($a5) ? count(array_intersect_key($a5, $s5)) / count($a5) : 0.0;
            $run = $this->longestRun($articleWords, $sourceWords, (int) $cfg['max_common_run'] + 1);
            $titleSim = 0.0;
            similar_text(mb_strtolower($title), mb_strtolower((string) ($source['title'] ?? '')), $titleSim);
            $metrics['sources'][] = [
                'shingle8' => round($c8, 4),
                'shingle5' => round($c5, 4),
                'common_run' => $run,
                'title_similarity' => round($titleSim, 1),
            ];

            $overlap = false;
            if ($c8 > $cfg['shingle8_per_source']) {
                $issues[] = ['type' => 'overlap', 'detail' => sprintf('与来源 s%d 的 8-gram 包含率 %.1f%% 超过 %.0f%%', $i + 1, $c8 * 100, $cfg['shingle8_per_source'] * 100), 'fix' => self::OVERLAP_FIX];
                $overlap = true;
            }
            if ($c5 > $cfg['shingle5_per_source']) {
                $issues[] = ['type' => 'overlap', 'detail' => sprintf('与来源 s%d 的 5-gram 包含率 %.1f%% 超过 %.0f%%', $i + 1, $c5 * 100, $cfg['shingle5_per_source'] * 100), 'fix' => self::OVERLAP_FIX];
                $overlap = true;
            }
            if ($run > $cfg['max_common_run']) {
                $issues[] = ['type' => 'overlap', 'detail' => sprintf('与来源 s%d 存在超过 %d 词的连续相同措辞', $i + 1, $cfg['max_common_run']), 'fix' => self::OVERLAP_FIX];
                $overlap = true;
            }
            if ($titleSim >= $cfg['source_title_similarity']) {
                $issues[] = [
                    'type' => 'title',
                    'detail' => sprintf('标题与来源 s%d 的标题相似度 %.0f%%', $i + 1, $titleSim),
                    'fix' => 'The title is too similar to another publication\'s headline. Write a new 50–70 character declarative title in your own words.',
                ];
            }

            if ($overlap) {
                foreach ($this->offendingSentences($bodyHtml, $s8, $s5, $allowedQuotes, $exempt) as $sentence) {
                    $flaggedSentences++;
                    $issues[] = [
                        'type' => 'overlap_sentence',
                        'detail' => '与源文措辞过近',
                        'sentence' => $sentence,
                        'fix' => 'This sentence repeats wording already published elsewhere. Rewrite it completely with a new clause structure and your own words while keeping the facts.',
                    ];
                }
            }
        }

        $unionShare = count($a8) ? count($union) / count($a8) : 0.0;
        $metrics['shingle8_union'] = round($unionShare, 4);
        if ($unionShare > $cfg['shingle8_union']) {
            $issues[] = ['type' => 'overlap', 'detail' => sprintf('与全部来源的 8-gram 并集重合率 %.1f%% 超过 %.0f%%', $unionShare * 100, $cfg['shingle8_union'] * 100), 'fix' => self::OVERLAP_FIX];
            if ($flaggedSentences === 0) {
                foreach ($this->offendingSentences($bodyHtml, $allSource8, $allSource5, $allowedQuotes, $exempt) as $sentence) {
                    $issues[] = [
                        'type' => 'overlap_sentence',
                        'detail' => '与源文措辞过近',
                        'sentence' => $sentence,
                        'fix' => 'This sentence repeats wording already published elsewhere. Rewrite it completely with a new clause structure and your own words while keeping the facts.',
                    ];
                }
            }
        }

        $self = 0.0;
        foreach ($siteTexts as $text) {
            $s8 = TextTools::shingles(TextTools::words((string) $text, $exempt), 8);
            $self = max($self, count($a8) ? count(array_intersect_key($a8, $s8)) / count($a8) : 0.0);
        }
        $metrics['self_shingle8'] = round($self, 4);
        if ($self > $cfg['self_shingle8']) {
            $issues[] = [
                'type' => 'self',
                'detail' => sprintf('与本站近期文章的 8-gram 重合率 %.1f%%', $self * 100),
                'fix' => 'Several passages repeat phrasing from earlier articles on this site. Vary the wording and sentence structure throughout.',
            ];
        }

        $maxAllowedRepeat = (int) ($cfg['self_repeat_8gram_max'] ?? 2);
        $repeat = TextTools::repeat8Gram($bodyHtml, $maxAllowedRepeat + 1, $exempt);
        $metrics['self_repeat_8gram'] = $repeat['max_count'];
        if (($cfg['self_repeat_8gram_enabled'] ?? true) && $repeat['max_count'] > $maxAllowedRepeat && $repeat['phrase'] !== '') {
            $issues[] = [
                'type' => 'repeat_8gram',
                'detail' => sprintf('单篇叙事正文同一 8-gram 重复 %d 次（"%s"）', $repeat['max_count'], $repeat['phrase']),
                'fix' => sprintf(
                    'The same phrase ("%s") is repeated %d times across narrative sections. State each figure or point once and trim redundant lines.',
                    $repeat['phrase'],
                    $repeat['max_count']
                ),
            ];
        }

        return ['metrics' => $metrics, 'issues' => $issues];
    }

    private function withoutQuotes(string $body, array $quotes): string
    {
        $body = TextTools::blockPlainText($body);
        $body = str_replace(['“', '”', '‘', '’'], ['"', '"', "'", "'"], $body);
        foreach ($quotes as $quote) {
            $core = TextTools::blockPlainText((string) $quote);
            $core = rtrim(trim(str_replace(['“', '”', '‘', '’'], ['"', '"', "'", "'"], $core), " \"'"), '.,;:!? ');
            if (str_word_count($core) < 4) {
                continue;
            }
            $pattern = '/'.implode('\s+', array_map(fn ($w) => preg_quote($w, '/'), preg_split('/\s+/', $core) ?: [])).'/iu';
            $body = (string) preg_replace($pattern, ' ', $body);
        }

        return $body;
    }

    public function longestRun(array $a, array $b, int $n): int
    {
        $longest = 0;
        for ($k = 5; $k <= $n; $k++) {
            if (array_intersect_key(TextTools::shingles($a, $k), TextTools::shingles($b, $k)) === []) {
                break;
            }
            $longest = $k;
        }

        return $longest;
    }

    /**
     * @param  list<string>  $exempt
     * @return array<int, string>
     */
    private function offendingSentences(string $html, array $source8, array $source5, array $quotes, array $exempt): array
    {
        $html = TextTools::narrativeHtml($html);
        $sentences = array_map(fn ($sentence) => [$sentence, TextTools::words($this->withoutQuotes($sentence, $quotes), $exempt)], TextTools::sentences($html));
        foreach ([[8, $source8], [5, $source5]] as [$n, $shingles]) {
            $out = array_values(array_filter($sentences, fn ($s) => array_intersect_key(TextTools::shingles($s[1], $n), $shingles) !== []));
            if ($out !== []) {
                return array_slice(array_column($out, 0), 0, 8);
            }
        }

        return [];
    }
}
