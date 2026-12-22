<?php

namespace Inova\NovaRewrite\Gates;

use Inova\NovaRewrite\Rules\RuleSet;
use Inova\NovaRewrite\Rules\Wordlists;
use Inova\NovaRewrite\Support\ContentConfig;

/**
 * 通用确定性发布门禁：与具体业务模型解耦，所有站点共用同一套规则引擎。
 */
class PublishGate
{
    public function __construct(
        private readonly ?ContentConfig $config = null,
        private readonly ?RuleSet $rules = null,
        private readonly ?NumberCheck $numberCheck = null,
        private readonly ?OriginalityGate $originalityGate = null,
    ) {}

    public function promptLeakIssue(string $text): ?string
    {
        $rules = $this->rules ?? new RuleSet;
        if (! $rules->isEnabled('prompt_leak')) {
            return null;
        }

        if (preg_match($rules->promptLeakPattern(), $text, $match)) {
            return "Remove boilerplate/forbidden phrasing (\"{$match[0]}\"), invented interviews, links, and placeholders.";
        }

        return null;
    }

    /** @return list<array{rule: string, severity: string, message: string, fix: string}> */
    public function styleIssues(string $body, string $allText): array
    {
        $rules = $this->rules ?? new RuleSet;
        $issues = [];

        if ($rules->isEnabled('ai_cliche') && preg_match($rules->aiClichePattern(), $allText, $match)) {
            $issues[] = $this->issue('ai_cliche', "Remove AI cliché or hedging phrasing (\"{$match[0]}\") and replace with direct factual reporting.");
        }

        if ($rules->isEnabled('missing_info_meta') && preg_match(Wordlists::MISSING_INFO_META, $allText, $match)) {
            $issues[] = $this->issue('missing_info_meta', "Remove meta-commentary on missing source details (\"{$match[0]}\"); omit absent details cleanly and state only the verified scope.");
        }

        if ($rules->isEnabled('meta_outlet') && preg_match(Wordlists::META_OUTLET, $allText, $match)) {
            $issues[] = $this->issue('meta_outlet', "Replace abstract source references (\"{$match[0]}\") with the specific named club, agency, or publication.");
        }

        if ($rules->isEnabled('vague_attribution') && preg_match($rules->vagueAttributionPattern(), $allText, $match)) {
            $issues[] = $this->issue('vague_attribution', "Replace vague anonymous attribution (\"{$match[0]}\") with a specific named source or omit the claim.");
        }

        $paragraphs = TextTools::paragraphs($body);
        if ($paragraphs !== []) {
            $opening = $paragraphs[0];
            if ($rules->isEnabled('opening_preamble') && preg_match(Wordlists::BOILERPLATE_OPENING_PREAMBLE, $opening, $match)) {
                $issues[] = $this->issue('opening_preamble', "Open directly with the concrete development instead of a generic preamble (\"{$match[0]}\").");
            } elseif ($rules->isEnabled('opening_contrast') && preg_match(Wordlists::BOILERPLATE_OPENING_CONTRAST, $opening, $match)) {
                $issues[] = $this->issue('opening_contrast', "Rewrite the opening paragraph without formulaic contrast phrasing (\"{$match[0]}\"); state the concrete fact directly.");
            }
        }

        $this->collectHeadingIssues($body, $rules, $issues);

        if ($rules->isEnabled('attribution_density') && ($densityMsg = $this->attributionDensityIssue($body))) {
            $issues[] = $this->issue('attribution_density', $densityMsg);
        }

        return $issues;
    }

