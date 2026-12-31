<?php

namespace Inova\NovaRewrite\Tests\Pipeline;

use Inova\NovaRewrite\Gates\NumberCheck;
use Inova\NovaRewrite\Pipeline\ParagraphRevision;
use PHPUnit\Framework\TestCase;

class ParagraphRevisionTest extends TestCase
{
    public function test_only_one_plain_paragraph_can_be_changed(): void
    {
        $issues = [['code' => 'overlap_sentence', 'sentence' => 'A & B.']];
        $html = '<h2>Intro</h2><p>A &amp; B.</p><p>Keep.</p>';
        $patch = ParagraphRevision::locate($html, $issues, '');
        $this->assertNotNull($patch);
        $this->assertSame('<h2>Intro</h2><p>B &amp; A.</p><p>Keep.</p>', $patch->apply(['paragraph' => 'B & A.']));
        foreach (['', 'A & B.', '<script>alert(1)</script>', ['text']] as $bad) {
            $this->assertNull($patch->apply(['paragraph' => $bad]));
        }
        $this->assertNull($patch->apply(['paragraph' => 'new', 'title' => 'unexpected']));
        $this->assertNull(ParagraphRevision::locate($html.$html, $issues, ''));
        $this->assertNull(ParagraphRevision::locate('<p><a>A &amp; B.</a></p>', $issues, ''));
        $this->assertNull(ParagraphRevision::locate($html, [...$issues, ['code' => 'too_short']], ''));
    }

    public function test_short_article_only_gains_a_new_paragraph_in_the_selected_section(): void
    {
        $html = '<h2>A</h2><p>Original.</p><h2>B</h2><p>End.</p>';
        $target = ParagraphRevision::locate($html, [['code' => 'too_short']], 'Facts.');
        $this->assertStringContainsString('additional_words', $target->instructions());
        $this->assertSame("<h2>A</h2><p>Original.</p><p>Added.</p>\n<h2>B</h2><p>End.</p>", $target->apply(['paragraph' => 'Added.']));
    }

    public function test_number_target_and_ranked_source_evidence(): void
    {
        $source = 'Shipping costs rose 3%. Building permits fell 5%. Annual orders rose 7%. Retail prices fell 4%. Monthly sales rose 8%.';
        $html = '<p>Retail prices fell 4%.</p><p>Monthly sales rose 9%.</p>';
        $numbers = new NumberCheck;
        $issues = [['code' => 'number_check', 'fix' => $numbers->issues($html, $source)[0]]];
        $target = ParagraphRevision::locate($html, $issues, $source);
        $this->assertSame('Monthly sales rose 9%.', $target->paragraph);
        $evidence = $numbers->evidence($html, $source);
        $this->assertSame('Monthly sales rose 8%.', $evidence[0]);
        $this->assertCount(4, $evidence);
    }

    public function test_patch_requires_a_valid_response_and_whole_draft_approval(): void
    {
        $draft = ['body' => '<p>The first line.</p><p>Keep this.</p>', 'title' => 'Unchanged'];
        $issues = [['rule' => 'filler', 'sentence' => 'The first line.', 'fix' => 'Rephrase.']];
        $full = ['body' => 'Full revision'];
        foreach ([null, ['paragraph' => '<b>Bad</b>'], ['paragraph' => 'Short.'], ['paragraph' => 'Rejected by gate.'], ['paragraph' => 'Accepted by gate.']] as $result) {
            $revised = ParagraphRevision::revise(
                $draft, $issues, '', 5,
                request: function (string $instructions, array $payload, array $codes) use ($result) {
                    $this->assertSame(['filler'], $codes);
                    $this->assertSame(['paragraph' => 'The first line.', 'issues' => ['Rephrase.']], $payload);

                    return $result;
                },
                accept: fn ($candidate) => ! str_contains($candidate['body'], 'Rejected'),
                fallback: fn () => $full,
                bodyKey: 'body',
            );
            $this->assertSame(($result['paragraph'] ?? null) === 'Accepted by gate.'
                ? ['body' => '<p>Accepted by gate.</p><p>Keep this.</p>', 'title' => 'Unchanged']
                : $full, $revised);
        }
    }

