<?php

namespace Inova\NovaRewrite\Tests\Gates;

use Inova\NovaRewrite\Gates\PublishGate;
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
}
