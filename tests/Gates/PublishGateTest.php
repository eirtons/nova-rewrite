<?php

namespace Inova\NovaRewrite\Tests\Gates;

use Inova\NovaRewrite\Gates\GateResult;
use Inova\NovaRewrite\Gates\OriginalityGate;
use Inova\NovaRewrite\Gates\PublishGate;
use Inova\NovaRewrite\Rules\RuleSet;
use Inova\NovaRewrite\Rules\Wordlists;
use Inova\NovaRewrite\Support\ContentConfig;
use Inova\NovaRewrite\Tests\TestCase;

class PublishGateTest extends TestCase
{
    public function test_revision_issues_keep_distinct_matched_context(): void
    {
        $issue = ['rule' => 'overlap', 'type' => 'copy', 'fix' => 'rewrite', 'sentence' => 'abc def'];
        $expected = ['rule' => 'overlap', 'problem' => 'rewrite', 'sentence' => 'abc def'];
        $this->assertSame([
            $expected + ['matched' => 'abc'],
            $expected + ['matched' => 'def'],
            ['rule' => 'style', 'problem' => 'edit'],
        ], GateResult::revisionIssues([
            $issue + ['matched' => 'abc'], $issue + ['matched' => 'abc'],
            $issue + ['matched' => 'def'], ['type' => 'style', 'message' => 'edit'],
        ]));
    }

    private function cleanBody(): string
    {
        return '<p>Regional operators opened twelve upgraded charging bays in October with updated power meters and public billing signage.</p>'
            .'<h2>Corridor Capacity Changes</h2>'
            .'<p>Crews installed liquid-cooled dispensers at highway plazas serving commuter sedans and commercial delivery vans. Local officials published inspection logs showing stable load balancing during evening rush hours. Drivers paid through tap cards or mobile wallets without mandatory account registration. Maintenance teams staged spare connectors at depot hubs along the route.</p>'
            .'<p>Municipal planners coordinated parking lane markings, curb lighting, and snow-clearing clearance around every pedestal. Fleet managers tested overnight turnaround times using standardCCS adapters before booking winter routes. Emergency shutoff switches sit beside each transformer cabinet with reflective labeling for rapid access.</p>'
            .'<h2>Grid Connection Timeline</h2>'
            .'<p>Utility engineers scheduled transformer upgrades across three substations before winter demand peaks arrive. Procurement filings list switchgear deliveries over the next two quarters while fiber telemetry links undergo final commissioning.</p>';
    }

    public function test_prechecked_draft_reuses_originality_and_keeps_other_checks(): void
    {
        $orig = new class extends OriginalityGate
        {
            public function check(string $title, string $bodyHtml, array $sources, array $allowedQuotes = [], array $siteTexts = []): array
            {
                throw new \LogicException('不应重复执行原创度检查');
            }
        };
        $draft = [
            'title' => 'Regional Operators Open 9234 Charging Bays',
            'body_html' => $this->cleanBody(),
            'min_words' => 900,
            'facts_text' => 'Two bays.',
            'checkNumbers' => false,
        ];
        $gate = new PublishGate(null, null, null, $orig);
        $result = $gate->checkWithResults($draft, [
            'metrics' => ['sample' => 42],
            'issues' => [['type' => 'overlap_sentence', 'detail' => '重复', 'fix' => '改写', 'sentence' => 'A sample.', 'matched' => 'sample']],
        ], checkNumbers: false);

        $this->assertSame(42, $result->metrics['sample']);
        $this->assertTrue($result->rejected());
        $this->assertNotContains('number_check', array_column($result->issues, 'rule'));
        $issue = collect($result->issues)->sole('rule', 'overlap_sentence');
        $this->assertSame('重复', $issue['detail']);
        $this->assertSame('A sample.', $issue['sentence']);
        $this->assertSame('sample', $issue['matched']);
        $this->assertContains('number_check', array_column((new PublishGate)->check($draft)->issues, 'rule'));
    }

    public function test_passes_clean_article(): void
    {
        $result = app(PublishGate::class)->check([
            'title' => 'Regional Operators Open Twelve Upgraded Charging Bays',
            'body_html' => $this->cleanBody(),
            'min_words' => 100,
        ]);

        $this->assertTrue($result->passed(), json_encode($result->issues));
        $this->assertSame('enforce', $result->metrics['gate_mode']);
    }

    public function test_avoids_false_positives_for_wall_outlet_solid_state_and_supplied_cross(): void
    {
        $body = $this->cleanBody()
            .'<p>Homeowners plugging into a standard wall outlet can test solid-state battery packs sold in the United States. The winger supplied the cross for the equalizer.</p>';

        $result = app(PublishGate::class)->check([
            'title' => 'Home Charging Rules Across Northern Regions',
            'body_html' => $body,
            'min_words' => 100,
        ]);

        $this->assertTrue($result->passed(), json_encode($result->issues));
    }

    public function test_catches_meta_outlet_missing_info_and_negative_h2_stack(): void
    {
        $body = $this->cleanBody()
            .'<h2>Approval, not launch</h2><p>Regulators issued an initial review notice.</p>'
            .'<h2>Costs without pricing</h2><p>The outlet reports that the available report does not specify warranty terms.</p>';

        $result = app(PublishGate::class)->check([
            'title' => 'Regulators Issue Initial Review Notice',
            'body_html' => $body,
            'min_words' => 100,
        ]);

        $rules = array_column($result->issues, 'rule');
        $this->assertTrue($result->needsRevision());
        $this->assertContains('meta_outlet', $rules);
        $this->assertContains('missing_info_meta', $rules);
        $this->assertContains('negative_h2', $rules);
    }

    public function test_supports_site_extra_phrases_and_disabled_rules(): void
    {
        config()->set('nova-rewrite.extra_stock_phrases', ['magic silver bullet']);
        config()->set('nova-rewrite.avoid_terms', ['guaranteed profit']);
        config()->set('nova-rewrite.disabled_rules', ['meta_outlet', 'avoid_term']);

        $body = $this->cleanBody().'<p>The outlet reports no magic silver bullet exists for grid congestion or guaranteed profit.</p>';

        $result = app(PublishGate::class)->check([
            'title' => 'Grid Congestion Updates for Winter',
            'body_html' => $body,
            'min_words' => 100,
        ]);

        $rules = array_column($result->issues, 'rule');
        $this->assertContains('ai_cliche', $rules);
        $this->assertNotContains('meta_outlet', $rules);
        $this->assertNotContains('avoid_term', $rules);

        config()->set('nova-rewrite.disabled_rules', ['meta_outlet']);
        $rechecked = app(PublishGate::class)->check([
            'title' => 'Grid Congestion Updates for Winter',
            'body_html' => $body,
            'min_words' => 100,
        ]);
        $this->assertContains('avoid_term', array_column($rechecked->issues, 'rule'));
    }

    public function test_observe_mode_records_issues_without_blocking(): void
    {
        app(ContentConfig::class)->set('gate_mode', 'observe');

        $result = app(PublishGate::class)->check([
            'title' => 'Short Draft',
            'body_html' => '<p>Too short and no heading.</p>',
            'min_words' => 300,
        ]);

        $this->assertTrue($result->passed());
        $this->assertSame('observe', $result->metrics['gate_mode']);
        $this->assertNotEmpty($result->issues);
    }

    public function test_rejects_missing_h2_and_low_word_count(): void
    {
        $result = app(PublishGate::class)->check([
            'title' => 'Missing Heading Draft',
            'body_html' => '<p>Just one short paragraph without any heading.</p>',
            'min_words' => 200,
        ]);

        $this->assertTrue($result->rejected());
        $rules = array_column($result->issues, 'rule');
        $this->assertContains('min_words', $rules);
        $this->assertContains('missing_h2', $rules);
    }