    public function attributionDensityIssue(string $body): ?string
    {
        $cfg = ($this->config ?? new ContentConfig)->gates();
        $narrative = TextTools::narrativeHtml($body);
        $plain = TextTools::blockPlainText($narrative);
        $words = str_word_count($plain);
        $maxRate = (float) ($cfg['attribution_per_100_words'] ?? 3.5);
        $minCount = (int) ($cfg['attribution_min_count'] ?? 14);

        if ($words >= 100) {
            $count = preg_match_all(Wordlists::ATTRIBUTION_VERBS, $plain);
            if ($count >= $minCount && (($count / $words) * 100.0) > $maxRate) {
                return sprintf(
                    'Reduce repetitive reporting verbs (%d occurrences in %d words): establish the source once, then state confirmed details in direct prose.',
                    $count,
                    $words
                );
            }
        }

        foreach (TextTools::paragraphs($narrative) as $paragraph) {
            $sentences = preg_split('/(?<=[.!?])\s+(?=[A-Z0-9"“])/', $paragraph) ?: [];
            $streak = 0;
            foreach ($sentences as $sentence) {
                if (preg_match('/^(?:According to\b|[A-Z][A-Za-z0-9\s.&\'’-]{1,40}\s+(?:reports|reported|says|said|stated|notes|noted)\b)/', trim($sentence))) {
                    $streak++;
                    if ($streak >= 3) {
                        return 'Avoid 3+ consecutive sentences repeating reporting verbs in the same paragraph: attribute the source once, then continue in direct factual prose.';
                    }
                } else {
                    $streak = 0;
                }
            }
        }

        return null;
    }

    /**
     * 执行完整通用门禁检查。
     *
     * @param  array{
     *   title: string,
     *   body_html: string,
     *   dek?: string,
     *   facts_text?: string,
     *   sources?: array<int, array{title: string, text: string}>,
     *   allowed_quotes?: array<int, string>,
     *   site_texts?: array<int, string>,
     *   recent_titles?: array<int, string>,
     *   min_words?: int,
     * }  $draft
     */
    public function check(array $draft): GateResult
    {
        $config = $this->config ?? new ContentConfig;
        $rules = $this->rules ?? new RuleSet;
        $cfg = $config->gates();

        $title = trim((string) ($draft['title'] ?? ''));
        $body = (string) ($draft['body_html'] ?? '');
        $dek = trim((string) ($draft['dek'] ?? ''));
        $allText = trim($title."\n".$dek."\n".TextTools::blockPlainText($body));

        $issues = [];
        $wordCount = str_word_count(TextTools::blockPlainText($body));
        $minWords = (int) ($draft['min_words'] ?? ($cfg['min_words'] ?? 400));

        // 致命硬伤（reject）
        if ($wordCount < $minWords) {
            $issues[] = ['rule' => 'min_words', 'severity' => 'reject', 'message' => "Word count {$wordCount} is below minimum {$minWords}."];
        }
        if (! preg_match('/<h2\b/i', $body)) {
            $issues[] = ['rule' => 'missing_h2', 'severity' => 'reject', 'message' => 'Article body must contain at least one <h2> heading.'];
        }

        // 指令泄露 / 违禁词 / 文风
        if ($leak = $this->promptLeakIssue($allText)) {
            $issues[] = $this->issue('prompt_leak', $leak);
        }

        foreach ($rules->avoidTerms() as $term) {
            if ($term !== '' && preg_match('/\b'.preg_quote($term, '/').'\b/i', $allText)) {
                $issues[] = $this->issue('avoid_term', "Remove site-forbidden term (\"{$term}\").");
            }
        }

        foreach ($this->styleIssues($body, $allText) as $item) {
            $issues[] = $item;
        }

        // 数字核对
        if (isset($draft['facts_text']) && $draft['facts_text'] !== '' && $rules->isEnabled('number_check')) {
            foreach (($this->numberCheck ?? new NumberCheck)->issues($title."\n".$dek."\n".$body, (string) $draft['facts_text']) as $msg) {
                $issues[] = $this->issue('number_check', $msg);
            }
        }

        // 原创度与单篇自重复
        $metrics = ['word_count' => $wordCount, 'rules_version' => $rules->version()];
        if (! empty($draft['sources']) || ! empty($draft['site_texts']) || $rules->isEnabled('repeat_8gram')) {
            $orig = ($this->originalityGate ?? new OriginalityGate($config, $rules))->check(
                $title,
                $body,
                (array) ($draft['sources'] ?? []),
                (array) ($draft['allowed_quotes'] ?? []),
                (array) ($draft['site_texts'] ?? []),
            );
            $metrics = array_merge($metrics, $orig['metrics']);
            foreach ($orig['issues'] as $oi) {
                $issues[] = $this->issue((string) ($oi['type'] ?? 'originality'), (string) ($oi['fix'] ?? $oi['detail']));
            }
        }

        // 站内标题查重
        if (! empty($draft['recent_titles']) && $rules->isEnabled('title_similarity')) {
            $threshold = (float) ($cfg['site_title_similarity'] ?? 72.0);
            if ($closest = TitleSimilarity::closest($title, (array) $draft['recent_titles'], $threshold)) {
                $issues[] = $this->issue('title_similarity', "Headline is too close to existing article \"{$closest}\". Write a distinct declarative headline.");
            }
        }

        // 观察模式下不拦截，仅返回 issues 供记录
        if (! $config->enforcing()) {
            return new GateResult('pass', $issues, array_merge($metrics, ['gate_mode' => 'observe']));
        }

        $hasReject = array_filter($issues, fn ($i) => $i['severity'] === 'reject') !== [];
        $status = $hasReject ? 'reject' : ($issues !== [] ? 'needs_revision' : 'pass');

        return new GateResult($status, $issues, array_merge($metrics, ['gate_mode' => 'enforce']));
    }