    public function test_large_gap_skips_patch_and_transport_errors_do_not_trigger_another_call(): void
    {
        $draft = ['content' => '<h2>A</h2><p>First line.</p><h2>B</h2><p>End.</p>'];
        $issues = [['rule' => 'too_short']];
        $request = fn () => throw new \RuntimeException('timeout');
        $outcomes = [];
        $this->assertSame(['full'], ParagraphRevision::revise(
            $draft, $issues, 'Facts', 400, $request, fn () => true, fn () => ['full'],
            onOutcome: function (array $outcome) use (&$outcomes): void {
                $outcomes[] = $outcome;
            }
        ));
        $this->assertCount(1, $outcomes);
        $this->assertSame('skipped_to_fallback', $outcomes[0]['outcome']);
        $this->assertSame('gap_out_of_range', $outcomes[0]['reason']);
        $this->assertSame(12, strlen($outcomes[0]['revision_id']));

        $this->expectExceptionMessage('timeout');
        ParagraphRevision::revise($draft, $issues, 'Facts', 40, $request, fn () => true, fn () => $this->fail());
    }

    public function test_trims_harmless_newlines_and_records_outcome_correlation_on_pass_or_fallback(): void
    {
        $draft = ['content' => '<h2>One</h2><p>Initial.</p><h2>Two</h2><p>Closing.</p>'];
        $outcomes = [];
        $accepted = ParagraphRevision::revise(
            $draft,
            [['code' => 'too_short']],
            'Facts for expansion.',
            12,
            request: function (string $instructions, array $payload) {
                $this->assertGreaterThanOrEqual(30, $payload['additional_words']);

                return ['paragraph' => "Expanded with verified operational background details for readers.\n"];
            },
            accept: fn () => true,
            fallback: fn () => $this->fail('Should pass directly without full revision'),
            onOutcome: function (array $outcome) use (&$outcomes): void {
                $outcomes[] = $outcome;
            }
        );
        $this->assertStringContainsString('<p>Expanded with verified operational background details for readers.</p>', $accepted['content']);
        $this->assertSame('direct_pass', $outcomes[0]['outcome']);
        $this->assertNull($outcomes[0]['reason']);
    }

    public function test_coexisting_overlap_summary_inline_emphasis_and_fourth_wall_rules_locate_cleanly(): void
    {
        $html = '<h2>Overview</h2><p>The <strong>regional depot</strong> opens next Friday with twelve bays.</p><p>Keep unchanged.</p>';
        $issues = [
            ['rule' => 'overlap', 'fix' => 'Rewrite overlapping wording.'],
            ['rule' => 'overlap_sentence', 'sentence' => 'The regional depot opens next Friday with twelve bays.', 'fix' => 'Rewrite overlapping sentence.'],
        ];

        $target = ParagraphRevision::locate($html, $issues, '');
        $this->assertNotNull($target);
        $this->assertSame('The regional depot opens next Friday with twelve bays.', $target->paragraph);
        $this->assertSame(
            '<h2>Overview</h2><p>Twelve upgraded bays launch at the northern hub on Friday.</p><p>Keep unchanged.</p>',
            $target->apply(['paragraph' => 'Twelve upgraded bays launch at the northern hub on Friday.'])
        );

        // 含 <a> 的段落依然严格禁止局部纯文本覆盖
        $linked = '<p>See <a href="https://example.com">The regional depot opens next Friday with twelve bays.</a></p>';
        $this->assertNull(ParagraphRevision::locate($linked, $issues, ''));

        // 破第四面墙与元报道规则同样支持单段定位
        $metaHtml = '<p>The outlet reports that schedules changed overnight.</p><p>Normal details remain.</p>';
        $metaTarget = ParagraphRevision::locate($metaHtml, [
            ['rule' => 'meta_outlet', 'sentence' => 'The outlet reports that schedules changed overnight.', 'fix' => 'Name the publisher.'],
        ], '');
        $this->assertNotNull($metaTarget);
        $this->assertSame('The outlet reports that schedules changed overnight.', $metaTarget->paragraph);
    }