    public function test_repeat_8gram_respects_disabled_rules_in_originality_and_publish_gate(): void
    {
        $repeated = 'regional transit planners approved winter substation capacity upgrades';
        $body = $this->cleanBody()
            ."<p>First notice confirms {$repeated} for northern bays.</p>"
            ."<p>Second notice confirms {$repeated} across depot hubs.</p>"
            ."<p>Third notice confirms {$repeated} before December.</p>";
        $sources = [[
            'title' => 'Harbor Rail Ballast Inspection Completed',
            'text' => 'Coastal rail crews finished ballast inspection along the southern harbor spur last autumn.',
        ]];

        // 默认启用时命中 repeat_8gram
        $enabledResult = app(PublishGate::class)->check([
            'title' => 'Northern Corridor Substation Upgrades Scheduled',
            'body_html' => $body,
            'sources' => $sources,
            'min_words' => 100,
        ]);
        $this->assertContains('repeat_8gram', array_column($enabledResult->issues, 'rule'));
        $this->assertSame(3, $enabledResult->metrics['self_repeat_8gram']);

        $directEnabled = (new OriginalityGate)->check('Northern Corridor Substation Upgrades Scheduled', $body, $sources);
        $this->assertContains('repeat_8gram', array_column($directEnabled['issues'], 'type'));

        // 通过 disabled_rules 禁用后，带 sources 的 PublishGate 与直接 new OriginalityGate() 均不再报 repeat_8gram
        config()->set('nova-rewrite.disabled_rules', ['repeat_8gram']);
        $disabledResult = app(PublishGate::class)->check([
            'title' => 'Northern Corridor Substation Upgrades Scheduled',
            'body_html' => $body,
            'sources' => $sources,
            'min_words' => 100,
        ]);
        $this->assertTrue($disabledResult->passed(), json_encode($disabledResult->issues));
        $this->assertNotContains('repeat_8gram', array_column($disabledResult->issues, 'rule'));
        $this->assertSame(3, $disabledResult->metrics['self_repeat_8gram']);

        $directDisabled = (new OriginalityGate)->check('Northern Corridor Substation Upgrades Scheduled', $body, $sources);
        $this->assertNotContains('repeat_8gram', array_column($directDisabled['issues'], 'type'));

        // 注入自定义 RuleSet 时与 PublishGate 保持一致，不依赖全局配置
        config()->set('nova-rewrite.disabled_rules', []);
        $customRules = new class extends RuleSet
        {
            public function isEnabled(string $ruleId): bool
            {
                return $ruleId !== 'repeat_8gram' && parent::isEnabled($ruleId);
            }
        };
        $injectedPublish = (new PublishGate(rules: $customRules))->check([
            'title' => 'Northern Corridor Substation Upgrades Scheduled',
            'body_html' => $body,
            'sources' => $sources,
            'min_words' => 100,
        ]);
        $this->assertTrue($injectedPublish->passed(), json_encode($injectedPublish->issues));

        $injectedDirect = (new OriginalityGate(rules: $customRules))->check('Northern Corridor Substation Upgrades Scheduled', $body, $sources);
        $this->assertNotContains('repeat_8gram', array_column($injectedDirect['issues'], 'type'));

        // 防误报：叙事正文仅出现 2 次（未超默认阈值 2），第 3 次在非叙事 <table> 内不触发
        $safeBody = $this->cleanBody()
            ."<p>First notice confirms {$repeated} for northern bays.</p>"
            ."<p>Second notice confirms {$repeated} across depot hubs.</p>"
            ."<table><tr><td>Summary: {$repeated} for reference.</td></tr></table>";
        $safeResult = app(PublishGate::class)->check([
            'title' => 'Northern Corridor Substation Upgrades Scheduled',
            'body_html' => $safeBody,
            'sources' => $sources,
            'min_words' => 100,
        ]);
        $this->assertTrue($safeResult->passed(), json_encode($safeResult->issues));
    }

    public function test_meta_outlet_consumes_extra_patterns_guards_invalid_regex_and_avoids_false_positives(): void
    {
        $rules = app(RuleSet::class);
        $this->assertSame(Wordlists::META_OUTLET, $rules->metaOutletPattern());

        // 空值与非法正则全部安全跳过，不破坏基座匹配
        config()->set('nova-rewrite.extra_meta_outlet_patterns', ['', '   ', '[unclosed', '(broken', '/bad/z', '/   /i', null]);
        $this->assertSame(Wordlists::META_OUTLET, $rules->metaOutletPattern());

        // 混合合法（裸片段 + 带分隔符正则）与非法正则：合法项生效、非法项被跳过
        config()->set('nova-rewrite.extra_meta_outlet_patterns', [
            '[unclosed',
            '\bthe\s+trade\s+journal\s+(?:reports?|notes?)\b',
            '/\bthe\s+newsletter\s+claims?\b/i',
        ]);

        $fragmentHit = app(PublishGate::class)->check([
            'title' => 'Substation Permit Filings Enter Review',
            'body_html' => $this->cleanBody().'<p>The trade journal notes that switchgear inspections finish in November.</p>',
            'min_words' => 100,
        ]);
        $this->assertContains('meta_outlet', array_column($fragmentHit->issues, 'rule'));

        $delimitedHit = app(PublishGate::class)->check([
            'title' => 'Substation Permit Filings Enter Review',
            'body_html' => $this->cleanBody().'<p>The newsletter claims winter schedules start next Friday.</p>',
            'min_words' => 100,
        ]);
        $this->assertContains('meta_outlet', array_column($delimitedHit->issues, 'rule'));

        $baseHit = app(PublishGate::class)->check([
            'title' => 'Substation Permit Filings Enter Review',
            'body_html' => $this->cleanBody().'<p>The publication writes that telemetry meters passed calibration.</p>',
            'min_words' => 100,
        ]);
        $this->assertContains('meta_outlet', array_column($baseHit->issues, 'rule'));

        // 防误报：普通名词短语不绑定报道动词时不误杀
        $falsePositiveSafe = app(PublishGate::class)->check([
            'title' => 'Substation Permit Filings Enter Review',
            'body_html' => $this->cleanBody().'<p>A wall outlet near the trade journal desk powers the lamp, while the newsletter archive stays online.</p>',
            'min_words' => 100,
        ]);
        $this->assertTrue($falsePositiveSafe->passed(), json_encode($falsePositiveSafe->issues));

        // 禁用 meta_outlet 时追加规则同样被跳过
        config()->set('nova-rewrite.disabled_rules', ['meta_outlet']);
        $disabled = app(PublishGate::class)->check([
            'title' => 'Substation Permit Filings Enter Review',
            'body_html' => $this->cleanBody().'<p>The trade journal notes that switchgear inspections finish in November.</p>',
            'min_words' => 100,
        ]);
        $this->assertTrue($disabled->passed(), json_encode($disabled->issues));

        // 回归：含 $0 / \$0 / \1 的合法正则拼接时不被 preg_replace 反向引用破坏
        config()->set('nova-rewrite.disabled_rules', []);
        config()->set('nova-rewrite.extra_meta_outlet_patterns', [
            '\bthe\s+feed\s+lists\s+\$0\b',
            '\bthe\s+(bulletin)\s+cites\s+\1\b',
            '\bthe\s+digest\s+ends$0',
        ]);
        $compiled = $rules->metaOutletPattern();
        $this->assertNotFalse(@preg_match($compiled, ''));
        $this->assertSame(1, preg_match($compiled, 'The feed lists $0 fees.'));
        $this->assertSame(1, preg_match($compiled, 'The bulletin cites bulletin filings.'));
        $this->assertSame(1, preg_match($compiled, 'The outlet reports normal output.'));
    }

