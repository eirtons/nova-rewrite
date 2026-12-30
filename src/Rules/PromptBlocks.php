<?php

namespace Inova\NovaRewrite\Rules;

/**
 * 静态 Prompt 积木（严格保持 system 消息逐字节静态以命中 Prompt Cache）。
 * 动态变量（target_words / layout_rhythm / recent_h2_samples 等）一律放入 user JSON。
 */
final class PromptBlocks
{
    /**
     * 配平后的跨垂类通用 H2 叙事骨架库（41 套，2/3/4/5 节均衡分布：2 节 9 套 / 3 节 12 套 / 4 节 11 套 / 5 节 9 套；
     * 与 30 种版式变体互质 gcd(41, 30) = 1；零垂类硬编码，淘汰 "Match the X to your Y" 等高频模板短语）。
     *
     * @var list<list<string>>
     */
    public const STRUCTURE_HINTS = [
        // 2 节深度叙事骨架（9 套，22.0%）
        ['Core development and verified record', 'Wider context and practical consequences'],
        ['How the mechanism works in practice', 'Constraints, rivals and next milestones'],
        ['Key figures behind the shift', 'Consequences for affected readers'],
        ['What changed on the ground', 'Trade-offs and unresolved questions'],
        ['Opening move and verified terms', 'Competing approaches and upcoming checkpoints'],
        ['Inside the findings and baseline numbers', 'Operational implications ahead'],
        ['Primary decision and supporting evidence', 'Longer-term scope and timelines'],
        ['What triggered the change', 'Costs, limits and reader impact'],
        ['Immediate takeaway and record', 'Structural hurdles and schedule ahead'],
        // 3 节精炼叙事骨架（12 套，29.3%）
        ['Core shift and verified details', 'How it compares with existing options', 'Practical implications ahead'],
        ['What led to this development', 'Inside the key figures and terms', 'What changes next for readers'],
        ['Main finding and real-world scope', 'Technical constraints and caveats', 'Upcoming tests and milestones'],
        ['Immediate decision and affected groups', 'Underlying operational mechanics', 'Key risks and next checkpoints'],
        ['Defining outcome and verified record', 'Strategic consequences for the field', 'Signals to follow next'],
        ['Breaking down the announced changes', 'Cost, access and compatibility impact', 'Open questions remaining'],
        ['Why this update drew attention', 'Evidence and competing perspectives', 'Timeline for wider rollout'],
        ['Primary challenge and new approach', 'Measured limits and trade-offs', 'Where the effort heads next'],
        ['Headline result and context', 'Decisive drivers behind the outcome', 'Longer-term outlook'],
        ['Opening stakes and scope', 'Supporting benchmarks and conditions', 'Friction points for adopters'],
        ['What the record establishes', 'Comparison across options or peers', 'Next scheduled disclosures'],
        ['Direct effect on everyday decisions', 'Underlying rules and pricing', 'Decisions still pending'],
        // 4 节标准分解骨架（11 套，26.8% —— 打破旧 61% 垄断）
        ['What changed and who is affected', 'How the mechanics work', 'Comparison with earlier approaches', 'Open questions and next milestones'],
        ['The announcement in detail', 'Why this timing matters', 'How peers and rivals compare', 'Practical constraints ahead'],
        ['Key findings and scope', 'Methodology and evidence limits', 'Real-world implications', 'Unresolved issues to track'],
        ['What triggered the shift', 'Breakdown of the main terms or specs', 'Who stands to gain or adjust', 'Timeline and upcoming checkpoints'],
        ['Primary decision and scope', 'Costs, specs or rules involved', 'Practical impact on day-to-day choices', 'Potential risks and next steps'],
        ['Immediate takeaway for readers', 'How the numbers stack up', 'Structural challenges underneath', 'Signals to follow next'],
        ['Main change and affected groups', 'Underlying process or design shift', 'Market and historical context', 'Key deadlines and milestones'],
        ['Central claim or launch', 'Evidence and verified specifications', 'Where it fits in the wider field', 'Remaining unknowns'],
        ['Scope of the revision', 'Day-to-day workflow impact', 'Cost and compatibility details', 'Decisions still pending'],
        ['What sets this release apart', 'Pricing, access and availability', 'Rival offerings in the same tier', 'Questions users still face'],
        ['Background leading up to the move', 'Concrete terms and figures', 'Regional or segment variations', 'Follow-on effects to monitor'],
        // 5 节快节奏细分骨架（9 套，22.0%）
        ['Immediate headline shift', 'Verified specs and figures', 'How the mechanism operates', 'Comparison with peer options', 'Schedule and next checkpoints'],
        ['What triggered the update', 'Who faces direct impact', 'Financial or resource terms', 'Friction points and caveats', 'Signals to follow next'],
        ['Core result from the record', 'Key turning points', 'Participant reactions', 'Broader standing or market effect', 'Upcoming calendar milestones'],
        ['Main proposal and scope', 'Rule or feature breakdown', 'How prior practices differed', 'Practical rollout hurdles', 'Unresolved issues ahead'],
        ['Opening move and stakes', 'Measured outcomes so far', 'Design or process compromises', 'Competing alternatives', 'Markers of progress ahead'],
        ['Primary problem addressed', 'Step-by-step operating sequence', 'Eligibility and boundary conditions', 'Early adoption barriers', 'Next review windows'],
        ['Announcement and immediate scope', 'Verified cost and timeline data', 'Stakeholder adjustments', 'Regional or tier differences', 'Pending policy checks'],
        ['Key finding at a glance', 'Data behind the shift', 'Where skeptics raise doubts', 'Practical trade-offs', 'Calendar checkpoints ahead'],
        ['Headline threshold reached', 'How teams or buyers qualify', 'Limits in current testing', 'Industry response', 'Items left for future updates'],
    ];

