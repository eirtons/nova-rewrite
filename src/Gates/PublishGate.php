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

        if ($rules->isEnabled('ai_cliche')) {
            if (preg_match($rules->aiClichePattern(), $allText, $match)) {
                $issues[] = $this->issue('ai_cliche', "Remove AI cliché or hedging phrasing (\"{$match[0]}\") and replace with direct factual reporting.");
            } elseif (($classicHits = $this->countClassicFillers($allText)) !== []) {
                $sample = implode('", "', array_slice(array_keys($classicHits), 0, 5));
                $issues[] = $this->issue('ai_cliche', "Reduce repetitive AI-favored wording (\"{$sample}\") and use plain, concrete language.");
            }
        }

        if ($rules->isEnabled('placeholder') && preg_match($rules->placeholderPattern(), $allText, $match)) {
            $issues[] = $this->issue('placeholder', "Remove placeholder or null-value artifact (\"{$match[0]}\").");
        }

        if ($rules->isEnabled('foreign_script') && preg_match(Wordlists::FOREIGN_SCRIPT, $allText, $match)) {
            $issues[] = $this->issue('foreign_script', "Replace non-Latin text (\"{$match[0]}\") with accurate English wording.");
        }

        $unquotedBody = TextTools::stripQuotedSpans($allText);
        if ($rules->isEnabled('first_person') && preg_match($rules->firstPersonPattern(), $unquotedBody, $match)) {
            $issues[] = $this->issue('first_person', "Remove first-person reporting claim (\"{$match[0]}\"); attribute to the named source instead.");
        }

        if ($rules->isEnabled('missing_info_meta') && preg_match(Wordlists::MISSING_INFO_META, $allText, $match)) {
            $issues[] = $this->issue('missing_info_meta', "Remove meta-commentary on missing source details (\"{$match[0]}\"); omit absent details cleanly and state only the verified scope.");
        }

        if ($rules->isEnabled('meta_outlet') && preg_match($rules->metaOutletPattern(), $allText, $match)) {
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
        $words = TextTools::wordCount($narrative);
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
        $wordCount = TextTools::wordCount($body);
        $minWords = (int) ($draft['min_words'] ?? ($cfg['min_words'] ?? 400));

        // 致命硬伤（reject）
        if ($wordCount < $minWords) {
            $issues[] = ['rule' => 'min_words', 'severity' => 'reject', 'message' => "Word count {$wordCount} is below minimum {$minWords}."];
        }
        if (! preg_match('/<h2\b/i', $body)) {
            $issues[] = ['rule' => 'missing_h2', 'severity' => 'reject', 'message' => 'Article body must contain at least one <h2> heading.'];
        }
        if ($rules->isEnabled('heading_hierarchy')) {
            $hasH1 = preg_match('/<h1\b/i', $body) === 1;
            $h3Pos = stripos($body, '<h3');
            $h2Pos = stripos($body, '<h2');
            if ($hasH1 || ($h3Pos !== false && ($h2Pos === false || $h3Pos < $h2Pos))) {
                $issues[] = $this->issue('heading_hierarchy', $hasH1
                    ? 'Remove <h1> from the article body and start section headings with <h2>.'
                    : 'Ensure an <h2> heading appears before any <h3> subheading.');
            }
        }

        // 指令泄露 / 违禁词 / 文风
        if ($leak = $this->promptLeakIssue($allText)) {
            $issues[] = $this->issue('prompt_leak', $leak);
        }

        if ($rules->isEnabled('avoid_term')) {
            foreach ($rules->avoidTerms() as $term) {
                if ($term !== '' && preg_match('/\b'.preg_quote($term, '/').'\b/i', $allText)) {
                    $issues[] = $this->issue('avoid_term', "Remove site-forbidden term (\"{$term}\").");
                }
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

        // 未核实泛化 100% 核对（有 facts_text 或 sources 基准时启用）
        if ($rules->isEnabled('unverified_100_percent') && preg_match('/\b100\s*%/u', $allText) === 1) {
            $referenceParts = [];
            if (! empty($draft['facts_text'])) {
                $referenceParts[] = (string) $draft['facts_text'];
            }
            foreach ((array) ($draft['sources'] ?? []) as $src) {
                $referenceParts[] = (string) ($src['text'] ?? '');
            }
            $reference = implode("\n", $referenceParts);
            if ($reference !== '' && preg_match('/\b100\s*(?:%|percent\b)/iu', TextTools::blockPlainText($reference)) !== 1) {
                $issues[] = $this->issue('unverified_100_percent', 'Replace unverified generic "100%" with plain wording such as "completely" or "in full".');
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

    /**
     * 统计近期标题中过度集中的句式（冒号 / How / Why / 高频动词），供写前注入与元数据修复。
     *
     * @param  iterable<string>  $recentTitles
     * @param  list<string>|null  $trackedVerbs
     * @return list<string>
     */
    public static function overusedTitlePatterns(iterable $recentTitles, ?array $trackedVerbs = null): array
    {
        $titles = [];
        foreach ($recentTitles as $t) {
            $t = trim((string) $t);
            if ($t !== '') {
                $titles[] = $t;
            }
        }

        $total = count($titles);
        if ($total < 5) {
            return [];
        }

        $verbs = $trackedVerbs ?? Wordlists::TRACKED_TITLE_VERBS;
        $verbPattern = $verbs !== [] ? '/\b('.implode('|', array_map(fn ($v) => preg_quote($v, '/'), $verbs)).')\b/i' : null;
        $colon = 0;
        $how = 0;
        $why = 0;
        $verbCounts = [];

        foreach ($titles as $t) {
            if (str_contains($t, ':')) {
                $colon++;
            }
            if (preg_match('/^how\b/i', $t)) {
                $how++;
            }
            if (preg_match('/^why\b/i', $t)) {
                $why++;
            }
            if ($verbPattern !== null && preg_match($verbPattern, $t, $m)) {
                $v = strtolower($m[1]);
                $verbCounts[$v] = ($verbCounts[$v] ?? 0) + 1;
            }
        }

        $patterns = [];
        if ($colon >= 4 && ($colon / $total) > 0.25) {
            $patterns[] = 'colon';
        }
        if ($how >= 3 && ($how / $total) > 0.20) {
            $patterns[] = 'how_opener';
        }
        if ($why >= 3 && ($why / $total) > 0.20) {
            $patterns[] = 'why_opener';
        }
        foreach ($verbCounts as $verb => $count) {
            if ($count >= 3 && ($count / $total) >= 0.25) {
                $patterns[] = 'verb:'.$verb;
            }
        }

        return $patterns;
    }

    /** @param  list<string>  $avoidPatterns */
    public static function matchesTitlePattern(string $title, array $avoidPatterns): ?string
    {
        $t = trim($title);
        foreach ($avoidPatterns as $pattern) {
            if ($pattern === 'colon' && str_contains($t, ':')) {
                return 'colon';
            }
            if ($pattern === 'how_opener' && preg_match('/^how\b/i', $t)) {
                return 'how_opener';
            }
            if ($pattern === 'why_opener' && preg_match('/^why\b/i', $t)) {
                return 'why_opener';
            }
            if (str_starts_with($pattern, 'verb:')) {
                $verb = substr($pattern, 5);
                if ($verb !== '' && preg_match('/\b'.preg_quote($verb, '/').'\b/i', $t)) {
                    return $pattern;
                }
            }
        }

        return null;
    }

    /** 检查标题是否疑似截断（悬空介词/未闭合括号引号） */
    public static function incompleteTitle(string $title): bool
    {
        $t = trim($title);
        if ($t === '') {
            return true;
        }
        if (preg_match('/\b(?:a|an|the|of|to|in|on|at|for|with|and|or|by|from|into|over|under|as)\s*$/i', $t)) {
            return true;
        }

        return substr_count($t, '(') !== substr_count($t, ')')
            || substr_count($t, '[') !== substr_count($t, ']');
    }

    /**
     * 纯元数据校验（供 3 选 1 标题/摘要轻量修复使用，不触碰正文）。
     *
     * @param  iterable<string>  $recentTitles
     * @param  list<string>  $avoidPatterns
     * @return list<string>
     */
    public function metadataIssues(string $title, string $excerpt, iterable $recentTitles = [], array $avoidPatterns = []): array
    {
        $issues = [];
        $tLen = mb_strlen(trim($title));
        if ($tLen < 35 || $tLen > 85) {
            $issues[] = "Headline length {$tLen} is outside 35–85 characters; target 50–70 characters.";
        }
        if (self::incompleteTitle($title)) {
            $issues[] = 'Headline appears incomplete or truncated; write a full declarative headline.';
        }
        if ($matched = self::matchesTitlePattern($title, $avoidPatterns)) {
            $issues[] = "Headline uses overused pattern \"{$matched}\"; choose a distinct declarative structure.";
        }
        $threshold = (float) (($this->config ?? new ContentConfig)->gates()['site_title_similarity'] ?? 72.0);
        if ($closest = TitleSimilarity::closest($title, $recentTitles, $threshold)) {
            $issues[] = "Headline is too similar to existing article \"{$closest}\".";
        }
        $eLen = mb_strlen(trim($excerpt));
        if ($eLen < 90 || $eLen > 190) {
            $issues[] = "Excerpt length {$eLen} is outside 90–190 characters; target 120–155 characters.";
        }
        if ($leak = $this->promptLeakIssue($title."\n".$excerpt)) {
            $issues[] = $leak;
        }

        return $issues;
    }

    /** 判断是否仅剩轻量文风/措辞问题（支撑双档修订配额） */
    public static function isLightweightStyleOnly(GateResult $result): bool
    {
        if ($result->rejected() || $result->issues === []) {
            return false;
        }

        $lightweight = [
            'ai_cliche', 'missing_info_meta', 'meta_outlet', 'vague_attribution',
            'opening_preamble', 'opening_contrast', 'template_h2', 'stock_h2_prefix',
            'negative_h2', 'attribution_density', 'prompt_leak', 'formulaic_closer',
        ];

        foreach ($result->issues as $issue) {
            if (! in_array($issue['rule'] ?? '', $lightweight, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * 软门禁：机械读者套路收尾框检测（近期文章命中 >= $minRecentHits 才触发）。
     * 重要：仅在写稿/修订闭环调用，严禁挂在终局落库硬门禁。
     *
     * @param  iterable<string>  $recentBodies
     */
    public static function formulaicCloserIssue(string $body, iterable $recentBodies = [], int $minRecentHits = 2): ?string
    {
        $paragraphs = TextTools::paragraphs($body);
        if ($paragraphs === []) {
            return null;
        }
        $last = trim((string) end($paragraphs));
        if (! preg_match(Wordlists::FORMULAIC_CLOSER, $last)) {
            return null;
        }

        $hits = 0;
        foreach ($recentBodies as $otherBody) {
            $otherParas = TextTools::paragraphs((string) $otherBody);
            if ($otherParas !== [] && preg_match(Wordlists::FORMULAIC_CLOSER, trim((string) end($otherParas)))) {
                $hits++;
            }
        }

        if ($hits >= $minRecentHits) {
            return 'Replace the stock "For readers/fans/buyers/…" closing paragraph with a concrete verified milestone, condition, or detail from evidence.';
        }

        return null;
    }

    /**
     * 清理背景事实卡：过滤占位键，合并空白、去除末尾句号，限制每项长度 <= 60、最多 5 条。
     *
     * @param  array<string, mixed>  $background
     * @return array<string, string>
     */
    public static function cleanBackground(array $background, int $maxItems = 5, int $maxLength = 60): array
    {
        $out = [];
        foreach ($background as $key => $value) {
            $k = trim((string) $key);
            if ($k === '' || preg_match('/^(?:key|placeholder|none|n\/a|example)$/i', $k)) {
                continue;
            }
            if (! is_scalar($value)) {
                continue;
            }
            $v = rtrim(trim((string) preg_replace('/\s+/', ' ', (string) $value)), '.');
            if ($v === '' || preg_match('/^(?:none|n\/a|unknown|tbd|\.\.\.)$/i', $v) || mb_strlen($v) > $maxLength) {
                continue;
            }
            $out[$k] = $v;
            if (count($out) >= $maxItems) {
                break;
            }
        }

        return $out;
    }

    /**
     * 判断修订后的重合是否仅为"整体 8g/5g 均达标、仅孤立短片段 13~20 词重合"。
     *
     * @param  array<string, mixed>  $metrics
     * @param  array<string, mixed>  $cfg
     */
    public static function isMildIsolatedRunOverlap(array $metrics, array $cfg = [], int $hardMaxRun = 20): bool
    {
        $sources = $metrics['sources'] ?? [];
        if (! is_array($sources) || $sources === []) {
            return false;
        }

        $max8 = (float) ($cfg['shingle8_per_source'] ?? 0.08);
        $max5 = (float) ($cfg['shingle5_per_source'] ?? 0.20);
        foreach ($sources as $src) {
            if (! is_array($src)) {
                return false;
            }
            if ((float) ($src['shingle8'] ?? 1) > $max8
                || (float) ($src['shingle5'] ?? 1) > $max5
                || (int) ($src['common_run'] ?? 999) > $hardMaxRun) {
                return false;
            }
        }

        return true;
    }

    /**
     * 将修订后重检结果拆分为阻断红线与可放行软瑕疵（防建站期孤立短重合误删）。
     *
     * @return array{blocking: list<array<string, mixed>>, warnings: list<array<string, mixed>>}
     */
    public static function partitionAfterRevision(GateResult $result, array $cfg = [], int $hardMaxRun = 20): array
    {
        $blockingRules = ['min_words', 'missing_h2', 'overlap', 'overlap_sentence', 'self', 'prompt_leak', 'placeholder', 'first_person', 'foreign_script'];
        $softOverlapOnly = self::isMildIsolatedRunOverlap($result->metrics, $cfg, $hardMaxRun);
        $blocking = [];
        $warnings = [];

        foreach ($result->issues as $issue) {
            $rule = (string) ($issue['rule'] ?? '');
            if (($issue['severity'] ?? '') === 'reject') {
                $blocking[] = $issue;
            } elseif ($softOverlapOnly && in_array($rule, ['overlap', 'overlap_sentence'], true)) {
                $warnings[] = $issue;
            } elseif (in_array($rule, $blockingRules, true)) {
                $blocking[] = $issue;
            } else {
                $warnings[] = $issue;
            }
        }

        return ['blocking' => $blocking, 'warnings' => $warnings];
    }

    /**
     * @return array<string, int> 命中的温和型 AI 常用词频次（总命中 >= 3 才返回）
     */
    private function countClassicFillers(string $text): array
    {
        $lower = mb_strtolower($text);
        $hits = [];
        $total = 0;
        foreach (Wordlists::CLASSIC_FILLERS as $phrase) {
            $count = (int) preg_match_all('/\b'.preg_quote($phrase, '/').'\b/iu', $lower);
            if ($count > 0) {
                $hits[$phrase] = $count;
                $total += $count;
            }
        }

        return $total >= 3 ? $hits : [];
    }

    /** @return array{rule: string, severity: string, message: string, fix: string} */
    private function issue(string $rule, string $message): array
    {
        return ['rule' => $rule, 'severity' => 'revise', 'message' => $message, 'fix' => $message];
    }
}