    public function test_formulaic_closer_is_lightweight_style_only_and_avoids_false_positives(): void
    {
        $recent = [
            '<p>Body A.</p><p>For buyers, financing terms update in January.</p>',
            '<p>Body B.</p><p>For drivers, winter routes open on Monday.</p>',
        ];

        $closerMsg = PublishGate::formulaicCloserIssue(
            '<p>Body C.</p><p>For readers, the filing deadline lands next Friday.</p>',
            $recent
        );
        $this->assertNotNull($closerMsg);

        // 防误报：以 "For + 年份 / example" 开头的正常结语不误杀
        $this->assertNull(PublishGate::formulaicCloserIssue(
            '<p>Body D.</p><p>For 2027, utilities scheduled three transformer deliveries across northern depots.</p>',
            $recent
        ));
        $this->assertNull(PublishGate::formulaicCloserIssue(
            '<p>Body E.</p><p>For example, crews replaced twelve breakers before October.</p>',
            $recent
        ));

        $this->assertTrue(PublishGate::isLightweightStyleOnly(new GateResult('needs_revision', [
            ['rule' => 'formulaic_closer', 'severity' => 'revise', 'message' => $closerMsg],
        ])));
        $this->assertTrue(PublishGate::isLightweightStyleOnly(new GateResult('needs_revision', [
            ['rule' => 'ai_cliche', 'severity' => 'revise', 'message' => 'cliche'],
            ['rule' => 'formulaic_closer', 'severity' => 'revise', 'message' => $closerMsg],
        ])));
        $this->assertFalse(PublishGate::isLightweightStyleOnly(new GateResult('needs_revision', [
            ['rule' => 'formulaic_closer', 'severity' => 'revise', 'message' => $closerMsg],
            ['rule' => 'number_check', 'severity' => 'revise', 'message' => 'unverified number'],
        ])));
        $this->assertFalse(PublishGate::isLightweightStyleOnly(new GateResult('reject', [
            ['rule' => 'formulaic_closer', 'severity' => 'reject', 'message' => $closerMsg],
        ])));
    }

    public function test_headline_patterns_bland_suffix_false_positives_and_candidate_ranker(): void
    {
        $gate = app(PublishGate::class);

        // 1. 句末空洞尾缀拦截 vs 句中正常名词防误报
        $this->assertSame('in Focus', PublishGate::blandTitleSuffix('January Work Plans Put Retention in Focus'));
        $this->assertSame('to the Test', PublishGate::blandTitleSuffix('Winter Storm Puts Regional Grid Backup to the Test'));
        $this->assertSame('under scrutiny', PublishGate::blandTitleSuffix('Emergency Procurement Contracts Fall under scrutiny.'));

        // 防误报：句首/句中正常使用 focus / test / pressure / spotlight / center 绝不误杀
        $this->assertNull(PublishGate::blandTitleSuffix('Focus Group Findings Reshape Municipal Transit Fares'));
        $this->assertNull(PublishGate::blandTitleSuffix('Crash Test Ratings Rise Across Twelve Midsize Models'));
        $this->assertNull(PublishGate::blandTitleSuffix('High Pressure Valves Cut Depot Maintenance Downtime by 30%'));
        $this->assertNull(PublishGate::blandTitleSuffix('Center Lane Bus Corridors Shave 14 Minutes Off Commutes'));

        // check() 默认拦截空洞尾缀，且属于 lightweight style，可通过 disabled_rules 关闭
        $blandRes = $gate->check([
            'title' => 'January Work Plans Put Boundaries and Retention in Focus',
            'body_html' => $this->cleanBody(),
            'min_words' => 100,
        ]);
        $this->assertContains('bland_title_suffix', array_column($blandRes->issues, 'rule'));
        $this->assertTrue(PublishGate::isLightweightStyleOnly($blandRes));

        config()->set('nova-rewrite.disabled_rules', ['bland_title_suffix']);
        $disabledRes = $gate->check([
            'title' => 'January Work Plans Put Boundaries and Retention in Focus',
            'body_html' => $this->cleanBody(),
            'min_words' => 100,
        ]);
        $this->assertTrue($disabledRes->passed(), json_encode($disabledRes->issues));
        config()->set('nova-rewrite.disabled_rules', []);

        // 2. 新增分号模具、是非问句扎堆、祈使句扎堆与扩充温吞动词检测
        $semicolonRecent = [
            'Model A Goes Farther; Model B Uses Less Energy',
            'Option X Costs Less; Option Y Charges Faster',
            'Plan One Cuts Fees; Plan Two Sets Limits',
            'Is the North Corridor Ready for Winter Fleets?',
            'Does the New Charger Adapter Require Registration?',
            'Can a Standard Outlet Handle Overnight Fleet Loads?',
            'Should a Buyer Wait for Next Quarter Hardware?',
        ];
        $detected = PublishGate::overusedTitlePatterns($semicolonRecent);
        $this->assertContains('semicolon', $detected);
        $this->assertContains('yesno_opener', $detected);
        $this->assertSame('semicolon', PublishGate::matchesTitlePattern('Alpha Leads Range; Beta Saves Power', $detected));
        $this->assertSame('yesno_opener', PublishGate::matchesTitlePattern('Is the West Depot Open All Night?', $detected));

        $imperativeRecent = [
            'Choose a Dining Table by Shape and Clearance',
            'Plan a Living Room Around Traffic Walkways',
            'Match a Wood Finish to Daily Meal Wear',
            'Pick a Rug Size That Anchors All Front Legs',
            'Regulation E Sets Rules for Transfer Notices',
            'Agency Sets Thresholds for Account Disclosures',
            'Board Sets Deadlines for Quarterly Fee Filings',
        ];
        $impDetected = PublishGate::overusedTitlePatterns($imperativeRecent);
        $this->assertContains('imperative_opener', $impDetected);
        $this->assertContains('verb:sets', $impDetected);

        // 3. 多候选吸引力择优 + NumberCheck 防编造数字幻觉 + CDATA 清洗
        $this->assertSame(
            'Who Should Get Early Adjuvant Treatment?',
            PublishGate::cleanHeadlineText('<![CDATA[Who Should Get Early Adjuvant Treatment?]]>')
        );

        $facts = 'Engineers built a 1,640-foot microwave drone defense prototype for $270 using spare parts.';
        $best = $gate->pickBestHeadline(
            'Tech Ingredients Tests a Low-Cost Microwave Drone Device',
            [
                'January Drone Plans Put Perimeter Defense in Focus',
                // 含未核实数字 $99 的幻觉候选必须被 -100 淘汰
                'Engineers Build 1,640-Foot Microwave Drone Shield for Just $99',
                // 真实核实数字 + 具体反差的高吸引力候选应胜出
                'A $270 DIY Microwave Shield Stops Drones at 1,640 Feet',
            ],
            [
                'facts_text' => $facts,
                'source_title' => 'Homemade 1,640ft-range microwave drone defense system costs just $270 to make',
            ]
        );
        $this->assertSame('A $270 DIY Microwave Shield Stops Drones at 1,640 Feet', $best);

        // 4. metadataFixer 3 选 1：在多个 0 报错候选中选吸引力最高项，而非无脑取第 1 个
        $validExcerpt = 'Federal transfer rules require banks to send written fee notices twenty-one days before higher charges take effect for account holders.';
        $pickedMeta = $gate->pickBestMetadataCandidate(
            [
                [
                    'title' => 'Regulation E Sets Notice Rules for Electronic Transfer Fees',
                    'excerpt' => $validExcerpt,
                ],
                [
                    'title' => 'Banks Must Warn You 21 Days Before Raising Transfer Fees',
                    'excerpt' => $validExcerpt,
                ],
                [
                    'title' => 'Electronic Transfer Rules Put Bank Fee Notices in Focus',
                    'excerpt' => $validExcerpt,
                ],
            ],
            [],
            [],
            ['facts_text' => 'Under Regulation E, banks must notify consumers 21 days before raising electronic transfer fees.']
        );

        $this->assertNotNull($pickedMeta);
        $this->assertSame([], $pickedMeta['issues']);
        $this->assertSame('Banks Must Warn You 21 Days Before Raising Transfer Fees', $pickedMeta['title']);
    }