    public function test_multi_paragraph_batch_patch_rewrites_up_to_three_distinct_paragraphs(): void
    {
        $draft = [
            'content' => '<h2>Section</h2>'
                .'<p>First flagged sentence from the source report.</p>'
                .'<p>Clean middle paragraph that must stay intact.</p>'
                .'<p>Second flagged sentence using a cliché delve approach.</p>',
        ];
        $issues = [
            ['rule' => 'overlap', 'fix' => 'Reduce overlap.'],
            ['rule' => 'overlap_sentence', 'sentence' => 'First flagged sentence from the source report.', 'fix' => 'Rewrite first sentence.'],
            ['rule' => 'ai_cliche', 'sentence' => 'Second flagged sentence using a cliché delve approach.', 'fix' => 'Remove delve.'],
        ];

        $outcomes = [];
        $revised = ParagraphRevision::revise(
            $draft,
            $issues,
            'Source facts',
            10,
            request: function (string $instructions, array $payload) {
                $this->assertStringContainsString('"paragraphs"', $instructions);
                $this->assertCount(2, $payload['paragraphs']);

                return [
                    'paragraphs' => [
                        ['index' => 0, 'paragraph' => 'First freshly written sentence with concrete verified details.'],
                        ['index' => 1, 'paragraph' => 'Second clean paragraph using plain direct wording throughout.'],
                    ],
                ];
            },
            accept: fn () => true,
            fallback: fn () => $this->fail('Should pass directly via batch patch'),
            onOutcome: function (array $outcome) use (&$outcomes): void {
                $outcomes[] = $outcome;
            }
        );

        $this->assertSame('direct_pass', $outcomes[0]['outcome']);
        $this->assertStringContainsString('<p>First freshly written sentence with concrete verified details.</p>', $revised['content']);
        $this->assertStringContainsString('<p>Clean middle paragraph that must stay intact.</p>', $revised['content']);
        $this->assertStringContainsString('<p>Second clean paragraph using plain direct wording throughout.</p>', $revised['content']);
    }

