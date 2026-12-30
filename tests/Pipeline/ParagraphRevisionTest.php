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
}