    public function test_fourth_wall_prompt_leaks_and_false_positive_guards_plus_structured_sentence_context(): void
    {
        $gate = app(PublishGate::class);

        $badPhrases = [
            'Details in the source point to a faster rollout.',
            'The source describes three wiring checkpoints.',
            'The project description covers framing work.',
            'The account does not specify local fees.',
            'The provided guidance recommends regular checks.',
            'The setup described here fits narrow spaces.',
            'These steps are not a universal formula for every buyer.',
            'It gives no budget figures for contractors.',
        ];
        foreach ($badPhrases as $sentence) {
            $res = $gate->check([
                'title' => 'Municipal Crew Updates Transit Power Switches',
                'body_html' => $this->cleanBody()."<p>{$sentence}</p>",
                'min_words' => 100,
            ]);
            $leaks = array_values(array_filter($res->issues, fn (array $i) => ($i['rule'] ?? '') === 'prompt_leak'));
            $this->assertNotEmpty($leaks, "Expected prompt_leak for: {$sentence}");
            $this->assertSame($sentence, $leaks[0]['sentence'] ?? null);
        }

        // 防误报：正常技术/自然/财务语境不得触发第四面墙拦截
        $safeBody = $this->cleanBody()
            .'<p>Engineers audited patches in the source code repository and tested sensors in the source water canal.</p>'
            .'<p>Customers confirmed the account balance covers quarterly maintenance charges without delay.</p>';
        $safe = $gate->check([
            'title' => 'Municipal Crew Updates Transit Power Switches',
            'body_html' => $safeBody,
            'min_words' => 100,
        ]);
        $this->assertTrue($safe->passed(), json_encode($safe->issues));

        // 通用拒答识别
        $this->assertTrue(Wordlists::isRefusalText("<p>I’m sorry, I can’t help with that request.</p>"));
        $this->assertFalse(Wordlists::isRefusalText('<p>Utility engineers scheduled transformer upgrades across three substations.</p>'));
    }