    /**
     * @param  array<int, array{rule: string, severity: string, message: string, fix?: string}>  $issues
     */
    private function collectHeadingIssues(string $body, RuleSet $rules, array &$issues): void
    {
        if (! preg_match_all('/<h2\b[^>]*>(.*?)<\/h2>/is', $body, $h2s)) {
            return;
        }

        $templates = array_flip($rules->structureHeadings());
        $negativeMax = (int) (($this->config ?? new ContentConfig)->gates()['negative_h2_max'] ?? 1);
        $negativeHeadings = [];
        $templateFlagged = false;
        $stockPrefixFlagged = false;

        foreach ($h2s[1] as $raw) {
            $headingText = trim(html_entity_decode(strip_tags($raw), ENT_QUOTES | ENT_HTML5));
            $headingLower = strtolower($headingText);

            if (! $templateFlagged && $rules->isEnabled('template_h2') && $templates !== [] && isset($templates[$headingLower])) {
                $issues[] = $this->issue('template_h2', "Do not copy template <h2> heading \"{$headingLower}\" verbatim; rewrite it for the actual topic.");
                $templateFlagged = true;
            }
            if (! $stockPrefixFlagged && $rules->isEnabled('stock_h2_prefix') && preg_match(Wordlists::STOCK_H2_PREFIX, $headingText)) {
                $issues[] = $this->issue('stock_h2_prefix', "Rewrite stock <h2> label \"{$headingText}\" into a specific, informative heading.");
                $stockPrefixFlagged = true;
            }
            if ($rules->isEnabled('negative_h2') && preg_match(Wordlists::NEGATIVE_H2, $headingText)) {
                $negativeHeadings[] = $headingText;
            }
        }

        if ($rules->isEnabled('negative_h2') && count($negativeHeadings) > $negativeMax) {
            $joined = implode('"; "', array_slice($negativeHeadings, 0, 3));
            $issues[] = $this->issue('negative_h2', "Rewrite negative-disclaimer <h2> headings (\"{$joined}\") into affirmative, fact-led headings.");
        }
    }

    /** @return array{rule: string, severity: string, message: string, fix: string} */
    private function issue(string $rule, string $message): array
    {
        return ['rule' => $rule, 'severity' => 'revise', 'message' => $message, 'fix' => $message];
    }
}
