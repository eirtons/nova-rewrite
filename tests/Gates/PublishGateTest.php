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
    private function cleanBody(): string
    {
        return '<p>Regional operators opened twelve upgraded charging bays in October with updated power meters and public billing signage.</p>'
            .'<h2>Corridor Capacity Changes</h2>'
            .'<p>Crews installed liquid-cooled dispensers at highway plazas serving commuter sedans and commercial delivery vans. Local officials published inspection logs showing stable load balancing during evening rush hours. Drivers paid through tap cards or mobile wallets without mandatory account registration. Maintenance teams staged spare connectors at depot hubs along the route.</p>'
            .'<p>Municipal planners coordinated parking lane markings, curb lighting, and snow-clearing clearance around every pedestal. Fleet managers tested overnight turnaround times using standardCCS adapters before booking winter routes. Emergency shutoff switches sit beside each transformer cabinet with reflective labeling for rapid access.</p>'
            .'<h2>Grid Connection Timeline</h2>'
            .'<p>Utility engineers scheduled transformer upgrades across three substations before winter demand peaks arrive. Procurement filings list switchgear deliveries over the next two quarters while fiber telemetry links undergo final commissioning.</p>';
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
            'The guidance recommends regular checks.',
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
}