    public function test_v140_editorial_fourth_wall_regexes_with_positive_and_negative_counterexamples(): void
    {
        $this->assertSame('1.9.1', Wordlists::RULES_VERSION);
        $gate = app(PublishGate::class);

        // 0. AI_CLICHES 移除裸 "but it does not" 误杀（#57 正常转折放行）
        $butItDoesNot = $gate->check([
            'title' => 'Broadcaster Adjusts Studio Schedule Around Tournament Weeks',
            'body_html' => $this->cleanBody().'<p>The work is demanding over a short stretch, but it does not require him to carry the show through a full season.</p>',
            'min_words' => 100,
        ]);
        $this->assertTrue($butItDoesNot->passed(), json_encode($butItDoesNot->issues));

        // R1: prompt_leak - 物主代词 account / launch account
        $r1Hits = [
            'Her account does not detail how the recordings were made for younger students.',
            'The company listed three prototypes in the account of its launch.',
            'Research cited in the account links early screen exposure to sleep delays.',
        ];
        foreach ($r1Hits as $s) {
            $res = $gate->check(['title' => 'School Reading Program Expands Audio Stories', 'body_html' => $this->cleanBody()."<p>{$s}</p>", 'min_words' => 100]);
            $this->assertContains('prompt_leak', array_column($res->issues, 'rule'), "R1 should hit: {$s}");
        }
        $r1Safe = [
            'Her account does not accrue interest until the minimum $1,000 balance is funded.',
            'Transfers in the account are settled within two business days under federal clearing rules.',
        ];
        foreach ($r1Safe as $s) {
            $res = $gate->check(['title' => 'Bank Savings Account Clearing Schedule', 'body_html' => $this->cleanBody()."<p>{$s}</p>", 'min_words' => 100]);
            $this->assertTrue($res->passed(), "R1 false positive on: {$s}");
        }

        // R2: prompt_leak - source's / writer's organization
        $r2Hits = [
            "The source's argument is that ownership costs belong in monthly affordability estimates.",
            "Some providers, including the writer's organization, chose to absorb shipping fees.",
        ];
        foreach ($r2Hits as $s) {
            $res = $gate->check(['title' => 'Housing Operating Costs Shift Monthly Budgets', 'body_html' => $this->cleanBody()."<p>{$s}</p>", 'min_words' => 100]);
            $this->assertContains('prompt_leak', array_column($res->issues, 'rule'), "R2 should hit: {$s}");
        }
        $r2Safe = [
            "The water source's mineral levels rose after heavy spring runoff.",
            "The speechwriter's organization declined to comment on the draft remarks.",
        ];
        foreach ($r2Safe as $s) {
            $res = $gate->check(['title' => 'Spring Runoff Alters Municipal Water Supply', 'body_html' => $this->cleanBody()."<p>{$s}</p>", 'min_words' => 100]);
            $this->assertTrue($res->passed(), "R2 false positive on: {$s}");
        }

        // R3: missing_info_meta - release/interview/description/article/piece does not + options described
        $r3Hits = [
            'The interview does not report a tested program outcome.',
            'The description gives no independent accuracy results for callers.',
            'The release does not provide pricing for enterprise seats.',
            'Users navigate settings through the options described.',
        ];
        foreach ($r3Hits as $s) {
            $res = $gate->check(['title' => 'Software Vendor Updates Enterprise Licensing', 'body_html' => $this->cleanBody()."<p>{$s}</p>", 'min_words' => 100]);
            $this->assertContains('missing_info_meta', array_column($res->issues, 'rule'), "R3 should hit: {$s}");
        }
        $r3Safe = [
            'The software release does not support legacy macOS versions prior to Ventura.',
            'Users can export monthly tax reports through the options menu in account settings.',
        ];
        foreach ($r3Safe as $s) {
            $res = $gate->check(['title' => 'Desktop Software Compatibility Updates', 'body_html' => $this->cleanBody()."<p>{$s}</p>", 'min_words' => 100]);
            $this->assertTrue($res->passed(), "R3 false positive on: {$s}");
        }

        // R4: prompt_leak - before-and-after video / visible after frame / video description
        $r4Hits = [
            'Its Illinois before-and-after video shows newly mounted cabinets in the finished frame.',
            'The video description identifies the contractor behind the floor leveling.',
        ];
        foreach ($r4Hits as $s) {
            $res = $gate->check(['title' => 'Floor Leveling Precedes Kitchen Cabinet Mounting', 'body_html' => $this->cleanBody()."<p>{$s}</p>", 'min_words' => 100]);
            $this->assertContains('prompt_leak', array_column($res->issues, 'rule'), "R4 should hit: {$s}");
        }
        $r4Safe = [
            'Carpenters checked the timber frame before installing the exterior siding.',
            'The product page includes a short installation video alongside downloadable PDF manuals.',
        ];
        foreach ($r4Safe as $s) {
            $res = $gate->check(['title' => 'Exterior Siding Framing Inspection Steps', 'body_html' => $this->cleanBody()."<p>{$s}</p>", 'min_words' => 100]);
            $this->assertTrue($res->passed(), "R4 false positive on: {$s}");
        }

        // R5: meta_outlet - the article advises/recommends/points to / the piece proposes
        $r5Hits = [
            'For staged rollouts, the article recommends updating pilot workstations first.',
            'The piece proposes comparing that discount against local utility rebates.',
        ];
        foreach ($r5Hits as $s) {
            $res = $gate->check(['title' => 'Staged Workstation Patching Cuts Rollout Friction', 'body_html' => $this->cleanBody()."<p>{$s}</p>", 'min_words' => 100]);
            $this->assertContains('meta_outlet', array_column($res->issues, 'rule'), "R5 should hit: {$s}");
        }
        $r5Safe = [
            'Under Article 29, the article states that collective rights take precedence in boundary disputes.',
            'The museum piece cites a 17th-century ledger on its brass plaque.',
        ];
        foreach ($r5Safe as $s) {
            $res = $gate->check(['title' => 'Maritime Boundary Treaty Enters Ratification', 'body_html' => $this->cleanBody()."<p>{$s}</p>", 'min_words' => 100]);
            $this->assertTrue($res->passed(), "R5 false positive on: {$s}");
        }

        // R6: meta_outlet - "the reviewer" 连用 (>=2 触发, 单次放行)
        $r6Hit = $gate->check([
            'title' => 'Headphone Tuning Balances Midrange Clarity and Treble',
            'body_html' => $this->cleanBody().'<p>In the reviewer’s listening, treble stayed smooth. Later, the reviewer encountered slight bass bleed.</p>',
            'min_words' => 100,
        ]);
        $this->assertContains('meta_outlet', array_column($r6Hit->issues, 'rule'));

        $r6Safe1 = $gate->check([
            'title' => 'Clinical Trial Appendix Reviews Sample Sizing',
            'body_html' => $this->cleanBody().'<p>The peer reviewer noted one statistical limitation in the clinical trial appendix.</p>',
            'min_words' => 100,
        ]);
        $this->assertTrue($r6Safe1->passed(), json_encode($r6Safe1->issues));
        $r6Safe2 = $gate->check([
            'title' => 'Permit Applications Follow State Licensing Schedule',
            'body_html' => $this->cleanBody().'<p>Applications go to the state licensing reviewer before final permit approval.</p>',
            'min_words' => 100,
        ]);
        $this->assertTrue($r6Safe2->passed(), json_encode($r6Safe2->issues));

        // R7: FORMULAIC_CLOSER 扩展 (For prospective fleet customers, the key consideration is... / will determine how / will depend on whether)
        $recentClosers = [
            '<p>A.</p><p>For prospective fleet customers, the key consideration is depot charger uptime.</p>',
            '<p>B.</p><p>Battery pricing will determine how smaller carriers bid on regional routes.</p>',
        ];
        $this->assertNotNull(PublishGate::formulaicCloserIssue(
            '<p>Body.</p><p>For logistics operators, the main checkpoint is winter grid capacity.</p>',
            $recentClosers
        ));
        $this->assertNotNull(PublishGate::formulaicCloserIssue(
            '<p>Body.</p><p>Adoption rates will depend on whether insurers cut winter premiums.</p>',
            $recentClosers
        ));
        $this->assertNull(PublishGate::formulaicCloserIssue(
            '<p>Body.</p><p>For commercial pilots, the FAA medical certificate remains valid for twelve calendar months.</p>',
            $recentClosers
        ));
        $this->assertNull(PublishGate::formulaicCloserIssue(
            '<p>Body.</p><p>Mortgage escrow payments depend on local property tax assessments issued each October.</p>',
            $recentClosers
        ));

        // R8: AI_RECAP_OPENERS 软门禁 (>=2 段首复述体触发) + monotoneRhythmIssue 软门禁
        $recapBody = '<p>That setup is aimed at rural depots lacking three-phase feeds.</p>'
            .'<p>These features are part of a broader winter maintenance schedule.</p>';
        $this->assertNotNull(PublishGate::aiRecapOpenerIssue($recapBody));
        $this->assertNull(PublishGate::aiRecapOpenerIssue(
            '<p>That shift in monetary policy pushed two-year Treasury yields up 14 basis points.</p>'
            .'<p>Those figures exclude seasonal farm labor reported in a separate federal survey.</p>'
        ));

        $monotoneBody = implode('', array_fill(0, 6, '<p>'.implode(' ', array_fill(0, 45, 'word')).'.</p>'));
        $this->assertNotNull(PublishGate::monotoneRhythmIssue($monotoneBody));
        $variedBody = '<p>'.implode(' ', array_fill(0, 14, 'short')).'.</p>'
            .'<p>'.implode(' ', array_fill(0, 85, 'detailed')).'.</p>'
            .'<p>'.implode(' ', array_fill(0, 22, 'beat')).'.</p>'
            .'<p>'.implode(' ', array_fill(0, 65, 'analysis')).'.</p>'
            .'<p>'.implode(' ', array_fill(0, 18, 'note')).'.</p>'
            .'<p>'.implode(' ', array_fill(0, 50, 'closing')).'.</p>';
        $this->assertNull(PublishGate::monotoneRhythmIssue($variedBody));
    }

    public function test_style_issues_reports_multiple_hits_per_rule_and_title_question_colon_tightening(): void
    {
        $gate = app(PublishGate::class);

        // preg_match_all 每规则最多报 3 处不同句，确保 ParagraphRevision 可单次清除多处违规
        $multiBody = $this->cleanBody()
            .'<p>First note states the release does not provide pricing.</p>'
            .'<p>Second note says the interview does not report test scores.</p>'
            .'<p>Third note adds the description gives no independent accuracy results.</p>'
            .'<p>Fourth note mentions the page does not disclose shipping dates.</p>';

        $res = $gate->check([
            'title' => 'Hardware Update Ships Across Three Regions',
            'body_html' => $multiBody,
            'min_words' => 100,
        ]);
        $metaHits = array_values(array_filter($res->issues, fn (array $i): bool => ($i['rule'] ?? '') === 'missing_info_meta'));
        $this->assertCount(3, $metaHits);
        $this->assertNotSame($metaHits[0]['sentence'], $metaHits[1]['sentence']);

        // 标题多样性：question_mark / yesno_opener 放宽至 >20%（4/20 不锁死，5/20 触发）+ colon (>=15%)
        $fourQuestions = array_merge(
            [
                'Grid Update: North Substations Open',
                'Battery Supply: Winter Costs Fall',
                'Transit Rules: Fare Gates Reset', // 3/20 = 15% colon -> triggers!
                'Can Google Home Handle More Than Smart Devices?',
                'Could Investing £50 Monthly Build Long-Term Savings?',
                'Does a Cold-Climate Heat Pump Work Below Zero?',
                'Will Utility Rebates Offset Spring Panel Costs?', // 4/20 = 20% -> MUST NOT lock!
            ],
            array_fill(0, 13, 'Regional Operators Expand Charging Bays Across Interstate Routes')
        );
        $patterns4 = PublishGate::overusedTitlePatterns($fourQuestions);
        $this->assertContains('colon', $patterns4);
        $this->assertNotContains('question_mark', $patterns4);
        $this->assertNotContains('yesno_opener', $patterns4);

        $fiveQuestions = $fourQuestions;
        $fiveQuestions[7] = 'Should Utilities Cap Peak Winter Demand Charges?'; // 5/20 = 25% > 20%
        $patterns = PublishGate::overusedTitlePatterns($fiveQuestions);
        $this->assertContains('question_mark', $patterns);
        $this->assertContains('yesno_opener', $patterns);
        $this->assertSame('question_mark', PublishGate::matchesTitlePattern('What Changes Under New Billing Rules?', $patterns));
        $this->assertNull(PublishGate::matchesTitlePattern('Can Makers Cut Aluminum Packaging Waste by 12%', ['yesno_opener']));

        // 原题丢弃非年份关键数字扣分
        $facts = 'Adoptium issued security updates for Temurin 17 after a signing key rotation.';
        $picked = $gate->pickBestHeadline(
            'A Stolen Key Changed a Temurin Download Listing',
            [
                'A Stolen Key Changed a Temurin Download Listing',
                'Key Rotation Updates Temurin 17 Download Verification',
            ],
            [
                'facts_text' => $facts,
                'source_title' => 'Temurin 17 Key Rotation Update',
            ]
        );
        $this->assertSame('Key Rotation Updates Temurin 17 Download Verification', $picked);
    }

