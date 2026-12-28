<?php

namespace Inova\NovaRewrite\Rules;

/**
 * 合并包内基座规则与站点差异配置（追加 + 禁用，杜绝宿主整段覆盖导致升级失效）。
 */
class RuleSet
{
    public function version(): string
    {
        return Wordlists::RULES_VERSION;
    }

    public function isEnabled(string $ruleId): bool
    {
        return ! in_array($ruleId, (array) config('nova-rewrite.disabled_rules', []), true);
    }

    public function aiClichePattern(): string
    {
        $terms = array_merge(
            Wordlists::AI_CLICHES,
            array_map(fn ($t) => preg_quote(trim((string) $t), '/'), array_filter((array) config('nova-rewrite.extra_stock_phrases', [])))
        );

        return '/\b(?:'.implode('|', $terms).')\b/i';
    }

    public function promptLeakPattern(): string
    {
        $base = Wordlists::PROMPT_LEAKS;
        if ((bool) config('nova-rewrite.prompt_leak_allow_urls', false)) {
            $base = array_values(array_filter($base, fn ($p) => $p !== 'https?:\/\/'));
        }

        $patterns = array_merge(
            $base,
            array_filter((array) config('nova-rewrite.extra_prompt_leaks', []))
        );

        return '/'.implode('|', $patterns).'/i';
    }

    public function firstPersonPattern(): string
    {
        $extra = array_filter(array_map(
            fn ($v) => preg_quote(trim((string) $v), '/'),
            (array) config('nova-rewrite.extra_first_person_verbs', [])
        ));
        if ($extra === []) {
            return Wordlists::FIRST_PERSON;
        }

        return (string) preg_replace('/\)\s*\\\\b\/i$/', '|'.implode('|', $extra).')\b/i', Wordlists::FIRST_PERSON, 1);
    }

    public function placeholderPattern(): string
    {
        $extra = array_filter(array_map(
            fn ($u) => trim((string) $u),
            (array) config('nova-rewrite.extra_placeholder_units', [])
        ));
        if ($extra === []) {
            return Wordlists::PLACEHOLDERS;
        }

        $safe = array_map(fn ($u) => preg_quote($u, '/'), $extra);

        return str_replace(
            'hours?|minutes?)',
            'hours?|minutes?|'.implode('|', $safe).')',
            Wordlists::PLACEHOLDERS
        );
    }

    public function vagueAttributionPattern(): string
    {
        $terms = array_merge(
            Wordlists::VAGUE_ATTRIBUTIONS,
            array_map(fn ($t) => preg_quote(trim((string) $t), '/'), array_filter((array) config('nova-rewrite.extra_vague_attributions', [])))
        );

        return '/\b(?:'.implode('|', $terms).')\b/i';
    }

    public function metaOutletPattern(): string
    {
        $valid = [];
        foreach ((array) config('nova-rewrite.extra_meta_outlet_patterns', []) as $raw) {
            if (! is_string($raw)) {
                continue;
            }
            $pattern = trim($raw);
            if ($pattern === '') {
                continue;
            }
            if (preg_match('/^\/(.+)\/[imsxuADSUX]*$/s', $pattern, $m) === 1 && @preg_match($pattern, '') !== false) {
                if (trim($m[1]) === '') {
                    continue;
                }
                $pattern = $m[1];
            }
            if (@preg_match('/(?:'.$pattern.')/i', '') === false) {
                continue;
            }
            $valid[] = '(?:'.$pattern.')';
        }

        if ($valid === []) {
            return Wordlists::META_OUTLET;
        }

        return (string) preg_replace_callback(
            '/\/i$/',
            static fn (): string => '|'.implode('|', $valid).'/i',
            Wordlists::META_OUTLET,
            1
        );
    }

    /** @return list<string> */
    public function exemptPhrases(): array
    {
        return array_values(array_filter(array_map('strval', (array) config('nova-rewrite.exempt_phrases', []))));
    }

    /** @return list<string> */
    public function avoidTerms(): array
    {
        return array_values(array_filter(array_map('strval', (array) config('nova-rewrite.avoid_terms', []))));
    }

    /** @return list<string> */
    public function structureHeadings(): array
    {
        return array_values(array_unique(array_filter(array_map(
            fn ($h) => strtolower(trim((string) $h)),
            (array) config('nova-rewrite.structure_headings', [])
        ))));
    }

    /** @return list<string> */
    public function disabledRules(): array
    {
        return array_values(array_unique(array_filter(array_map('strval', (array) config('nova-rewrite.disabled_rules', [])))));
    }

    /**
     * 当前规则目录（单一真相源，供后台设置页折叠清单与自检命令展示）。
     *
     * @return list<array{id: string, label: string, severity: string, enabled: bool}>
     */
    public function catalog(): array
    {
        $items = [
            ['min_words', '最小叙事词数', 'reject'],
            ['missing_h2', '缺少 <h2> 小标题', 'reject'],
            ['heading_hierarchy', '标题层级异常（含 <h1> 或 <h3> 早于 <h2>）', 'revise'],
            ['prompt_leak', '指令泄露与来源穿帮', 'revise'],
            ['placeholder', '空值与模板占位符', 'revise'],
            ['first_person', '第一人称实测/亲历表述', 'revise'],
            ['foreign_script', '英文稿混入非拉丁字符', 'revise'],
            ['avoid_term', '站点违禁词', 'revise'],
            ['ai_cliche', 'AI 口癖与对冲套话', 'revise'],
            ['unverified_100_percent', '未核实的泛化 100%', 'revise'],
            ['missing_info_meta', '缺料元评论', 'revise'],
            ['meta_outlet', '元报道指代腔', 'revise'],
            ['vague_attribution', '模糊无来源归因', 'revise'],
            ['opening_preamble', '空洞开场白', 'revise'],
            ['opening_contrast', '首段对比套话', 'revise'],
            ['template_h2', '照抄大纲模板 H2', 'revise'],
            ['stock_h2_prefix', '模板前缀 H2', 'revise'],
            ['negative_h2', '否定留白式 H2 扎堆', 'revise'],
            ['attribution_density', '报道动词密度过高', 'revise'],
            ['number_check', '未核实数字核对', 'revise'],
            ['repeat_8gram', '单篇 8-gram 自重复', 'revise'],
            ['title_similarity', '站内标题查重', 'revise'],
            ['bland_title_suffix', '标题空洞公文尾缀', 'revise'],
        ];

        return array_map(fn (array $row) => [
            'id' => $row[0],
            'label' => $row[1],
            'severity' => $row[2],
            'enabled' => $row[2] === 'reject' || $this->isEnabled($row[0]),
        ], $items);
    }

    /** @return array<string, mixed> */
    public function summary(): array
    {
        return [
            'rules_version' => $this->version(),
            'extra_stock_phrases' => count(array_filter((array) config('nova-rewrite.extra_stock_phrases', []))),
            'extra_prompt_leaks' => count(array_filter((array) config('nova-rewrite.extra_prompt_leaks', []))),
            'extra_vague_attributions' => count(array_filter((array) config('nova-rewrite.extra_vague_attributions', []))),
            'exempt_phrases' => count($this->exemptPhrases()),
            'avoid_terms' => count($this->avoidTerms()),
            'disabled_rules' => $this->disabledRules(),
        ];
    }
}