    public function test_supports_five_paragraphs_inline_strong_list_items_blockquote_and_metadata_routing(): void
    {
        $this->assertSame(5, ParagraphRevision::MAX_BATCH_PARAGRAPHS);

        // 1. 允许修补输出保留成对 <strong>/<em>，同时拒绝属性注入与未闭合标签
        $html = '<h2>Specs</h2>'
            .'<p>Line <strong>one</strong> repeats old text.</p>'
            .'<ul><li><strong>Item two:</strong> repeats old detail.</li></ul>'
            .'<blockquote>Quoted sentence repeats old framing.</blockquote>'
            .'<p>Line four repeats old wording.</p>'
            .'<p>Line five repeats old note.</p>';

        $issues = [
            ['code' => 'overlap_sentence', 'sentence' => 'Line one repeats old text.', 'fix' => 'Rewrite 1.'],
            ['code' => 'overlap_sentence', 'sentence' => 'Item two: repeats old detail.', 'fix' => 'Rewrite 2.'],
            ['code' => 'ai_cliche', 'sentence' => 'Quoted sentence repeats old framing.', 'fix' => 'Rewrite 3.'],
            ['code' => 'filler', 'sentence' => 'Line four repeats old wording.', 'fix' => 'Rewrite 4.'],
            ['code' => 'meta_outlet', 'sentence' => 'Line five repeats old note.', 'fix' => 'Rewrite 5.'],
            ['code' => 'title_pattern', 'fix' => 'Remove colon from title.'],
        ];

        $metaCalled = false;
        $revised = ParagraphRevision::revise(
            ['title' => 'Old: Title', 'summary' => 'Valid summary.', 'content' => $html],
            $issues,
            'Source facts.',
            10,
            request: function (string $instructions, array $payload) {
                $this->assertCount(5, $payload['paragraphs']);

                return [
                    'paragraphs' => [
                        ['index' => 0, 'paragraph' => 'Updated <strong>line one</strong> uses fresh phrasing.'],
                        ['index' => 1, 'paragraph' => '<strong>Item two:</strong> delivers verified numbers.'],
                        ['index' => 2, 'paragraph' => 'Direct quote conveys <em>fresh context</em> cleanly.'],
                        ['index' => 3, 'paragraph' => 'Updated fourth paragraph states concrete facts.'],
                        ['index' => 4, 'paragraph' => 'Named agency confirmed the fifth point directly.'],
                    ],
                ];
            },
            accept: fn (array $d): bool => ! str_contains($d['title'], ':') && str_contains($d['content'], '<strong>Item two:</strong>'),
            fallback: fn () => $this->fail('Should pass directly via 5-block patch + metadata fixer'),
            metadataFixer: function (array $d, array $metaIssues) use (&$metaCalled): array {
                $metaCalled = true;
                $this->assertCount(1, $metaIssues);
                $this->assertSame('title_pattern', $metaIssues[0]['code']);

                return ['title' => 'Fresh Declarative Title Without Colon'];
            }
        );

        $this->assertTrue($metaCalled);
        $this->assertSame('Fresh Declarative Title Without Colon', $revised['title']);
        $this->assertStringContainsString('<p>Updated <strong>line one</strong> uses fresh phrasing.</p>', $revised['content']);
        $this->assertStringContainsString('<li><strong>Item two:</strong> delivers verified numbers.</li>', $revised['content']);
        $this->assertStringContainsString('<blockquote>Direct quote conveys <em>fresh context</em> cleanly.</blockquote>', $revised['content']);

        // 2. 属性注入、未闭合标签与危险标签仍必须被拒绝
        $single = ParagraphRevision::locate('<p>Flagged sentence here.</p>', [['code' => 'filler', 'sentence' => 'Flagged sentence here.']], '');
        $this->assertNotNull($single);
        $this->assertNull($single->apply(['paragraph' => '<strong onclick="x()">Bad</strong>']));
        $this->assertNull($single->apply(['paragraph' => '<strong>Unclosed tag']));
        $this->assertNull($single->apply(['paragraph' => '<a href="https://evil.test">Link</a>']));

        // 3. 单 <h2> 短文也支持 too_short 局部扩写 + 元数据分流
        $shortHtml = '<h2>Single Section</h2><p>Short lead statement here.</p>';
        $expanded = ParagraphRevision::revise(
            ['title' => 'Colon: Title', 'content' => $shortHtml],
            [['code' => 'too_short'], ['code' => 'title_pattern', 'fix' => 'Fix title']],
            'Facts for expansion.',
            12,
            request: fn () => ['paragraph' => 'Additional verified details expand the single section cleanly for readers.'],
            accept: fn (array $d): bool => ! str_contains($d['title'], ':'),
            fallback: fn () => $this->fail('Single-H2 too_short + metadata should pass via patch'),
            metadataFixer: fn () => ['title' => 'Expanded Single Section Headline']
        );
        $this->assertSame('Expanded Single Section Headline', $expanded['title']);
        $this->assertStringContainsString('Additional verified details', $expanded['content']);
    }

