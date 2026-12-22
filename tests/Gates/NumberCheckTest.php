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
}