    public function test_v150_fourth_wall_v1_to_v5_and_blocking_bland_suffix(): void
    {
        $gate = app(PublishGate::class);

        // V1: REPEATED_REVIEWER (>=2 触发, (*SKIP)(*F) 放行 peer/licensing reviewer)
        $v1Hit = $gate->check([
            'title' => 'Hotel Location Brings Late Street Noise',
            'body_html' => $this->cleanBody().'<p>The reviewer stayed near the main plaza. Morning deliveries woke the reviewer before six.</p>',
            'min_words' => 100,
        ]);
        $this->assertContains('meta_outlet', array_column($v1Hit->issues, 'rule'));

        $v1Safe = $gate->check([
            'title' => 'Clinical Trial Data Clears Peer Review Checks',
            'body_html' => $this->cleanBody()
                .'<p>The peer reviewer flagged two statistical gaps. Later, the licensing reviewer approved the permit.</p>',
            'min_words' => 100,
        ]);
        $this->assertTrue($v1Safe->passed(), json_encode($v1Safe->issues));

        // V2: writer/author 元指代
        foreach ([
            "Students joined the author's class for seasonal testing.",
            "The writer's criticism focused on late schedule shifts.",
            'The writer puts the backup issue plainly for readers.',
            'Those problems were described by the writer in detail.',
        ] as $s) {
            $res = $gate->check(['title' => 'Local Program Adjusts Testing Schedule', 'body_html' => $this->cleanBody()."<p>{$s}</p>", 'min_words' => 100]);
            $this->assertContains('prompt_leak', array_column($res->issues, 'rule'), "V2 should hit: {$s}");
        }
        foreach ([
            'The author of the 2024 novel spoke at a public library reading in Austin.',
            "The songwriter's royalties rose 12% after the catalog acquisition closed.",
        ] as $s) {
            $res = $gate->check(['title' => 'Public Library Hosts Author Reading', 'body_html' => $this->cleanBody()."<p>{$s}</p>", 'min_words' => 100]);
            $this->assertTrue($res->passed(), "V2 false positive on: {$s}");
        }

        // V3: guide/trip account/article's + repeated review (>=2)
        $v3Guide = $gate->check(['title' => 'Trail Permits Open Next Spring', 'body_html' => $this->cleanBody().'<p>The guide provides no consistent price figures for permits.</p>', 'min_words' => 100]);
        $this->assertContains('missing_info_meta', array_column($v3Guide->issues, 'rule'));

        $v3Meta = $gate->check(['title' => 'Trail Permits Open Next Spring', 'body_html' => $this->cleanBody()."<p>For regional hikers, the article's climbers packed extra layers.</p>", 'min_words' => 100]);
        $this->assertContains('meta_outlet', array_column($v3Meta->issues, 'rule'));

        $v3Review = $gate->check(['title' => 'Console Battery Life Tests Show Steady Gains', 'body_html' => $this->cleanBody().'<p>The review says battery life lasts six hours. The review argued against higher prices.</p>', 'min_words' => 100]);
        $this->assertContains('meta_outlet', array_column($v3Review->issues, 'rule'));

        foreach ([
            'A national tour guide notes that trail permits open on the first Tuesday of March.',
            'The annual defense review requires contractors to submit cybersecurity attestations.',
        ] as $s) {
            $res = $gate->check(['title' => 'Federal Trail Permits and Defense Reviews', 'body_html' => $this->cleanBody()."<p>{$s}</p>", 'min_words' => 100]);
            $this->assertTrue($res->passed(), "V3 false positive on: {$s}");
        }

        // V4: described example / universal ranking / Established X facts / What remains variable
        foreach ([
            "The described example's no-pre-tax-balance assumption narrows the result.",
            'Such scenarios cannot be read as a universal ranking across households.',
            'Established trip facts cover the northern trailhead.',
            'What remains variable depends on spring snowmelt.',
        ] as $s) {
            $res = $gate->check(['title' => 'Household Tax Scenarios Shift Under New Rules', 'body_html' => $this->cleanBody()."<p>{$s}</p>", 'min_words' => 100]);
            $this->assertContains('prompt_leak', array_column($res->issues, 'rule'), "V4 should hit: {$s}");
        }
        foreach ([
            'The federal agency established clear emission limits for heavy-duty diesel trucks.',
            'Monthly mortgage payments remain variable after the initial five-year fixed period.',
        ] as $s) {
            $res = $gate->check(['title' => 'Federal Emissions and Mortgage Rates', 'body_html' => $this->cleanBody()."<p>{$s}</p>", 'min_words' => 100]);
            $this->assertTrue($res->passed(), "V4 false positive on: {$s}");
        }

        // V5: narrative his/her account (excludes financial accounts)
        foreach ([
            'His account also notes that crews repaired three switches.',
            'Her account holds two feelings about the delayed opening.',
            'Details listed in his account: three checkpoints remained closed.',
        ] as $s) {
            $res = $gate->check(['title' => 'Transit Crews Repair Three Track Switches', 'body_html' => $this->cleanBody()."<p>{$s}</p>", 'min_words' => 100]);
            $this->assertContains('prompt_leak', array_column($res->issues, 'rule'), "V5 should hit: {$s}");
        }
        foreach ([
            'His retirement account also holds municipal bonds and short-term Treasury bills.',
            'Her checking account includes free ATM withdrawals across participating networks.',
        ] as $s) {
            $res = $gate->check(['title' => 'Retirement and Checking Account Features', 'body_html' => $this->cleanBody()."<p>{$s}</p>", 'min_words' => 100]);
            $this->assertTrue($res->passed(), "V5 false positive on: {$s}");
        }

        // 空洞尾缀在 partitionAfterRevision 中升级为强阻断项
        $partition = PublishGate::partitionAfterRevision(new GateResult('needs_revision', [
            ['rule' => 'bland_title_suffix', 'severity' => 'revise', 'message' => 'Remove in focus'],
        ]));
        $this->assertCount(1, $partition['blocking']);
        $this->assertSame([], $partition['warnings']);
    }