    public function test_v263_soft_whole_body_filter_partial_skip_and_revise_with_progress(): void
    {
        // 1. 纯软节奏提示不送局部/全文重写
        $this->assertTrue(ParagraphRevision::isSoftWholeBodyOnly([['code' => 'monotone_rhythm']]));
        $this->assertTrue(ParagraphRevision::isSoftWholeBodyOnly([['rule' => 'monotone_rhythm'], ['rule' => 'attribution_density']]));
        $this->assertFalse(ParagraphRevision::isSoftWholeBodyOnly([['code' => 'monotone_rhythm'], ['code' => 'overlap_sentence']]));

        // 2. locateMultiple 支持跳过最多 1 处不可唯一定位项（如带 <a> 链接的段落），先修好其余可定位段落
        $html = '<h2>Details</h2>'
            .'<p>First overlapping line matches source text.</p>'
            .'<p>Second <a href="https://example.com">linked overlapping line</a> cannot be patched.</p>'
            .'<p>Third line contains cliche delve phrasing.</p>';

        $issues = [
            ['code' => 'overlap_sentence', 'sentence' => 'First overlapping line matches source text.', 'fix' => 'Rewrite 1.'],
            ['code' => 'overlap_sentence', 'sentence' => 'Second linked overlapping line cannot be patched.', 'fix' => 'Rewrite 2.'],
            ['code' => 'ai_cliche', 'sentence' => 'Third line contains cliche delve phrasing.', 'fix' => 'Remove delve.'],
        ];

        $batch = ParagraphRevision::locateMultiple($html, $issues, 'Source facts.');
        $this->assertNotNull($batch);
        $this->assertCount(2, $batch);

        // 3. reviseWithProgress：首轮局部修补把阻断数从 2 降到 1 时保留成果并补第 2 轮局部修补直通，避免回退全文重写
        $draft = [
            'content' => '<h2>Details</h2>'
                .'<p>First overlapping line matches source text.</p>'
                .'<p>Third line contains cliche delve phrasing.</p>',
        ];
        $round = 0;
        $final = ParagraphRevision::reviseWithProgress(
            $draft,
            [
                ['code' => 'overlap_sentence', 'sentence' => 'First overlapping line matches source text.', 'fix' => 'Rewrite 1.'],
                ['code' => 'ai_cliche', 'sentence' => 'Third line contains cliche delve phrasing.', 'fix' => 'Remove delve.'],
            ],
            'Source facts.',
            5,
            evaluateIssues: function (array $d): array {
                $out = [];
                if (str_contains($d['content'], 'overlapping')) {
                    $out[] = ['code' => 'overlap_sentence', 'sentence' => 'First overlapping line matches source text.', 'fix' => 'Rewrite 1.'];
                }
                if (str_contains($d['content'], 'delve')) {
                    $sentence = str_contains($d['content'], 'still mentions')
                        ? 'Third line still mentions delve phrasing.'
                        : 'Third line contains cliche delve phrasing.';
                    $out[] = ['code' => 'ai_cliche', 'sentence' => $sentence, 'fix' => 'Remove delve.'];
                }

                return $out;
            },
            request: function (string $instructions, array $payload) use (&$round): array {
                $round++;
                if ($round === 1) {
                    // 首轮仅修好第 1 段，第 2 段误留 delve（阻断数 2 -> 1）
                    return [
                        'paragraphs' => [
                            ['index' => 0, 'paragraph' => 'First freshly rewritten line with concrete facts.'],
                            ['index' => 1, 'paragraph' => 'Third line still mentions delve phrasing.'],
                        ],
                    ];
                }

                // 第 2 轮仅需单段修补第 2 段即可全清
                return ['paragraph' => 'Third line uses plain direct factual wording.'];
            },
            accept: fn (array $d): bool => ! str_contains($d['content'], 'overlapping') && ! str_contains($d['content'], 'delve'),
            fallback: fn () => $this->fail('Should pass directly in round 2 without full revision'),
        );

        $this->assertSame(2, $round);
        $this->assertStringNotContainsString('overlapping', $final['content']);
        $this->assertStringNotContainsString('delve', $final['content']);
    }

