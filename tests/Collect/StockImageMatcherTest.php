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

    public function test_decade_tokens_never_throw_type_error_and_place_names_do_not_pull_birds_trams_or_lenses(): void
    {
        $homeTokens = ['home', 'interior', 'renovation', 'kitchen', 'living', 'cabinet', 'wood', 'remodel', 'wall', 'house', 'storage'];

        // 1970s 剥去 s 后成为数字串 '1970'，严禁触发 strict_types TypeError
        $decadeTokens = StockImageMatcher::tokenizeTitleForScoring('A 1970s Kitchen Gets Warm Oak Cabinets and New Lighting', ['home']);
        $this->assertContains('kitchen', $decadeTokens);
        $this->assertNotContains('1970', $decadeTokens);

        // 含欧美地名（Kentish Town / Dulwich / Boulder）的标题，Query 1 应优先垂类实词（kitchen/living/wood）而非地名
        $kentishQ = StockImageMatcher::buildTopicQueries('In Kentish Town, a Beech Kitchen Doubles as a Living Room', 'home', ['home'], 3, $homeTokens);
        $this->assertSame('kitchen living', $kentishQ[0]);

        $boulderQ = StockImageMatcher::buildTopicQueries('Old Wood Gives a New Boulder Kitchen a Head Start on Patina', 'home', ['home'], 3, $homeTokens);
        $this->assertSame('wood kitchen', $boulderQ[0]);

        // 海鸟、电车、相机镜头、单行道牌全部被跨类守卫与垂类门禁双杀
        $this->assertTrue(StockImageMatcher::violatesCrossDomainGuard('Kentish plovers, birds, perched, animals', $homeTokens));
        $this->assertTrue(StockImageMatcher::violatesCrossDomainGuard('Dulwich-hill, tram, light-rail, streetcar', $homeTokens));
        $this->assertTrue(StockImageMatcher::violatesCrossDomainGuard('Focal-length, studio, teleconverter, lens', $homeTokens));
        $this->assertTrue(StockImageMatcher::violatesCrossDomainGuard('One way sign, wall, black and white, brick', $homeTokens));
        $this->assertFalse(StockImageMatcher::passesTopicAndDomainGate(
            'Boulder, forest, stream, rock',
            'https://pixabay.com/photos/boulder-forest-stream-1/',
            StockImageMatcher::tokenizeTitleForScoring('Old Wood Gives a New Boulder Kitchen a Head Start', ['home']),
            $homeTokens
        ));
        // 视觉同义词值（bookshelf）应被识别为合法已知视觉词放行
        $this->assertTrue(StockImageMatcher::passesTopicAndDomainGate(
            'bookshelf, wooden, hallway, door, library',
            'https://pixabay.com/photos/wooden-bookshelf-door-8881/',
            StockImageMatcher::tokenizeTitleForScoring('A Bookcase Door Conceals a Hallway', ['home']),
            ['home', 'interior', 'renovation']
        ));
        // 对应垂类（摄影/旅游/宠物）依然正常放行
        $this->assertFalse(StockImageMatcher::violatesCrossDomainGuard('Focal-length, camera-lens, dslr', ['photography', 'camera', 'lens']));
        $this->assertFalse(StockImageMatcher::violatesCrossDomainGuard('Birds, wildlife, nature', ['nature', 'wildlife', 'outdoors']));

        // copy-space 全局拦截 + 非人物/非户外站拦截人物棚拍与野外自然风景，对应垂类自动放行
        $this->assertTrue(StockImageMatcher::isExcludedSubject('Wall, copy-space, one, child'));
        $this->assertTrue(StockImageMatcher::isExcludedSubject('Studio, copy space, full length, woman'));
        $this->assertTrue(StockImageMatcher::violatesCrossDomainGuard('Garden, retired, elderly-woman, senior', $homeTokens));
        $this->assertTrue(StockImageMatcher::violatesCrossDomainGuard('Boulder, wood, forest, stream', $homeTokens));
        $this->assertTrue(StockImageMatcher::violatesCrossDomainGuard('Seasonal, oregon, autumn', $homeTokens));
        $this->assertTrue(StockImageMatcher::violatesCrossDomainGuard('Garden, phoenix, phoenix-dactylifera, palm', $homeTokens));
        $this->assertFalse(StockImageMatcher::violatesCrossDomainGuard('Garden, retired, elderly-woman, senior', ['retirement', 'senior', 'planning']));
        $this->assertFalse(StockImageMatcher::violatesCrossDomainGuard('Boulder, wood, forest, stream', ['outdoors', 'hiking', 'camping']));
        $this->assertNotContains('retired', StockImageMatcher::tokenizeTitleForScoring('An Oregon Home Takes Shape Inside a Retired Boeing 727', ['home']));
    }
}