    public function test_v160_round3_fourth_wall_regexes_with_positive_and_negative_counterexamples(): void
    {
        $gate = app(PublishGate::class);

        // 1. meta_article_verb (meta_outlet)
        foreach ([
            'This article also puts regional transit costs under a wider lens.',
            'The post mentions three battery suppliers across northern plants.',
            'This piece tracks weekly freight bottlenecks across major ports.',
        ] as $s) {
            $res = $gate->check(['title' => 'Regional Transit Freight Costs Shift', 'body_html' => $this->cleanBody()."<p>{$s}</p>", 'min_words' => 100]);
            $this->assertContains('meta_outlet', array_column($res->issues, 'rule'), "meta_article_verb should hit: {$s}");
        }
        foreach ([
            'The post office updated Saturday delivery windows across rural routes.',
            'The story arc spans three decades of municipal water engineering.',
        ] as $s) {
            $res = $gate->check(['title' => 'Regional Delivery Windows and Water Engineering', 'body_html' => $this->cleanBody()."<p>{$s}</p>", 'min_words' => 100]);
            $this->assertTrue($res->passed(), "meta_article_verb false positive on: {$s}");
        }

        // 2. meta_in_report_epistemic (prompt_leak)
        foreach ([
            'Several factory figures were mentioned in the report without plant breakdowns.',
            'The timeline in the report is an attributed estimate from county filings.',
            'That expansion remains an attributed expectation, not a completed milestone for the utility.',
        ] as $s) {
            $res = $gate->check(['title' => 'County Utility Expansion Timeline Under Review', 'body_html' => $this->cleanBody()."<p>{$s}</p>", 'min_words' => 100]);
            $this->assertContains('prompt_leak', array_column($res->issues, 'rule'), "meta_in_report_epistemic should hit: {$s}");
        }
        foreach ([
            'A quarterly report on grid reliability outlines peak winter substation loads.',
            'County officials filed the annual water report with state regulators.',
        ] as $s) {
            $res = $gate->check(['title' => 'Quarterly Grid Reliability and Water Filings', 'body_html' => $this->cleanBody()."<p>{$s}</p>", 'min_words' => 100]);
            $this->assertTrue($res->passed(), "meta_in_report_epistemic false positive on: {$s}");
        }

        // 3. meta_possessive_reviewer (prompt_leak)
        foreach ([
            'Its reviewer still prefers tactile switches for long coding sessions.',
            'This author notes that winter battery efficiency drops sharply below freezing.',
            'Our writer kept the studio monitor calibrated at sixty percent brightness.',
        ] as $s) {
            $res = $gate->check(['title' => 'Winter Battery Tests and Hardware Keyboards', 'body_html' => $this->cleanBody()."<p>{$s}</p>", 'min_words' => 100]);
            $this->assertContains('prompt_leak', array_column($res->issues, 'rule'), "meta_possessive_reviewer should hit: {$s}");
        }
        foreach ([
            'The writer-director filmed three coastal scenes before autumn storms arrived.',
            'Independent safety testers inspected the brake calipers after five thousand miles.',
        ] as $s) {
            $res = $gate->check(['title' => 'Coastal Film Production and Brake Inspections', 'body_html' => $this->cleanBody()."<p>{$s}</p>", 'min_words' => 100]);
            $this->assertTrue($res->passed(), "meta_possessive_reviewer false positive on: {$s}");
        }
    }

    public function test_v170_residual_meta_narrative_regexes_with_positive_and_negative_counterexamples(): void
    {
        $this->assertSame('1.9.1', Wordlists::RULES_VERSION);
        $gate = app(PublishGate::class);

        // 1. meta_article_possessive_ref (meta_outlet)
        foreach ([
            "In the article’s example, a single household shifted peak usage past eight.",
            "This source's breakdown covers monthly substation costs across three counties.",
        ] as $s) {
            $res = $gate->check(['title' => 'Household Peak Usage and Substation Costs', 'body_html' => $this->cleanBody()."<p>{$s}</p>", 'min_words' => 100]);
            $this->assertContains('meta_outlet', array_column($res->issues, 'rule'), "meta_article_possessive_ref should hit: {$s}");
        }
        foreach ([
            "The company’s example shows how quarterly cash flow responds to rate cuts.",
            "Open-source licensing governs the repository’s example scripts and test fixtures.",
        ] as $s) {
            $res = $gate->check(['title' => 'Quarterly Cash Flow and Licensing Rules', 'body_html' => $this->cleanBody()."<p>{$s}</p>", 'min_words' => 100]);
            $this->assertTrue($res->passed(), "meta_article_possessive_ref false positive on: {$s}");
        }

        // 2. meta_source_ties (prompt_leak)
        foreach ([
            'The source ties winter freight delays directly to regional rail bottlenecks.',
            'Later in the same section, the source connects storage shortages to export caps.',
        ] as $s) {
            $res = $gate->check(['title' => 'Winter Rail Bottlenecks and Export Caps', 'body_html' => $this->cleanBody()."<p>{$s}</p>", 'min_words' => 100]);
            $this->assertContains('prompt_leak', array_column($res->issues, 'rule'), "meta_source_ties should hit: {$s}");
        }
        foreach ([
            'The source code ties each worker queue to a separate Redis key prefix.',
            'Engineers traced the leak to the source pipe behind the basement laundry sink.',
        ] as $s) {
            $res = $gate->check(['title' => 'Worker Queue Prefixes and Pipe Inspections', 'body_html' => $this->cleanBody()."<p>{$s}</p>", 'min_words' => 100]);
            $this->assertTrue($res->passed(), "meta_source_ties false positive on: {$s}");
        }

        // 3. meta_guide_verbs (meta_outlet)
        foreach ([
            'The guide gives commuters step-by-step instructions for regional fare passes.',
            'In closing, the guide recommends testing backup generators before autumn storms.',
        ] as $s) {
            $res = $gate->check(['title' => 'Regional Fare Passes and Generator Readiness', 'body_html' => $this->cleanBody()."<p>{$s}</p>", 'min_words' => 100]);
            $this->assertContains('meta_outlet', array_column($res->issues, 'rule'), "meta_guide_verbs should hit: {$s}");
        }
        foreach ([
            'The field guide gives hikers elevation profiles for six Cascade trailheads.',
            'Our museum guide recommends arriving before noon to tour the glass pavilion.',
        ] as $s) {
            $res = $gate->check(['title' => 'Cascade Trailheads and Museum Visiting Hours', 'body_html' => $this->cleanBody()."<p>{$s}</p>", 'min_words' => 100]);
            $this->assertTrue($res->passed(), "meta_guide_verbs false positive on: {$s}");
        }
    }