    public function test_v281_too_short_section_boundary_progress_retention_single_collapse_and_insufficient_marker(): void
    {
        // 1. too_short 绝不跨 <h2> 吞节：首节仅含 <ul> 或 <table> 时不得把扩写插进第 2 节
        $ulFirstHtml = '<h2>Specs</h2><ul><li>Range: 300 miles</li></ul><h2>Charging</h2><p>Fast charging adds 180 miles.</p>';
        $this->assertNull(ParagraphRevision::locate($ulFirstHtml, [['code' => 'too_short']], 'Source facts.'));

        $tableFirstHtml = '<h2>Specs</h2><table><tr><td>Range</td><td>300 miles</td></tr></table><h2>Charging</h2><p>Fast charging adds 180 miles.</p>';
        $this->assertNull(ParagraphRevision::locate($tableFirstHtml, [['code' => 'too_short']], 'Source facts.'));

        // 首节含多段 <p> 时仍精准插在首节末尾（第 2 个 <h2> 之前）
        $multiPFirst = '<h2>First</h2><p>Para one.</p><p>Para two.</p><h2>Second</h2><p>End.</p>';
        $targetFirst = ParagraphRevision::locate($multiPFirst, [['code' => 'too_short']], 'Facts.');
        $this->assertNotNull($targetFirst);
        $this->assertSame(
            "<h2>First</h2><p>Para one.</p><p>Para two.</p><p>Added.</p>\n<h2>Second</h2><p>End.</p>",
            $targetFirst->apply(['paragraph' => 'Added.'])
        );

        // 2a. reviseWithProgress：第 2 轮失败时不得丢弃第 1 轮已减错的 $bestProgress（0 参向后兼容 fallback 返回初稿时保留最佳进度）
        $draft = [
            'content' => '<h2>Details</h2>'
                .'<p>First overlapping line matches source text.</p>'
                .'<p>Second line contains cliche delve phrasing.</p>',
        ];
        $round = 0;
        $fallbackCalled = false;
        $keptBest = ParagraphRevision::reviseWithProgress(
            $draft,
            [
                ['code' => 'overlap_sentence', 'sentence' => 'First overlapping line matches source text.', 'fix' => 'Rewrite 1.'],
                ['code' => 'ai_cliche', 'sentence' => 'Second line contains cliche delve phrasing.', 'fix' => 'Remove delve.'],
            ],
            'Source facts.',
            5,
            evaluateIssues: function (array $d): array {
                $out = [];
                if (str_contains($d['content'], 'overlapping')) {
                    $out[] = ['code' => 'overlap_sentence', 'sentence' => 'First overlapping line matches source text.', 'fix' => 'Rewrite 1.'];
                }
                if (str_contains($d['content'], 'delve')) {
                    $sentence = str_contains($d['content'], 'still has')
                        ? 'Second line still has delve phrasing.'
                        : 'Second line contains cliche delve phrasing.';
                    $out[] = ['code' => 'ai_cliche', 'sentence' => $sentence, 'fix' => 'Remove delve.'];
                }

                return $out;
            },
            request: function () use (&$round): ?array {
                $round++;
                if ($round === 1) {
                    return [
                        'paragraphs' => [
                            ['index' => 0, 'paragraph' => 'First freshly rewritten line with concrete facts.'],
                            ['index' => 1, 'paragraph' => 'Second line still has delve phrasing.'],
                        ],
                    ];
                }

                // 第 2 轮失败返回 null
                return null;
            },
            accept: fn (array $d): bool => ! str_contains($d['content'], 'overlapping') && ! str_contains($d['content'], 'delve'),
            fallback: function () use (&$fallbackCalled, $draft): array {
                $fallbackCalled = true;

                return $draft;
            },
        );
        $this->assertTrue($fallbackCalled);
        $this->assertStringNotContainsString('overlapping', $keptBest['content']);
        $this->assertStringContainsString('still has delve', $keptBest['content']);

        // 2b. reviseWithProgress：当 $currentIssues === [] 时必须再过 $accept()，严禁绕过 $accept() 直接返回
        $acceptChecks = 0;
        $fallbackReceived = null;
        $strictFinal = ParagraphRevision::reviseWithProgress(
            ['content' => '<p>Line with delve wording here.</p><p>Keep unchanged.</p>', 'title' => 'Bad Title'],
            [['code' => 'ai_cliche', 'sentence' => 'Line with delve wording here.', 'fix' => 'Remove delve.']],
            'Facts.',
            4,
            evaluateIssues: fn (array $d): array => str_contains($d['content'], 'delve')
                ? [['code' => 'ai_cliche', 'sentence' => 'Line with delve wording here.', 'fix' => 'Remove delve.']]
                : [],
            request: fn () => ['paragraph' => 'Clean direct wording replaces it.'],
            accept: function (array $d) use (&$acceptChecks): bool {
                $acceptChecks++;

                return ($d['title'] ?? '') === 'Approved Title' && ! str_contains($d['content'], 'delve');
            },
            fallback: function (array $best) use (&$fallbackReceived): array {
                $fallbackReceived = $best;

                return array_merge($best, ['title' => 'Approved Title']);
            },
        );
        $this->assertGreaterThanOrEqual(2, $acceptChecks);
        $this->assertNotNull($fallbackReceived);
        $this->assertStringNotContainsString('delve', $fallbackReceived['content']);
        $this->assertSame('Approved Title', $strictFinal['title']);

        // 3. locateMultiple 跳过 1 处不可定位项后余项同落 1 段（count === 1）时，改走单段修补而非返回 null
        $collapseHtml = '<h2>Details</h2>'
            .'<p>First sentence uses delve and the outlet reports updates.</p>'
            .'<p>Second <a href="https://example.com">linked overlapping line</a> cannot be patched.</p>';
        $collapseIssues = [
            ['code' => 'ai_cliche', 'sentence' => 'First sentence uses delve and the outlet reports updates.', 'fix' => 'Remove delve.'],
            ['code' => 'meta_outlet', 'sentence' => 'First sentence uses delve and the outlet reports updates.', 'fix' => 'Name publisher.'],
            ['code' => 'overlap_sentence', 'sentence' => 'Second linked overlapping line cannot be patched.', 'fix' => 'Rewrite linked line.'],
        ];
        $collapsedBatch = ParagraphRevision::locateMultiple($collapseHtml, $collapseIssues, 'Facts.');
        $this->assertNotNull($collapsedBatch);
        $this->assertCount(1, $collapsedBatch);
        $this->assertCount(2, $collapsedBatch[0]['issues']);

        $seenSinglePayload = null;
        $collapsedRevised = ParagraphRevision::revise(
            ['content' => $collapseHtml],
            $collapseIssues,
            'Facts.',
            6,
            request: function (string $instructions, array $payload) use (&$seenSinglePayload): array {
                $seenSinglePayload = $payload;
                $this->assertStringContainsString('"paragraph"', $instructions);

                return ['paragraph' => 'First sentence uses direct factual wording from Reuters.'];
            },
            accept: fn (array $d): bool => str_contains($d['content'], 'direct factual wording'),
            fallback: fn () => $this->fail('Collapsed single-paragraph batch should run single-paragraph repair'),
        );
        $this->assertArrayHasKey('paragraph', $seenSinglePayload);
        $this->assertCount(2, $seenSinglePayload['issues']);
        $this->assertStringContainsString('direct factual wording from Reuters.', $collapsedRevised['content']);

        // 4. too_short 缺料提示词与 [INSUFFICIENT_CONTENT] 标记对齐，且 sanitizePatchText 拒绝直接写入标记
        $shortTarget = ParagraphRevision::locate('<h2>One</h2><p>Initial line.</p><h2>Two</h2><p>End.</p>', [['code' => 'too_short']], 'Facts.');
        $this->assertNotNull($shortTarget);
        $this->assertStringContainsString('[INSUFFICIENT_CONTENT]', $shortTarget->instructions());
        $this->assertStringNotContainsString('empty paragraph', $shortTarget->instructions());
        $this->assertNull($shortTarget->apply(['paragraph' => '[INSUFFICIENT_CONTENT]']));

        $insuffOutcomes = [];
        $fallbackRes = ParagraphRevision::revise(
            ['content' => '<h2>One</h2><p>Initial line.</p><h2>Two</h2><p>End.</p>'],
            [['code' => 'too_short']],
            'Facts.',
            15,
            request: fn () => ['paragraph' => '[INSUFFICIENT_CONTENT]'],
            accept: fn () => true,
            fallback: fn () => ['content' => 'fallback'],
            onOutcome: function (array $outcome) use (&$insuffOutcomes): void {
                $insuffOutcomes[] = $outcome;
            },
        );
        $this->assertSame(['content' => 'fallback'], $fallbackRes);
        $this->assertSame('insufficient_content', $insuffOutcomes[0]['reason']);
    }

    public function test_expansion_rejects_recycled_paragraphs_across_sections_but_allows_new_facts(): void
    {
        $html = '<h2>Start</h2><p>First paragraph.</p><h2>End</h2><p>The new bridge will open to all local residents in early May.</p>';
        $target = ParagraphRevision::locate($html, [['rule' => 'too_short']], 'Facts.');
        $this->assertNull($target->apply(['paragraph' => 'First paragraph.']));
        $this->assertNull($target->apply(['paragraph' => 'THE new <strong>bridge</strong> will open to all local residents in early May!']));
        $this->assertNull($target->apply(['paragraph' => 'The new bridge will open to all local residents in early May, officials said.']));
        $this->assertNotNull($target->apply(['paragraph' => 'The new bridge will connect two towns and cut travel time by ten minutes.']));
    }
}
