<?php

namespace Inova\NovaRewrite\Tests\Gates;

use Inova\NovaRewrite\Gates\NumberCheck;
use Inova\NovaRewrite\Tests\TestCase;

class NumberCheckTest extends TestCase
{
    public function test_accepts_ranges_plus_values_and_example_asides(): void
    {
        $checker = new NumberCheck;
        $facts = 'The pack costs $35,000-$45,000 and charges in 15 to 60+ minutes with two ports.';
        $body = '<p>Buyers face a $35,000 to $45,000 range, 15 to 60+ minutes charging, and 2 ports.</p>'
            .'<aside class="example"><p>Illustrative calculation: $999,999 over 42 months.</p></aside>';

        $this->assertSame([], $checker->issues($body, $facts));
    }

    public function test_flags_unverified_numbers(): void
    {
        $checker = new NumberCheck;
        $facts = 'Sales rose 12% in 2025.';
        $body = '<p>Sales rose 28% in 2025.</p>';

        $issues = $checker->issues($body, $facts);
        $this->assertCount(1, $issues);
        $this->assertStringContainsString('28%', $issues[0]);
    }

    public function test_accepts_ap_style_dates_ordinals_hyphenated_units_and_word_units(): void
    {
        $checker = new NumberCheck;
        $facts = 'The player returned on Dec. 27, 2026 after a three-week absence and posted a 3-0 week by Feb. 11th.';
        $body = '<p>He returned on December 27, 2026 after missing 3 weeks and finished a 3-0 week ahead of February 11.</p>';

        $this->assertSame([], $checker->issues($body, $facts));
    }

    public function test_does_not_fabricate_zero_day_dates_from_month_words(): void
    {
        $checker = new NumberCheck;
        $facts = 'Updated in December 2026 with a 0-0 score.';
        $body = '<p>In December 2026, the game stayed at 0-0.</p>';

        $this->assertSame([], $checker->issues($body, $facts));
    }

    public function test_still_flags_fabricated_hyphenated_or_date_values(): void
    {
        $checker = new NumberCheck;
        $facts = 'The update occurred on Dec. 27, 2026 with a 3-week timeline.';
        $body = '<p>The update occurred on December 29, 2026 with a 5-week timeline.</p>';

        $issues = $checker->issues($body, $facts);
        $this->assertCount(2, $issues);
    }

    public function test_evidence_matches_short_alphanumeric_terms_and_attaches_preceding_subject(): void
    {
        $checker = new NumberCheck;
        $facts = 'Solar installers cut prices 10% in May. '
            .'Rivian opened its EV plant on Tuesday. '
            .'It will add 7,500 EV jobs across Q3 operations. '
            .'Unrelated transit ridership rose 4% in June.';
        $draft = '<p>Rivian EV plant jobs in Q3 could reach 9,900.</p>';

        $evidence = $checker->evidence($draft, $facts);

        $this->assertNotEmpty($evidence);
        $this->assertStringContainsString('7,500', $evidence[0]);
        $this->assertStringContainsString('Rivian opened its EV plant on Tuesday.', $evidence[0]);
    }
}