    public function test_v180_p2_zero_false_positive_meta_narrative_regexes(): void
    {
        $this->assertSame('1.9.1', Wordlists::RULES_VERSION);
        $gate = app(PublishGate::class);

        // 1. meta_in_material (prompt_leak)
        foreach ([
            'A report cited in the material found that 93% of scale-up leaders say growth is outpacing employee enablement.',
            'The figures listed in the source material cover three regional plants.',
            'Several assumptions noted in the provided material lack a fiscal year.',
            'Costs described in the source text were adjusted for inflation.',
        ] as $s) {
            $res = $gate->check(['title' => 'Scale-Up Growth Outpaces Employee Enablement', 'body_html' => $this->cleanBody()."<p>{$s}</p>", 'min_words' => 100]);
            $this->assertContains('prompt_leak', array_column($res->issues, 'rule'), "meta_in_material should hit: {$s}");
        }
        foreach ([
            'The alloy properties cited in the material safety data sheet matched our lab test.',
            'Engineers compared the thermal resistance values reported in the material specification.',
        ] as $s) {
            $res = $gate->check(['title' => 'Alloy Thermal Resistance Lab Results', 'body_html' => $this->cleanBody()."<p>{$s}</p>", 'min_words' => 100]);
            $this->assertTrue($res->passed(), "meta_in_material false positive on: {$s}");
        }

        // 2. meta_guide_places (meta_outlet)
        foreach ([
            'The guide places role-based access control and remote desktop on the Plus plan.',
            'This guide puts hardware warranty exclusions ahead of routine maintenance schedules.',
            'The guide frames quarterly audit checklists around supplier tier thresholds.',
            'This guide organizes tax deduction brackets by filing status.',
        ] as $s) {
            $res = $gate->check(['title' => 'Endpoint Access Control and Plan Tiers', 'body_html' => $this->cleanBody()."<p>{$s}</p>", 'min_words' => 100]);
            $this->assertContains('meta_outlet', array_column($res->issues, 'rule'), "meta_guide_places should hit: {$s}");
        }
        foreach ([
            'The museum guide places visitors inside the main turbine hall before noon.',
            'A quick-start guide puts safety warnings ahead of wiring diagrams.',
        ] as $s) {
            $res = $gate->check(['title' => 'Turbine Hall Tours and Safety Wiring', 'body_html' => $this->cleanBody()."<p>{$s}</p>", 'min_words' => 100]);
            $this->assertTrue($res->passed(), "meta_guide_places false positive on: {$s}");
        }
    }

    public function test_v190_false_positive_tightening_yesno_opener_and_first_person_quote_stripping(): void
    {
        $this->assertSame('1.9.1', Wordlists::RULES_VERSION);
        $gate = app(PublishGate::class);

        // 1. 合法英文新闻/指南句全部放行，不再被 MISSING_INFO_META / META_OUTLET / PROMPT_LEAKS 误杀
        $legitimateSentences = [
            'The report describes how EU regulators fined three logistics operators over filing delays.',
            'The cited study found higher winter range retention across heat-pump sedans.',
            'The trial does not establish causality.',
            'The story takes place in 1998 Tokyo.',
            'The piece shows wear along the bevel.',
            'This post keeps the fence gate level.',
            'Installers mounted the bracket using hardware from the provided kit.',
            'Public briefings relied on established scientific facts from federal weather logs.',
            'The guidance recommends filing quarterly estimates.',
            'Her account holds two factor backup codes.',
            'This account offers no overdraft protection.',
            'The source said regional utility filings should close before Friday.',
            'The author argues that municipal reserves need clearer winter benchmarks.',
        ];
        foreach ($legitimateSentences as $sentence) {
            $res = $gate->check([
                'title' => 'Regional Infrastructure and Consumer Filing Standards',
                'body_html' => $this->cleanBody()."<p>{$sentence}</p>",
                'min_words' => 100,
            ]);
            $this->assertTrue($res->passed(), "False positive on legitimate sentence \"{$sentence}\": ".json_encode($res->issues));
        }

        // 2. "It remains to be seen" 降级至 ai_cliche / warning，不再作为 prompt_leak 阻断发布
        $idiomRes = $gate->check([
            'title' => 'Regional Utilities Review Winter Grid Reserve Margins',
            'body_html' => $this->cleanBody().'<p>It remains to be seen whether winter demand peaks outpace substation upgrades.</p>',
            'min_words' => 100,
        ]);
        $idiomRules = array_column($idiomRes->issues, 'rule');
        $this->assertContains('ai_cliche', $idiomRules);
        $this->assertNotContains('prompt_leak', $idiomRules);
        $idiomPartition = PublishGate::partitionAfterRevision($idiomRes);
        $this->assertSame([], $idiomPartition['blocking']);
        $this->assertNotEmpty($idiomPartition['warnings']);

        // 3. TITLE_YESNO_OPENER：放行无问号祈使句与 Which 选择问句，仍拦截带问号是非问句
        $this->assertNull(PublishGate::matchesTitlePattern('Do your own roof check before winter storms hit', ['yesno_opener']));
        $this->assertNull(PublishGate::matchesTitlePattern('Which EV Charger Fits a 100-Amp Panel?', ['yesno_opener']));
        $this->assertSame('yesno_opener', PublishGate::matchesTitlePattern('Does Your Panel Support a 100-Amp EV Charger?', ['yesno_opener']));
        $this->assertSame('yesno_opener', PublishGate::matchesTitlePattern('Is the New Substation Ready for Winter Loads?', ['yesno_opener']));

        // 4. collectPatternIssues 对 first_person 剥离引语再匹配句子，避免豁免直接引语被误送局部修补
        $quotedSentence = 'The contractor wrote, "We tested every connector overnight during freezing conditions."';
        $unquotedSentence = 'We reviewed the winter charger logs after the utility published quarterly numbers.';
        $mixedBody = $this->cleanBody()."<p>{$quotedSentence}</p><p>{$unquotedSentence}</p>";
        $fpRes = $gate->check([
            'title' => 'Engineers Publish Field Report On Bay Capacity',
            'body_html' => $mixedBody,
            'min_words' => 100,
        ]);
        $fpIssues = array_values(array_filter($fpRes->issues, fn (array $i): bool => ($i['rule'] ?? '') === 'first_person'));
        $this->assertCount(1, $fpIssues);
        $this->assertSame($unquotedSentence, $fpIssues[0]['sentence'] ?? null);
        $this->assertSame('We reviewed', $fpIssues[0]['matched'] ?? null);

        // 同句既有豁免直接引语又有裸第一人称时，定位输出仍保留原句供子串精确替换
        $hybridSentence = 'We analyzed the relay logs after the foreman said, "We tested every breaker twice."';
        $hybridRes = $gate->check([
            'title' => 'Engineers Publish Field Report On Bay Capacity',
            'body_html' => $this->cleanBody()."<p>{$hybridSentence}</p>",
            'min_words' => 100,
        ]);
        $hybridFp = array_values(array_filter($hybridRes->issues, fn (array $i): bool => ($i['rule'] ?? '') === 'first_person'));
        $this->assertCount(1, $hybridFp);
        $this->assertSame($hybridSentence, $hybridFp[0]['sentence'] ?? null);
        $this->assertSame('We analyzed', $hybridFp[0]['matched'] ?? null);

        // 5. v2.8.2：正常报道句 "the author notes/says/writes" 不再误杀，仍拦截 "this author notes"
        foreach ([
            'The author notes that municipal transit ridership rebounded after autumn schedules expanded.',
            'The author says the paperback edition includes two archival chapters.',
        ] as $okSentence) {
            $okRes = $gate->check([
                'title' => 'New Transit History Book Examines Regional Rail Plans',
                'body_html' => $this->cleanBody()."<p>{$okSentence}</p>",
                'min_words' => 100,
            ]);
            $this->assertTrue($okRes->passed(), "False positive on \"{$okSentence}\": ".json_encode($okRes->issues));
        }

        $leakRes = $gate->check([
            'title' => 'New Transit History Book Examines Regional Rail Plans',
            'body_html' => $this->cleanBody().'<p>This author notes that the provided text omits fare figures.</p>',
            'min_words' => 100,
        ]);
        $this->assertContains('prompt_leak', array_column($leakRes->issues, 'rule'));
    }

    public function test_revision_keeps_distinct_evidence_when_fix_is_already_set(): void
    {
        $base = ['rule' => 'overlap', 'fix' => 'Rewrite', 'message' => 'Rewrite'];
        $actual = GateResult::revisionIssues([$base + ['detail' => 'First'], $base + ['detail' => 'Second']]);
        $this->assertSame(['First', 'Second'], array_column($actual, 'detail'));
        $this->assertSame(['Rewrite', 'Rewrite'], array_column($actual, 'problem'));
    }
}
