<?php

declare(strict_types=1);

namespace Inova\NovaRewrite\Tests\Collect;

use Inova\NovaRewrite\Collect\StockImageMatcher;
use PHPUnit\Framework\TestCase;

final class StockImageMatcherTest extends TestCase
{
    public function test_build_topic_queries_strips_curly_possessives_acronyms_and_expands_visual_synonyms(): void
    {
        $bookcase = StockImageMatcher::buildTopicQueries(
            'A Bookcase Door Conceals a Hallway or Room Behind the Wall',
            'home',
            ['home']
        );
        $this->assertContains('bookshelf library', $bookcase);

        $kitchen = StockImageMatcher::buildTopicQueries(
            'A Pink Range Gives Jenny Marrs’ Kitchen a Playful Focal Point',
            'home',
            ['home']
        );
        $joined = strtolower(implode(' ', $kitchen));
        $this->assertStringNotContainsString('jenny', $joined);
        $this->assertStringNotContainsString('marrs', $joined);
        $this->assertStringContainsString('kitchen', $joined);

        $pantry = StockImageMatcher::buildTopicQueries(
            'Build a Dining Room Pantry Wall With IKEA BILLY Bookcases',
            'home',
            ['home']
        );
        $pantryJoined = strtolower(implode(' ', $pantry));
        $this->assertStringNotContainsString('ikea', $pantryJoined);
        $this->assertStringNotContainsString('billy', $pantryJoined);
    }

    public function test_cross_domain_guard_blocks_offtopic_traps_but_allows_matching_verticals(): void
    {
        $homeTokens = ['home', 'interior', 'renovation', 'kitchen', 'garden', 'storage'];

        $this->assertTrue(StockImageMatcher::violatesCrossDomainGuard('Eyeshadow, makeup, cosmetics, palette', $homeTokens));
        $this->assertTrue(StockImageMatcher::violatesCrossDomainGuard('Barber, barbershop, haircut, salon', $homeTokens));
        $this->assertTrue(StockImageMatcher::violatesCrossDomainGuard('Natural-history-museum, london, museum, interior', $homeTokens));
        $this->assertTrue(StockImageMatcher::violatesCrossDomainGuard('Escalator, shopping-mall, interior', $homeTokens));
        $this->assertTrue(StockImageMatcher::violatesCrossDomainGuard('Savings, investment, mortgage, currency', $homeTokens));
        $this->assertTrue(StockImageMatcher::violatesCrossDomainGuard('Angle-grinder, power-tool, metalwork', $homeTokens));
        $this->assertTrue(StockImageMatcher::violatesCrossDomainGuard('Frameless, sunglasses, beach, sand', $homeTokens));
        $this->assertTrue(StockImageMatcher::violatesCrossDomainGuard('Cassette-tape, magnetic-tape, storage', $homeTokens));
        $this->assertTrue(StockImageMatcher::violatesCrossDomainGuard('Cedar, seasonal, winter, snow', $homeTokens));
        $this->assertFalse(StockImageMatcher::violatesCrossDomainGuard('Modern bathroom, interior design, vanity', $homeTokens));

        // 对应垂类自动放行（零垂类误伤）
        $this->assertFalse(StockImageMatcher::violatesCrossDomainGuard('Eyeshadow, makeup, cosmetics', ['beauty', 'makeup', 'skincare']));
        $this->assertFalse(StockImageMatcher::violatesCrossDomainGuard('Savings, mortgage, currency', ['finance', 'investing', 'mortgage']));
        $this->assertFalse(StockImageMatcher::violatesCrossDomainGuard('Sunglasses, beach, vacation', ['travel', 'tourism', 'beach']));
        $this->assertFalse(StockImageMatcher::violatesCrossDomainGuard('Football stadium crowd matchday', ['football', 'soccer', 'matchday']));
    }

    public function test_score_candidate_prioritizes_primary_tag_density_and_domain_context(): void
    {
        $topicTokens = StockImageMatcher::tokenizeTitleForScoring('Personal Details Give Bathrooms a Softer, More Welcoming Feel', ['home']);
        $homeTokens = ['home', 'house', 'interior', 'design', 'renovation'];

        $plantTubScore = StockImageMatcher::scoreCandidate(
            'plant, bathroom, nature, tub',
            'https://pixabay.com/photos/plant-tub-bathroom-hygiene-7498330/',
            $topicTokens,
            $homeTokens
        );
        $modernBathScore = StockImageMatcher::scoreCandidate(
            'modern bathroom, interior design, bathroom vanity, bathroom mirror',
            'https://pixabay.com/photos/interior-design-bathroom-home-house-6799917/',
            $topicTokens,
            $homeTokens
        );

        $this->assertGreaterThan($plantTubScore, $modernBathScore);
    }

    public function test_weak_adjectives_do_not_match_vegetables_or_soap(): void
    {
        $greenPaintTokens = StockImageMatcher::tokenizeTitleForScoring('Green Paint Offers Room to Shift From Soft to Earthy', ['home']);
        $freshCabinetTokens = StockImageMatcher::tokenizeTitleForScoring('Six Wall Colors That Give Honey Oak Cabinets Fresh Context', ['home']);

        $this->assertSame(0, StockImageMatcher::titleMatchCount('Cabbage, green, leaves, vegetable', 'https://pixabay.com/photos/cabbage-green-1/', $greenPaintTokens));
        $this->assertSame(0, StockImageMatcher::titleMatchCount('Carrot, vegetable, root, fresh', 'https://pixabay.com/photos/carrot-fresh-2/', $freshCabinetTokens));
    }

    public function test_format_alt_preserves_relevant_late_tags_for_idempotent_purge_and_slug_prefix_dedup(): void
    {
        $domainTokens = ['home', 'renovation', 'interior'];
        $alt = StockImageMatcher::formatAlt(
            'hammer, nail, steel, workshop, bench, renovation, home',
            'diy renovation',
            $domainTokens
        );

        $this->assertStringContainsStringIgnoringCase('renovation', $alt);
        $this->assertTrue(StockImageMatcher::matchesAnyToken($alt, 'https://pixabay.com/photos/hammer-nail-999/', $domainTokens));

        $this->assertSame(
            StockImageMatcher::sourceUrlSlugPrefix('https://pixabay.com/photos/grinder-hitachi-power-tool-flexible-1412227/'),
            StockImageMatcher::sourceUrlSlugPrefix('https://pixabay.com/photos/grinder-hitachi-power-tool-flexible-1412228/')
        );
    }
}
