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
            $aiHits = $this->collectPatternIssues(
                $rules->aiClichePattern(),
                $allText,
                $body,
                'ai_cliche',
                static fn (string $m): string => "Remove AI cliché or hedging phrasing (\"{$m}\") and replace with direct factual reporting."
            );
            if ($aiHits !== []) {
                array_push($issues, ...$aiHits);
            } elseif (($classicHits = $this->countClassicFillers($allText)) !== []) {
                $sample = implode('", "', array_slice(array_keys($classicHits), 0, 5));
                $firstKey = (string) array_key_first($classicHits);
                $issues[] = $this->issue(
                    'ai_cliche',
                    "Reduce repetitive AI-favored wording (\"{$sample}\") and use plain, concrete language.",
                    $this->matchContext($body, $firstKey)
                );
            }
        }

        if ($rules->isEnabled('placeholder')) {
            array_push($issues, ...$this->collectPatternIssues(
                $rules->placeholderPattern(),
                $allText,
                $body,
                'placeholder',
                static fn (string $m): string => "Remove placeholder or null-value artifact (\"{$m}\")."
            ));
        }

        if ($rules->isEnabled('foreign_script')) {
            array_push($issues, ...$this->collectPatternIssues(
                Wordlists::FOREIGN_SCRIPT,
                $allText,
                $body,
                'foreign_script',
                static fn (string $m): string => "Replace non-Latin text (\"{$m}\") with accurate English wording."
            ));
        }

        $unquotedBody = TextTools::stripQuotedSpans($allText);
        if ($rules->isEnabled('first_person')) {
            array_push($issues, ...$this->collectPatternIssues(
                $rules->firstPersonPattern(),
                $unquotedBody,
                $body,
                'first_person',
                static fn (string $m): string => "Remove first-person reporting claim (\"{$m}\"); attribute to the named source instead.",
                stripQuotes: true
            ));
        }

        if ($rules->isEnabled('missing_info_meta')) {
            array_push($issues, ...$this->collectPatternIssues(
                Wordlists::MISSING_INFO_META,
                $allText,
                $body,
                'missing_info_meta',
                static fn (string $m): string => "Remove meta-commentary on missing source details (\"{$m}\"); omit absent details cleanly and state only the verified scope."
            ));
        }

        if ($rules->isEnabled('meta_outlet')) {
            array_push($issues, ...$this->collectPatternIssues(
                $rules->metaOutletPattern(),
                $allText,
                $body,
                'meta_outlet',
                static fn (string $m): string => "Replace abstract source references (\"{$m}\") with the specific named club, agency, or publication."
            ));
            if (preg_match_all(Wordlists::REPEATED_REVIEWER, $allText) >= 2) {
                array_push($issues, ...$this->collectPatternIssues(
                    Wordlists::REPEATED_REVIEWER,
                    $allText,
                    $body,
                    'meta_outlet',
                    static fn (string $m): string => "Avoid repeating \"{$m}\"; name the testing publication once or describe the tested behavior directly."
                ));
            }
            if (preg_match_all(Wordlists::REPEATED_REVIEW, $allText) >= 2) {
                array_push($issues, ...$this->collectPatternIssues(
                    Wordlists::REPEATED_REVIEW,
                    $allText,
                    $body,
                    'meta_outlet',
                    static fn (string $m): string => "Avoid repeating \"{$m}\"; attribute claims to the named publication or tester directly."
                ));
            }
        }

        if ($rules->isEnabled('vague_attribution')) {
            array_push($issues, ...$this->collectPatternIssues(
                $rules->vagueAttributionPattern(),
                $allText,
                $body,
                'vague_attribution',
                static fn (string $m): string => "Replace vague anonymous attribution (\"{$m}\") with a specific named source or omit the claim."
            ));
        }

        $paragraphs = TextTools::paragraphs($body);
        if ($paragraphs !== []) {
            $opening = $paragraphs[0];
            if ($rules->isEnabled('opening_preamble') && preg_match(Wordlists::BOILERPLATE_OPENING_PREAMBLE, $opening, $match)) {
                $issues[] = $this->issue('opening_preamble', "Open directly with the concrete development instead of a generic preamble (\"{$match[0]}\").", $this->matchContext($body, $match[0]));
            } elseif ($rules->isEnabled('opening_contrast') && preg_match(Wordlists::BOILERPLATE_OPENING_CONTRAST, $opening, $match)) {
                $issues[] = $this->issue('opening_contrast', "Rewrite the opening paragraph without formulaic contrast phrasing (\"{$match[0]}\"); state the concrete fact directly.", $this->matchContext($body, $match[0]));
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
        return $this->checkWithResults($draft);
    }

    /**
     * 复用同一稿件的原创度结果。宿主已有专属数字核验时可仅关闭通用核验，保留事实原文供其余规则使用。
     * 两项参数均由调用方显式传入，不能由模型生成的稿件字段控制。
     *
     * @param  array{metrics: array, issues: list<array<string, mixed>>}|null  $originality
     */
    public function checkWithResults(array $draft, ?array $originality = null, bool $checkNumbers = true): GateResult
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
        if ($rules->isEnabled('prompt_leak')) {
            array_push($issues, ...$this->collectPatternIssues(
                $rules->promptLeakPattern(),
                $allText,
                $body,
                'prompt_leak',
                static fn (string $m): string => "Remove boilerplate/forbidden phrasing (\"{$m}\"), invented interviews, links, and placeholders."
            ));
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
        if ($checkNumbers && isset($draft['facts_text']) && $draft['facts_text'] !== '' && $rules->isEnabled('number_check')) {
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
        if ($originality !== null || ! empty($draft['sources']) || ! empty($draft['site_texts']) || $rules->isEnabled('repeat_8gram')) {
            $orig = $originality ?? ($this->originalityGate ?? new OriginalityGate($config, $rules))->check(
                $title,
                $body,
                (array) ($draft['sources'] ?? []),
                (array) ($draft['allowed_quotes'] ?? []),
                (array) ($draft['site_texts'] ?? []),
            );
            $metrics = array_merge($metrics, $orig['metrics']);
            foreach ($orig['issues'] as $oi) {
                $extra = [];
                if (isset($oi['detail'])) {
                    $extra['detail'] = (string) $oi['detail'];
                }
                if (! empty($oi['sentence'])) {
                    $extra['sentence'] = (string) $oi['sentence'];
                }
                if (! empty($oi['matched'])) {
                    $extra['matched'] = (string) $oi['matched'];
                }
                $issues[] = $this->issue((string) ($oi['type'] ?? 'originality'), (string) ($oi['fix'] ?? $oi['detail']), $extra);
            }
        }

        // 站内标题查重与标题空洞尾缀/套路校验
        if (! empty($draft['recent_titles']) && $rules->isEnabled('title_similarity')) {
            $threshold = (float) ($cfg['site_title_similarity'] ?? 72.0);
            if ($closest = TitleSimilarity::closest($title, (array) $draft['recent_titles'], $threshold)) {
                $issues[] = $this->issue('title_similarity', "Headline is too close to existing article \"{$closest}\". Write a distinct, specific headline.");
            }
        }
        if ($rules->isEnabled('bland_title_suffix') && ($blandSuffix = self::blandTitleSuffix($title)) !== null) {
            $issues[] = $this->issue('bland_title_suffix', "Remove hollow headline filler ending (\"{$blandSuffix}\"); end on a concrete verified figure, stake, or outcome.");
        }
        if (! empty($draft['avoid_title_patterns']) && ($matchedPattern = self::matchesTitlePattern($title, (array) $draft['avoid_title_patterns'])) !== null) {
            $issues[] = $this->issue('title_pattern', "Headline uses overused site pattern \"{$matchedPattern}\"; switch to a fresh angle or structure.");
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
        $semicolon = 0;
        $how = 0;
        $why = 0;
        $yesno = 0;
        $questionMark = 0;
        $imperative = 0;
        $verbCounts = [];

        foreach ($titles as $t) {
            if (str_contains($t, ':')) {
                $colon++;
            }
            if (str_contains($t, ';')) {
                $semicolon++;
            }
            if (preg_match('/^how\b/i', $t)) {
                $how++;
            }
            if (preg_match('/^why\b/i', $t)) {
                $why++;
            }
            if (preg_match(Wordlists::TITLE_YESNO_OPENER, $t)) {
                $yesno++;
            }
            if (str_ends_with($t, '?')) {
                $questionMark++;
            }
            if (preg_match(Wordlists::TITLE_IMPERATIVE_OPENER, $t)) {
                $imperative++;
            }
            if ($verbPattern !== null && preg_match_all($verbPattern, $t, $m)) {
                foreach (array_unique(array_map('strtolower', $m[1])) as $v) {
                    $verbCounts[$v] = ($verbCounts[$v] ?? 0) + 1;
                }
            }
        }

        $patterns = [];
        if ($colon >= 3 && ($colon / $total) >= 0.15) {
            $patterns[] = 'colon';
        }
        if ($semicolon >= 3 && ($semicolon / $total) >= 0.15) {
            $patterns[] = 'semicolon';
        }
        if ($how >= 3 && ($how / $total) >= 0.15) {
            $patterns[] = 'how_opener';
        }
        if ($why >= 3 && ($why / $total) >= 0.15) {
            $patterns[] = 'why_opener';
        }
        if ($yesno >= 4 && ($yesno / $total) > 0.20) {
            $patterns[] = 'yesno_opener';
        }
        if ($questionMark >= 5 && ($questionMark / $total) > 0.20) {
            $patterns[] = 'question_mark';
        }
        if ($imperative >= 3 && ($imperative / $total) >= 0.15) {
            $patterns[] = 'imperative_opener';
        }
        foreach ($verbCounts as $verb => $count) {
            if ($count >= 3 && ($count / $total) >= 0.16) {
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
            if ($pattern === 'semicolon' && str_contains($t, ';')) {
                return 'semicolon';
            }
            if ($pattern === 'how_opener' && preg_match('/^how\b/i', $t)) {
                return 'how_opener';
            }
            if ($pattern === 'why_opener' && preg_match('/^why\b/i', $t)) {
                return 'why_opener';
            }
            if ($pattern === 'yesno_opener' && preg_match(Wordlists::TITLE_YESNO_OPENER, $t)) {
                return 'yesno_opener';
            }
            if ($pattern === 'question_mark' && str_ends_with($t, '?')) {
                return 'question_mark';
            }
            if ($pattern === 'imperative_opener' && preg_match(Wordlists::TITLE_IMPERATIVE_OPENER, $t)) {
                return 'imperative_opener';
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

    /** 检测标题是否以空洞公文凑字数套话收尾 */
    public static function blandTitleSuffix(string $title): ?string
    {
        $t = trim($title);
        if ($t !== '' && preg_match(Wordlists::TITLE_BLAND_SUFFIXES, $t, $m) === 1) {
            return trim($m[1]);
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
        if ($tLen < 32 || $tLen > 88) {
            $issues[] = "Headline length {$tLen} is outside 32–88 characters; aim for a natural 38–78 character headline.";
        }
        if (self::incompleteTitle($title)) {
            $issues[] = 'Headline appears incomplete or truncated; write a complete, specific headline.';
        }
        if ($blandSuffix = self::blandTitleSuffix($title)) {
            $issues[] = "Headline ends with hollow filler (\"{$blandSuffix}\"); end on a concrete figure, stake, or outcome.";
        }
        if ($matched = self::matchesTitlePattern($title, $avoidPatterns)) {
            $issues[] = "Headline uses overused pattern \"{$matched}\"; choose a distinct angle and sentence structure.";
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

    /**
     * 清理源标题中偶发残留的 CDATA 包裹、HTML 标签与多余空白。
     */
    public static function cleanHeadlineText(string $title): string
    {
        $clean = preg_replace('/^\s*<!\[CDATA\[(.*?)\]\]>\s*$/su', '$1', $title) ?? $title;
        $clean = str_replace(['<![CDATA[', ']]>'], '', $clean);
        $clean = html_entity_decode(strip_tags($clean), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', $clean));
    }

    /**
     * 对候选标题做确定性新闻吸引力与合规评分（零外部请求，毫秒级择优）。
     *
     * @param  array{
     *   recent_titles?: iterable<string>,
     *   avoid_patterns?: list<string>,
     *   facts_text?: string,
     *   source_title?: string,
     *   search_intent?: string,
     *   min_len?: int,
     *   max_len?: int,
     * }  $context
     */
    public function scoreHeadline(string $title, array $context = []): float
    {
        $t = self::cleanHeadlineText($title);
        if ($t === '' || self::incompleteTitle($t)) {
            return -100.0;
        }

        $rules = $this->rules ?? new RuleSet;
        $cfg = ($this->config ?? new ContentConfig)->gates();
        $minLen = (int) ($context['min_len'] ?? 32);
        $maxLen = (int) ($context['max_len'] ?? 88);
        $len = mb_strlen($t);

        if ($this->promptLeakIssue($t) !== null
            || preg_match(Wordlists::FOREIGN_SCRIPT, $t) === 1
            || preg_match($rules->placeholderPattern(), $t) === 1) {
            return -100.0;
        }

        foreach ($rules->avoidTerms() as $term) {
            if ($term !== '' && preg_match('/\b'.preg_quote($term, '/').'\b/i', $t) === 1) {
                return -100.0;
            }
        }

        $factsText = trim((string) ($context['facts_text'] ?? ''));
        if ($factsText !== '' && $rules->isEnabled('number_check')) {
            if (($this->numberCheck ?? new NumberCheck)->issues($t, $factsText) !== []) {
                return -100.0;
            }
            if ($rules->isEnabled('unverified_100_percent')
                && preg_match('/\b100\s*%/u', $t) === 1
                && preg_match('/\b100\s*(?:%|percent\b)/iu', TextTools::blockPlainText($factsText)) !== 1) {
                return -100.0;
            }
        }

        $score = 0.0;

        if ($len < $minLen || $len > $maxLen) {
            $score -= 60.0;
        } elseif ($len >= 38 && $len <= 78) {
            $score += 25.0;
        } else {
            $score += 12.0;
        }

        $recentTitles = $context['recent_titles'] ?? [];
        $siteThreshold = (float) ($cfg['site_title_similarity'] ?? 72.0);
        if (TitleSimilarity::closest($t, $recentTitles, $siteThreshold) !== null) {
            $score -= 80.0;
        }

        $sourceTitle = self::cleanHeadlineText((string) ($context['source_title'] ?? ''));
        if ($sourceTitle !== '') {
            $sourceThreshold = (float) ($cfg['source_title_similarity'] ?? 70.0);
            if (TitleSimilarity::closest($t, [$sourceTitle], $sourceThreshold) !== null) {
                $score -= 80.0;
            }
        }

        $avoidPatterns = array_values(array_filter(array_map('strval', (array) ($context['avoid_patterns'] ?? []))));
        if (self::matchesTitlePattern($t, $avoidPatterns) !== null) {
            $score -= 45.0;
        }
        if (self::blandTitleSuffix($t) !== null) {
            $score -= 35.0;
        }
        if (preg_match($rules->aiClichePattern(), $t) === 1) {
            $score -= 40.0;
        }

        // 1. 具体已核实数字与硬核单位加分；丢失原题非年份关键数字或洗成模糊形容词重扣分
        $hasDigit = preg_match('/\d/', $t) === 1;
        $srcHasKeyNumber = $sourceTitle !== '' && preg_match('/(?<!\d)(?!20[23]\d\b)\d+(?:[.,]\d+)?/', $sourceTitle) === 1;
        if ($hasDigit) {
            $score += 14.0;
            if (preg_match('/(?:[$£€]\s?\d|\d\s?%|\b\d+(?:\.\d+)?\s*(?:million|billion|trillion|miles?|km|kWh|kW|mph|days?|hours?|months?|years?|ft|inches|in|lbs|bp|points?)\b)/i', $t) === 1) {
                $score += 5.0;
            }
            if ($srcHasKeyNumber) {
                $score += 6.0;
            } elseif ($sourceTitle !== '' && preg_match('/\d/', $sourceTitle) === 1) {
                $score += 3.0;
            }
        } else {
            if ($srcHasKeyNumber) {
                $score -= 22.0;
            }
            if (preg_match('/\b(?:low-cost|affordable|budget-friendly|major|significant|substantial|various|multiple|several)\b/i', $t) === 1) {
                $score -= 6.0;
            }
        }

        // 2. 反差连接词与强动作动词加分，温吞公文腔与法规代号起手降权
        if (preg_match('/\b(?:vs\.?|versus|but|yet|despite|without|amid|after|before|over|under|against|instead)\b/i', $t) === 1) {
            $score += 8.0;
        }
        if (preg_match('/\b(?:cuts?|slashes|drops?|falls?|jumps?|surges?|beats?|misses|blocks?|bans?|halts?|delays?|recalls?|doubles?|halves|saves?|outlasts?|outranges?|exposes?|breaks?|seals?|warns?|fines?|sues?)\b/i', $t) === 1) {
            $score += 7.0;
        }
        if (preg_match(Wordlists::TITLE_WEAK_PHRASES, $t) === 1) {
            $score -= 14.0;
        }
        if (preg_match('/^(?:Regulation\s+[A-Z]|Section\s+\d+|Rule\s+\d+|Article\s+\d+)\s+(?:sets?|outlines?|establishes?|provides?|addresses?)\b/i', $t) === 1) {
            $score -= 12.0;
        }

        // 3. 读者切身利害视角与意图契合的精准设问/破误区加分
        if (preg_match('/\b(?:you|your|buyers?|owners?|drivers?|shoppers?|borrowers?|depositors?|cardholders?|homeowners?|renters?|households?|investors?|retirees?|patients?|fleets?|workers?|fans?|fees?|refunds?|warranty|penalt(?:y|ies)|deadlines?|bills?|tax(?:es)?)\b/i', $t) === 1) {
            $score += 6.0;
        }

        $intent = strtolower(trim((string) ($context['search_intent'] ?? '')));
        $isQuestion = str_ends_with($t, '?');
        if ($isQuestion && in_array($intent, ['how_to', 'explainer', 'comparison', 'impact', ''], true)) {
            $score += 5.0;
        }
        if (preg_match('/^(?:Why\b|What\s+Happens\s+When\b|Before\s+You\b|When\s+a\b|Who\s+Pays\b)/i', $t) === 1) {
            $score += 4.0;
        }

        return $score;
    }

    /**
     * 从主标题与同次生成的 title_candidates 中选出合规且最具吸引力的标题（零额外 API 调用）。
     *
     * @param  iterable<mixed>  $candidates
     * @param  array<string, mixed>  $context
     */
    public function pickBestHeadline(string $primaryTitle, iterable $candidates = [], array $context = []): string
    {
        $pool = [];
        $primaryClean = self::cleanHeadlineText($primaryTitle);
        if ($primaryClean !== '') {
            $pool[] = $primaryClean;
        }

        foreach ($candidates as $cand) {
            if (! is_string($cand) && ! is_numeric($cand)) {
                continue;
            }
            $c = self::cleanHeadlineText((string) $cand);
            if ($c !== '' && ! in_array($c, $pool, true)) {
                $pool[] = $c;
            }
        }

        if ($pool === []) {
            return trim($primaryTitle);
        }

        $bestTitle = $pool[0];
        $bestScore = $this->scoreHeadline($bestTitle, $context);

        foreach (array_slice($pool, 1) as $option) {
            $optionScore = $this->scoreHeadline($option, $context);
            if ($optionScore > $bestScore) {
                $bestScore = $optionScore;
                $bestTitle = $option;
            }
        }

        return $bestTitle;
    }

    /**
     * 从 metadataFixer 的 3 选 1 候选中按「零违规优先 + 新闻吸引力最高分」择优（替代无脑取第 1 个）。
     *
     * @param  iterable<array<string, mixed>>  $candidates
     * @param  iterable<string>  $recentTitles
     * @param  list<string>  $avoidPatterns
     * @param  array{
     *   excerpt_key?: string,
     *   baseline_issue_count?: int,
     *   facts_text?: string,
     *   source_title?: string,
     *   search_intent?: string,
     * }  $context
     * @return array{title: string, excerpt: string, issues: list<string>, score: float}|null
     */
    public function pickBestMetadataCandidate(
        iterable $candidates,
        iterable $recentTitles = [],
        array $avoidPatterns = [],
        array $context = []
    ): ?array {
        $excerptKey = (string) ($context['excerpt_key'] ?? 'excerpt');
        $maxAllowedIssues = isset($context['baseline_issue_count'])
            ? max(0, (int) $context['baseline_issue_count'] - 1)
            : PHP_INT_MAX;
        $factsText = trim((string) ($context['facts_text'] ?? ''));
        $rules = $this->rules ?? new RuleSet;

        $best = null;
        foreach ($candidates as $item) {
            if (! is_array($item)) {
                continue;
            }
            $title = self::cleanHeadlineText((string) ($item['title'] ?? ''));
            $excerpt = trim((string) ($item[$excerptKey] ?? ($item['excerpt'] ?? ($item['dek'] ?? ''))));
            if ($title === '' || $excerpt === '') {
                continue;
            }

            $issues = $this->metadataIssues($title, $excerpt, $recentTitles, $avoidPatterns);
            if ($factsText !== '' && $rules->isEnabled('number_check')) {
                foreach (($this->numberCheck ?? new NumberCheck)->issues($title."\n".$excerpt, $factsText) as $numIssue) {
                    $issues[] = $numIssue;
                }
            }

            $issueCount = count($issues);
            if ($issueCount > $maxAllowedIssues) {
                continue;
            }

            $score = $this->scoreHeadline($title, array_merge($context, [
                'recent_titles' => $recentTitles,
                'avoid_patterns' => $avoidPatterns,
            ]));

            if ($best === null
                || $issueCount < count($best['issues'])
                || ($issueCount === count($best['issues']) && $score > $best['score'])) {
                $best = [
                    'title' => $title,
                    'excerpt' => $excerpt,
                    'issues' => $issues,
                    'score' => $score,
                ];
            }
        }

        return $best;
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
            'bland_title_suffix', 'title_pattern', 'ai_recap_opener', 'monotone_rhythm',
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
     * 软门禁：段首 `That/Those/These [抽象名词]` 机械复述体检测（单篇命中 >= $minHits 次触发）。
     * 重要：仅在写稿/修订闭环调用，严禁挂在终局落库硬门禁。
     */
    public static function aiRecapOpenerIssue(string $body, int $minHits = 2): ?string
    {
        $hits = 0;
        foreach (TextTools::paragraphs($body) as $paragraph) {
            if (preg_match(Wordlists::AI_RECAP_OPENERS, trim($paragraph)) === 1) {
                $hits++;
                if ($hits >= $minHits) {
                    return 'Vary paragraph openings instead of repeating "That/Those/These [noun]..." summary recaps across sections.';
                }
            }
        }

        return null;
    }

    /**
     * 软门禁：段长机械节拍器检测（段落数 >= $minParagraphs 且词数变异系数 CV < $minCv 时触发）。
     * 重要：仅在写稿/修订闭环调用，严禁挂在终局落库硬门禁。
     */
    public static function monotoneRhythmIssue(string $body, float $minCv = 0.20, int $minParagraphs = 6): ?string
    {
        $paragraphs = TextTools::paragraphs(TextTools::narrativeHtml($body));
        if (count($paragraphs) < $minParagraphs) {
            return null;
        }

        $lengths = [];
        foreach ($paragraphs as $p) {
            $lengths[] = (float) TextTools::wordCount($p);
        }
        $n = count($lengths);
        $mean = array_sum($lengths) / $n;
        if ($mean <= 0.0) {
            return null;
        }

        $variance = 0.0;
        foreach ($lengths as $len) {
            $variance += ($len - $mean) ** 2;
        }
        $cv = sqrt($variance / $n) / $mean;

        if ($cv < $minCv) {
            return sprintf(
                'Break uniform paragraph pacing (CV=%.2f): add 1-2 crisp 12-25 word beats and merge one 70-100 word analytical paragraph.',
                $cv
            );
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
     * 判断修订后的重合是否仅为"整体 8g/5g 均达标、仅孤立短片段（<= $hardMaxRun 词）重合"。
     *
     * @param  array<string, mixed>  $metrics
     * @param  array<string, mixed>  $cfg
     */
    public static function isMildIsolatedRunOverlap(array $metrics, array $cfg = [], int $hardMaxRun = 14): bool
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
     * 将修订后重检结果拆分为阻断红线与可放行软瑕疵（防建站期孤立短重合误删，同时硬阻断破第四面墙/缺料审计腔/元报道指代）。
     *
     * @return array{blocking: list<array<string, mixed>>, warnings: list<array<string, mixed>>}
     */
    public static function partitionAfterRevision(GateResult $result, array $cfg = [], int $hardMaxRun = 14): array
    {
        $blockingRules = ['min_words', 'missing_h2', 'overlap', 'overlap_sentence', 'self', 'prompt_leak', 'missing_info_meta', 'meta_outlet', 'placeholder', 'first_person', 'foreign_script', 'bland_title_suffix'];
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

    /**
     * 对同一规则最多收集 $maxPerRule 条不同句子上下文的违规项，避免局部修补清完第 1 处后撞第 2 处回退全文重写。
     *
     * @param  callable(string): string  $messageFn
     * @return list<array<string, mixed>>
     */
    private function collectPatternIssues(
        string $pattern,
        string $searchText,
        string $body,
        string $rule,
        callable $messageFn,
        int $maxPerRule = 3,
        bool $stripQuotes = false,
    ): array {
        if (! preg_match_all($pattern, $searchText, $matches) || empty($matches[0])) {
            return [];
        }

        $issues = [];
        $seenSentences = [];
        $sentences = $body !== '' ? TextTools::sentences($body) : [];
        $paragraphs = $body !== '' ? TextTools::paragraphs($body) : [];

        // 优先从正文按句子/段落扫描独立命中句，确保同篇多处同一短语也能逐句定位
        foreach ($sentences as $sentence) {
            $scanTarget = $stripQuotes ? TextTools::stripQuotedSpans($sentence) : $sentence;
            if (preg_match($pattern, $scanTarget, $m) === 1) {
                $key = mb_strtolower($sentence);
                if (! isset($seenSentences[$key])) {
                    $seenSentences[$key] = true;
                    $issues[] = $this->issue($rule, $messageFn($m[0]), ['matched' => $m[0], 'sentence' => $sentence]);
                    if (count($issues) >= $maxPerRule) {
                        return $issues;
                    }
                }
            }
        }

        if ($issues === [] && $paragraphs !== []) {
            foreach ($paragraphs as $paragraph) {
                $scanTarget = $stripQuotes ? TextTools::stripQuotedSpans($paragraph) : $paragraph;
                if (preg_match($pattern, $scanTarget, $m) === 1) {
                    $key = mb_strtolower($paragraph);
                    if (! isset($seenSentences[$key])) {
                        $seenSentences[$key] = true;
                        $issues[] = $this->issue($rule, $messageFn($m[0]), ['matched' => $m[0], 'sentence' => $paragraph]);
                        if (count($issues) >= $maxPerRule) {
                            return $issues;
                        }
                    }
                }
            }
        }

        if ($issues === []) {
            $seenMatched = [];
            foreach ($matches[0] as $raw) {
                $key = mb_strtolower((string) $raw);
                if (isset($seenMatched[$key])) {
                    continue;
                }
                $seenMatched[$key] = true;
                $issues[] = $this->issue($rule, $messageFn((string) $raw), $this->matchContext($body, (string) $raw, $stripQuotes));
                if (count($issues) >= $maxPerRule) {
                    break;
                }
            }
        }

        return $issues;
    }

    /**
     * 提取命中的具体词句上下文，供 ParagraphRevision 精准定位单段或多段局部修订。
     *
     * @return array{matched: string, sentence?: string}
     */
    private function matchContext(string $body, string $matched, bool $stripQuotes = false): array
    {
        $ctx = ['matched' => $matched];
        if ($body !== '' && $matched !== '') {
            foreach (TextTools::sentences($body) as $sentence) {
                $scanTarget = $stripQuotes ? TextTools::stripQuotedSpans($sentence) : $sentence;
                if (stripos($scanTarget, $matched) !== false) {
                    $ctx['sentence'] = $sentence;

                    return $ctx;
                }
            }
            foreach (TextTools::paragraphs($body) as $paragraph) {
                $scanTarget = $stripQuotes ? TextTools::stripQuotedSpans($paragraph) : $paragraph;
                if (stripos($scanTarget, $matched) !== false) {
                    $ctx['sentence'] = $paragraph;

                    return $ctx;
                }
            }
        }

        return $ctx;
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function issue(string $rule, string $message, array $extra = []): array
    {
        return array_merge(['rule' => $rule, 'severity' => 'revise', 'message' => $message, 'fix' => $message], $extra);
    }
}