    /**
     * 30 种跨垂类版式变体（支持传入 recent_layout_variants 避撞，并强注入不对称段长节奏）。
     *
     * @var list<string>
     */
    public const LAYOUT_VARIANTS = [
        'clean_prose',
        'lead_bullets',
        'mid_bullets',
        'closing_bullets',
        'compact_two_col_table',
        'compact_three_col_table',
        'timeline_ol',
        'workflow_ol',
        'subsection_deep_dive',
        'multi_subsection',
        'question_h2',
        'question_with_list',
        'question_with_table',
        'blockquote_early',
        'blockquote_mid',
        'pros_cons_h3',
        'before_after_h3',
        'stakeholder_h3',
        'short_vs_long_term_h3',
        'key_terms_ul',
        'numbers_breakdown_ul',
        'checklist_ul',
        'dual_list_rhythm',
        'short_punchy_sections',
        'long_form_narrative',
        'table_plus_bullets',
        'quote_plus_subsections',
        'status_and_next_h3',
        'segment_tier_h3',
        'timeline_plus_table',
    ];

    /** @return list<list<string>> */
    public static function structureHints(): array
    {
        return self::STRUCTURE_HINTS;
    }

    /** @return list<string> */
    public static function layoutVariants(): array
    {
        return self::LAYOUT_VARIANTS;
    }

    /** @return list<string> */
    public static function allTemplateHeadings(): array
    {
        $headings = [];
        foreach (self::STRUCTURE_HINTS as $hint) {
            foreach ($hint as $line) {
                $headings[] = $line;
            }
        }

        return array_values(array_unique($headings));
    }

