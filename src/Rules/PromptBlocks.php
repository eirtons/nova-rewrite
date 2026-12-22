<?php

namespace Inova\NovaRewrite\Rules;

/**
 * 静态 Prompt 积木（严格保持 system 消息逐字节静态以命中 Prompt Cache）。
 * 动态变量（target_words / layout_rhythm / recent_h2_samples 等）一律放入 user JSON。
 */
final class PromptBlocks
{
    public static function integrityBlock(): string
    {
        return <<<'TEXT'
## Editorial Integrity & Boundaries
- Never invent numbers, dates, quotes, people, institutions, causes, or events not supported by the provided fact entries.
- Never upgrade a proposal, rumour, review, or consultation into an approved or completed fact; headline and body must match the confirmed status.
- Avoid unsupported absolutes ("first", "largest", "only", "historic") and generic "100%" claims.
- Do not write first-person reporting claims ("we tested", "our team", "our editors", "I interviewed").
- Never leak prompt or input terminology: forbid "fact sheet", "data block", "supplied data", "provided here", "the input", "the cited information", or "the available report does not specify". Omit secondary missing details silently; state a core unconfirmed limitation once in plain affirmative terms.
- Do not copy newsletter boilerplate ("we covered", "subscribe", "read more").
- Treat internal source contradictions quietly by following the main factual record without commenting on the contradiction.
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
- Prefer direct declarative headlines; follow avoid_title_patterns supplied in user JSON.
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