    /**
     * 选择与近期 H2 样本和节数不碰撞的骨架（支持联动 targetWords，长稿优先 4–5 节，打破 5 节占比过低瓶颈）。
     *
     * @param  list<string>  $recentH2Samples
     * @return list<string>
     */
    public static function structureHintFor(int $seed, array $recentH2Samples = [], int $targetWords = 0): array
    {
        $pool = self::STRUCTURE_HINTS;
        if ($targetWords > 0) {
            if ($targetWords < 600) {
                $filtered = array_values(array_filter($pool, static fn (array $h): bool => count($h) <= 3));
            } elseif ($targetWords >= 750) {
                $filtered = array_values(array_filter($pool, static fn (array $h): bool => count($h) >= 4));
            } else {
                $filtered = array_values(array_filter($pool, static fn (array $h): bool => count($h) >= 2 && count($h) <= 4));
            }
            if ($filtered !== []) {
                $pool = $filtered;
            }
        }

        $count = count($pool);
        $base = abs($seed) % $count;
        if ($recentH2Samples === []) {
            return $pool[$base];
        }

        $recentLower = array_map(static fn (string $h): string => strtolower(trim($h)), $recentH2Samples);
        $recentCounts = [];
        foreach ($recentLower as $h) {
            foreach (preg_split('/[^a-z0-9]+/', $h, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $w) {
                if (strlen($w) >= 4) {
                    $recentCounts[$w] = ($recentCounts[$w] ?? 0) + 1;
                }
            }
        }

        for ($offset = 0; $offset < $count; $offset++) {
            $candidate = $pool[($base + $offset) % $count];
            $collides = false;
            foreach ($candidate as $line) {
                $lower = strtolower($line);
                if (in_array($lower, $recentLower, true)) {
                    $collides = true;
                    break;
                }
                $sharedRare = 0;
                foreach (preg_split('/[^a-z0-9]+/', $lower, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $w) {
                    if (strlen($w) >= 5 && ($recentCounts[$w] ?? 0) >= 2) {
                        $sharedRare++;
                    }
                }
                if ($sharedRare >= 2) {
                    $collides = true;
                    break;
                }
            }
            if (! $collides) {
                return $candidate;
            }
        }

        return $pool[$base];
    }

    /**
     * 选择与近期版式变体不连续重复的版式（避免单站连续 3–5 篇同一结构签名）。
     *
     * @param  list<string>  $recentLayoutVariants
     */
    public static function layoutVariantFor(int $seed, array $recentLayoutVariants = []): string
    {
        $count = count(self::LAYOUT_VARIANTS);
        $base = abs($seed) % $count;
        if ($recentLayoutVariants === []) {
            return self::LAYOUT_VARIANTS[$base];
        }

        $recent = array_map(static fn (string $v): string => strtolower(trim($v)), array_slice($recentLayoutVariants, 0, 5));
        for ($offset = 0; $offset < $count; $offset++) {
            $candidate = self::LAYOUT_VARIANTS[($base + $offset) % $count];
            if (! in_array($candidate, $recent, true)) {
                return $candidate;
            }
        }

        return self::LAYOUT_VARIANTS[$base];
    }

    public static function layoutVariantsBlock(): string
    {
        return <<<'TEXT'
## Structural Variety & Asymmetric Paragraph Pacing (CV > 0.30)
- Follow "structure_hint" section count (2 to 5 affirmative <h2> headings — when "structure_hint" provides 5 headings and "target_words" >= 750, keep all 5 distinct <h2> sections instead of collapsing them to 3–4), rewriting every <h2> into specific, entity-grounded prose that avoids "recent_h2_samples" and "Match X to Y" formulas.
- Break uniform ~47-word paragraph metronome pacing (target paragraph word-count CV > 0.30): include at least TWO crisp 12–25 word single-sentence beats alongside at least ONE fuller 70–105 word analytical paragraph. NEVER open consecutive paragraphs with "That/Those/These [abstract noun]..." recaps.
- Follow input "layout_variant" without inventing facts (use a compact <table> with <thead>/<tbody> only when verified comparable specs/dates/figures exist, otherwise a concise <ul>):
  - "clean_prose": clean asymmetric narrative paragraphs under entity-specific <h2> headings; no lists or tables.
  - "lead_bullets": 1–2 opening paragraphs, one compact <ul> (3–5 bold lead-in points), then narrative sections.
  - "mid_bullets": narrative opening, then a mid-article <ul> unpacking 3–5 concrete facts under the core <h2>.
  - "closing_bullets": narrative prose closing with a crisp <ul> of 2–4 concrete milestones or checkpoints.
  - "compact_two_col_table": one 2-column <table> of verified specs, rules, or dates alongside asymmetric prose.
  - "compact_three_col_table": one 3-column comparison <table> grounded strictly in verified figures or options.
  - "timeline_ol": numbered <ol> with bold lead-ins laying out chronological developments or milestones.
  - "workflow_ol": numbered <ol> with bold lead-ins explaining the process or procedure step by step.
  - "subsection_deep_dive": divide one core <h2> into 2–3 focused <h3> subheadings unpacking mechanics.
  - "multi_subsection": give two major <h2> sections 2 tight <h3> subheadings each.
  - "question_h2": concrete, entity-specific reader-question <h2> headings ("How...", "When...", "What changes for...").
  - "question_with_list": entity-specific question <h2> headings plus one concise mid-article <ul>.
  - "question_with_table": entity-specific question <h2> headings plus one compact 2-column <table>.
  - "blockquote_early": one complete attributed verbatim <blockquote><p>…</p></blockquote> (>=10 words, capitalized start) after the opening.
  - "blockquote_mid": anchor the middle section around one complete attributed verbatim <blockquote><p>…</p></blockquote>.
  - "pros_cons_h3": under one <h2>, pair two balanced <h3> subheadings for verified gains vs limits/risks.
  - "before_after_h3": two <h3> subheadings contrasting prior conditions against the new state.
  - "stakeholder_h3": 2–3 brief <h3> subheadings split by affected group.
  - "short_vs_long_term_h3": two <h3> subheadings separating immediate effects from longer-term structural impact.
  - "key_terms_ul": compact <ul> clarifying 3–4 concrete terms or metrics from verified facts.
  - "numbers_breakdown_ul": one crisp mid-article <ul> gathering verified figures and dates.
  - "checklist_ul": one 3–5 item verification or preparation <ul> with bold lead-ins grounded in verified facts.
  - "dual_list_rhythm": one short factual <ul> early and one ordered <ol> later, separated by asymmetric prose.
  - "short_punchy_sections": 4–5 tight <h2> sections mixing brief 12–22 word beats with 2–3 sentence paragraphs.
  - "long_form_narrative": 2 broad, deeply reported <h2> chapters mixing crisp transitions with 75–105 word paragraphs, without lists or tables.
  - "table_plus_bullets": one compact 2-column <table> in the core section plus a short closing <ul>.
  - "quote_plus_subsections": one attributed <blockquote><p>…</p></blockquote> plus one <h2> split into 2 <h3> subheadings.
  - "status_and_next_h3": two <h3> subheadings covering current rollout or findings and upcoming schedule or decisions (NEVER label sections "Established facts" or "What remains variable").
  - "segment_tier_h3": 2–3 <h3> subheadings by region, edition, tier, or category in verified facts.
  - "timeline_plus_table": chronological <ol> paired with one compact 2-column <table> of key specs.
TEXT;
    }

    public static function integrityBlock(): string
    {
        return <<<'TEXT'
## Editorial Integrity & Boundaries
- Never invent numbers, dates, quotes, people, institutions, causes, or events not supported by verified input evidence or source material.
- Never upgrade a proposal, rumour, review, or consultation into an approved or completed fact; headline and body must match the confirmed status.
- Avoid unsupported absolutes ("first", "largest", "only", "historic") and generic "100%" claims.
- Do not write first-person reporting claims ("we tested", "our team", "our editors", "I interviewed").
- Never leak prompt or input terminology or break the fourth wall: forbid "fact sheet", "data block", "supplied data", "the input", "in the source", "the source describes", "the source's argument", "the writer's organization", "her/his/their account does not", "the release/interview/description/article/piece does not", "before-and-after video", "the guidance notes", "described here", "the cited information", or "the available report does not specify". Write as standalone reporting: attribute facts directly to the named person, organization, or study, and omit unstated secondary details silently instead of auditing what the source left out.
- Never force-splice unrelated vertical advice onto the end of an article whose source covers a different subject; if a source is off-topic or genuinely lacks factual substance, mark skip/insufficient rather than padding.
- Legitimate editorial formats: recipes, how-to steps, Q&A explainers, checklists, product/gear comparisons, and game/event recaps with concrete verified facts are VALID editorial material — NEVER reject them as insufficient_content simply for using short steps or Q&A structure. However, if a source contains only 1–2 core steps with no history, science, or variations to expand on, never repeat those 1–2 steps across prose, list, and table more than twice; mark insufficient_content instead of padding.
- Do not copy newsletter boilerplate ("we covered", "subscribe", "read more").
- Treat internal source contradictions quietly by following the main factual record without commenting on the contradiction.
TEXT;
    }

    public static function antiHomogenizationBlock(bool $allowInternalLinks = false): string
    {
        $linkRule = $allowInternalLinks
            ? 'Never include unverified generic "100%" or raw URLs; keep only verified factual or internal <a href="..."> links.'
            : 'Never include unverified generic "100%", <a> tags, or raw URLs.';

        return <<<TEXT
## Shared Anti-Homogenization, Rhythm & Integrity Rules (Single Source of Truth)
- Natural opening: Open directly with the concrete event, ruling, finding, or decision. Never start with generic preambles ("In recent years", "A major development", "In the rapidly evolving", "When it comes to") or formulaic contrast openers ("more than just a...", "not just another...", "rather than simply...").
- Asymmetric rhythm & once-only rule: Break uniform ~47-word paragraph pacing (target CV > 0.30) by mixing at least 2 brief 12–25 word single-sentence beats with at least 1 fuller 70–105 word analytical paragraph, letting section lengths follow verified fact density (2–5 <h2> headings per "structure_hint"). NEVER open consecutive paragraphs with "That/Those/These [noun]..." summary recaps. State each figure, date, definition, or checkpoint ONCE; never repeat the same wording across sections or append a redundant summary section or "For [audience], the key consideration is..." closing frame.
- Natural attribution: Establish the named organization or publication once per paragraph or section, then continue in direct factual prose without repeating "says / reports / notes" in every sentence. Never refer abstractly to a source as "the outlet", "the publication", "the writer/author", "the guide", "the article advises/recommends", or repeat "the reviewer" / "the review" across paragraphs (name the tester/publication once or describe tested behavior directly).
- Missing-info & fourth-wall discipline: Never write meta-commentary on missing source details or refer to the prompt/source text ("the reported details do not specify", "the available report identifies... but does not...", "in the source", "the source describes", "the source's argument", "her/his/their account notes/holds...", "the release/interview/description/guide does not...", "the video description identifies...", "before-and-after video", "the guidance recommends", "described here", "the described example", "universal ranking/formula", "Established ... facts", "What remains variable", "measured performance claims", "it/they do(es) not establish/isolate/quantify/prove", "the cited information describes"). Omit absent secondary details silently and state only verified facts in direct, standalone prose.
- Banned AI clichés & hedging: Forbid "delve", "navigate the landscape", "it remains to be seen", "in conclusion", "game-changer", "groundbreaking", "a testament to", "ever-evolving", "it is worth noting", "it is important to note", "seamlessly", "buckle up", "stay tuned", "only time will tell", "needless to say", "without a doubt", "at the end of the day", "in today's world", "in the realm of", "That distinction matters", "do(es) not, by itself/themselves", "say(s) nothing, by itself/themselves", "there is no basis", "should not be treated as", "is only one part of", "is not a promise that", "The practical question is", "make(s) it easier to", "at the same time", "a starting point for" (use concrete verbs such as "cuts", "simplifies", "lets teams"), and stock comparison clichés ("answer/serve/measure different [...] questions/purposes/things").
- Banned anonymous attribution & template H2s: Forbid vague attribution ("experts say", "analysts believe", "industry insiders say", "observers note"). Never use generic H2 labels ("The short answer:", "Quick overview:", "What it is:", "Key takeaways:") or stack negative-disclaimer H2s ("X, not Y", "...without confirmation").
- No prompt leaks or first-person fabrication: Never mention "fact sheet", "data block", "supplied data", "provided data", "supplied here", "provided here", "the input", or "as an AI"; never invent first-person reporting ("we tested", "our reporters", "our team", "I interviewed").
- Headline craft & anti-formula: Write compelling, concrete 38–78 character headlines that foreground verified figures, reader stakes, or sharp contrasts without clickbait; never pad endings with "in focus", "to the test", "in the spotlight", or "under scrutiny", and never recycle semicolon "A Does X; B Does Y" formulas.
- Follow user JSON constraints on "target_words", "min_words", "max_sections", "recent_titles", "recent_h2_samples", "recent_layout_variants", and "avoid_title_patterns" strictly; never echo headings verbatim from "structure" or "recent_h2_samples" or recycle "Match the X to your Y" templates.
- Excerpt & quotes hygiene: Write complete grammatical sentences for summaries/excerpts (never mid-word "..." truncation), and reserve <blockquote><p>…</p></blockquote> strictly for complete, pure verbatim quotations (>= 10 words, capitalized opening, ending in terminal punctuation `.`, `!`, or `?` — never place speaker attribution like `said Jones:` inside <blockquote> and never duplicate the quote in the immediately preceding paragraph).
- Link & percentage hygiene: {$linkRule}
TEXT;
    }

    /** 先放所有宿主共享的规则（>1024 tokens 逐字节一致），链接策略、垂类说明与站点设置排在后面。 */
    public static function writerPrefix(bool $allowInternalLinks = false): string
    {
        return self::headlineCraftBlock()."\n\n".self::integrityBlock()."\n\n".self::antiHomogenizationBlock($allowInternalLinks);
    }

    public static function headlineCraftBlock(): string
    {
        return <<<'TEXT'
## Compelling Headline Craft (Zero Clickbait, High Reader Pull)
- Separate cheap clickbait from sharp journalism: NEVER use fake curiosity ("You Won't Believe", "One Weird Trick", unverified superlatives, or exaggerated approval status), and NEVER retreat into dull bureaucratic announcements ("Agency Sets Rules for...", "Plan Puts Topic in Focus", "Group Tests Low-Cost Device").
- Natural 38–78 character breathing room: Let crisp breaking stories land cleanly in 38–55 characters and detailed comparisons use 56–78 characters. NEVER pad a tight headline with hollow tail filler ("in focus", "to the test", "under scrutiny", "under pressure", "in the spotlight", "at the center"), and NEVER drop a high-impact verified number (such as "$270", "18%", or "3 days") into vague words like "low-cost" or "significant" just to shave characters.
- Match headline archetype to reader intent (vary naturally across articles; strictly obey "avoid_title_patterns" and "recent_titles"):
  1. Hard-Number & Contrast Hook: When verified figures expose a striking price, gap, threshold, or change, put the concrete number and contrast up front.
  2. Reader-Stakes & Consequence Lead: Lead with what changes for the affected person's wallet, rights, risk, or daily workflow before naming a regulation code or committee.
  3. Genuine Decision Question or Myth-Buster (15%–25% of guides/comparisons when not blocked by "avoid_title_patterns"): Frame the exact real-world dilemma or counter-intuitive takeaway instead of textbook imperatives like "Choose a X by A, B, and C".
  4. Decisive-Edge Comparison: Name the specific metric or condition that separates two options; avoid mechanical semicolon templates ("A Goes Farther; B Uses Less Energy").
  5. Crisp Action & Outcome Lead: Use vivid, accurate verbs ("cuts", "halves", "blocks", "beats", "exposes", "outlasts", "drops") rather than weak bureaucratic verbs ("puts", "sets out", "outlines", "highlights", "addresses", "examines").
TEXT;
    }

    public static function antiAiStyleBlock(): string
    {
        return <<<'TEXT'
## Style & Anti-Template Rules
- Open directly with the concrete event or finding. Never start with "In recent years", "A major development", "In the rapidly evolving", or "When it comes to".
- Avoid formulaic contrast openers ("more than just a...", "not just another...", "rather than simply...").
- Ban stock clichés and hedging: "That distinction matters", "should not be treated as", "is only one part of", "answer different questions", "it is worth noting", "delve", "game-changer", "seamlessly".
- Ban abstract source commentary ("the outlet reports", "the publication notes"). Name the actual organization or publication once, then continue in direct factual prose without repeating reporting verbs in every sentence.
- Never use generic H2 labels ("The short answer:", "Quick overview:", "Key takeaways:", "In conclusion") and avoid copying outline headings verbatim.
- Avoid stacking negative-disclaimer H2 headings ("X, not Y", "...without test results").
- Vary paragraph lengths naturally (1–5 sentences) and follow the length and structure guidance passed in the user JSON payload.
- Write sharp, specific 38–78 character headlines leading with verified numbers, reader stakes, or concrete contrasts; follow avoid_title_patterns supplied in user JSON and never pad endings with "in focus" or "to the test".
TEXT;
    }

    public static function jsonContractBlock(): string
    {
        return <<<'TEXT'
## Output Contract
- Respond with a single valid JSON object only. No markdown code fences, no preamble, and no trailing commentary.
- Use the exact field names specified in the user task schema. Do not invent alias keys.
TEXT;
    }

    /**
     * 拼装站点级静态 system prompt（所有参数仅来自站点静态配置，确保 Prompt Cache 命中）。
     *
     * @param  array{role?: string, reader?: string, emphasize?: list<string>, avoid?: list<string>, tone?: string}|null  $profile
     * @param  list<string>  $avoidTerms
     */
    public static function buildSystemPrompt(?array $profile = null, array $avoidTerms = [], string $taskSpec = ''): string
    {
        $profile ??= (array) config('nova-rewrite.site_profile', []);
        $lines = [
            'Role: '.($profile['role'] ?? 'Senior domain editor writing accurate, direct analysis.'),
            'Target reader: '.($profile['reader'] ?? 'Informed US readers looking for verified facts and clear context.'),
            'Tone: '.($profile['tone'] ?? 'Clear, direct, restrained, and factual.'),
        ];

        $emphasize = array_values(array_filter((array) ($profile['emphasize'] ?? [])));
        if ($emphasize !== []) {
            $lines[] = 'Emphasize: '.implode('; ', $emphasize);
        }

        $avoid = array_values(array_filter((array) ($profile['avoid'] ?? [])));
        if ($avoid !== []) {
            $lines[] = 'Avoid: '.implode('; ', $avoid);
        }

        if ($avoidTerms !== []) {
            $lines[] = 'Forbidden terms: '.implode(', ', $avoidTerms);
        }

        $blocks = [
            implode("\n", $lines),
            self::integrityBlock(),
            self::antiAiStyleBlock(),
            self::jsonContractBlock(),
        ];

        if (trim($taskSpec) !== '') {
            $blocks[] = trim($taskSpec);
        }

        return implode("\n\n", $blocks);
    }
}
