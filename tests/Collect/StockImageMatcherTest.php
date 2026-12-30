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

    public function test_extended_cross_domain_guards_powder_room_and_preferred_queries(): void
    {
        $interiorTokens = ['interior', 'furniture', 'living', 'bedroom', 'bathroom', 'cabinet', 'lighting'];

        // 跨垂类歪图拦截（食材/香料/医疗/税务/数码外设/日历/宗教雕像/涂鸦/垃圾/乐器/建筑外立面/概念图/零售过道）
        $this->assertTrue(StockImageMatcher::violatesCrossDomainGuard('Spices, cinnamon, paprika, seasoning', $interiorTokens));
        $this->assertTrue(StockImageMatcher::violatesCrossDomainGuard('Eggplant, aubergine, fresh herbs, basil, cooking', $interiorTokens));
        $this->assertTrue(StockImageMatcher::violatesCrossDomainGuard('Doctor, stethoscope, hospital, medical', $interiorTokens));
        $this->assertTrue(StockImageMatcher::violatesCrossDomainGuard('Tax return, accountant, invoice, payroll', $interiorTokens));
        $this->assertTrue(StockImageMatcher::violatesCrossDomainGuard('Mechanical keyboard, smartphone, computer mouse', $interiorTokens));
        $this->assertTrue(StockImageMatcher::violatesCrossDomainGuard('Day planner, chalkboard, sticky notes', $interiorTokens));
        $this->assertTrue(StockImageMatcher::violatesCrossDomainGuard('Graffiti, street art, spray paint', $interiorTokens));
        $this->assertTrue(StockImageMatcher::violatesCrossDomainGuard('Garbage, dumpster, crumpled paper', $interiorTokens));
        $this->assertTrue(StockImageMatcher::violatesCrossDomainGuard('Acoustic guitar, violin, orchestra', $interiorTokens));
        $this->assertTrue(StockImageMatcher::violatesCrossDomainGuard('Abandoned, derelict, historic building facade', $interiorTokens));
        $this->assertTrue(StockImageMatcher::violatesCrossDomainGuard('Cost of living, euros, dreamcatcher, straw bales', $interiorTokens));
        $this->assertTrue(StockImageMatcher::violatesCrossDomainGuard('Supermarket aisle, grocery, clothing store', $interiorTokens));

        // barrel chair 合法室内家具不误杀；对应垂类自动放行
        $this->assertFalse(StockImageMatcher::violatesCrossDomainGuard('Velvet barrel chair, living room, modern furniture', $interiorTokens));
        $this->assertFalse(StockImageMatcher::violatesCrossDomainGuard('Spices, cinnamon, baking, pastry', ['food', 'baking', 'cooking']));
        $this->assertFalse(StockImageMatcher::violatesCrossDomainGuard('Eggplant, vegetables, garden harvest', ['garden', 'gardening', 'plants']));
        $this->assertFalse(StockImageMatcher::violatesCrossDomainGuard('Mechanical keyboard, laptop screen, coding', ['tech', 'software', 'hardware']));

        // powder room 替换 + 颜色食材词忽略
        $powderQueries = StockImageMatcher::buildTopicQueries('A Tiny Powder Room With Sage and Eggplant Walls', 'interior', ['interior']);
        $joined = strtolower(implode(' ', $powderQueries));
        $this->assertStringNotContainsString('powder', $joined);
        $this->assertStringNotContainsString('sage', $joined);
        $this->assertStringNotContainsString('eggplant', $joined);
        $this->assertStringContainsString('bathroom', $joined);

        // AI 输出配图检索词规范化
        $this->assertSame(
            ['oak kitchen island', 'brass pendant lighting'],
            StockImageMatcher::normalizePreferredQueries(['  <b>Oak Kitchen Island</b>  ', 'Brass Pendant Lighting!!', 'third ignored', 'oak kitchen island'])
        );
        $this->assertSame(['modern walnut sideboard'], StockImageMatcher::normalizePreferredQueries('Modern Walnut Sideboard, 123, a'));
    }

    public function test_v262_phrase_matching_brand_safety_guards_and_concrete_food_tokens(): void
    {
        // 1. 多词短语匹配优先，禁止把 traditional ira / small business / machine learning / March Madness 拆成高歧义单字
        $this->assertFalse(StockImageMatcher::matchesDomainPhrases(
            'traditional, traditional clothing, kimono, geisha, asia',
            'https://pixabay.com/photos/girls-asia-kimono-geishas-ceremony-1822521/',
            ['traditional ira', 'roth ira'],
            [],
            'retirement'
        ));
        $this->assertTrue(StockImageMatcher::matchesDomainPhrases(
            'traditional ira, retirement planning, finance, tax',
            'https://pixabay.com/photos/retirement-planning-tax-12345/',
            ['traditional ira', 'roth ira'],
            [],
            'retirement'
        ));
        $this->assertFalse(StockImageMatcher::matchesDomainPhrases(
            'small, toy, figurine, minifigure',
            'https://pixabay.com/photos/lego-toys-figurines-1044891/',
            ['small business'],
            [],
            'smallbiz'
        ));
        $this->assertNotContains('march', StockImageMatcher::tokenizeTitleForScoring('Ernie Johnson Plans to Keep March Madness for Two More Years', ['sports']));
        $this->assertNotContains('cup', StockImageMatcher::tokenizeTitleForScoring('World Cup Qualification Schedule Sets Dates', ['sports']));
        $this->assertNotContains('plate', StockImageMatcher::tokenizeTitleForScoring('Can a License Plate Become a Tray, Birdhouse or Pendant Light?', ['home']));

        // 2. 具象实词 eggplant/aubergine/sage/milk 移出通用忽略词，且单词 range 不再误映射炉灶
        $foodTokens = StockImageMatcher::tokenizeTitleForScoring('Grilled Eggplant With Sage and Milk Glaze', ['grilling']);
        $this->assertContains('eggplant', $foodTokens);
        $this->assertContains('sage', $foodTokens);
        $this->assertContains('milk', $foodTokens);

        $shotgunTokens = StockImageMatcher::tokenizeTitleForScoring('Duck Shotguns Range From $699 to $2,500 in Field Tests', ['outdoors']);
        $this->assertNotContains('stove', $shotgunTokens);
        $this->assertNotContains('oven', $shotgunTokens);

        // 3. 品牌安全黑名单 + 跨垂类守卫（含 climate/environment/ecology/conservation 放行自然组）
        $this->assertFalse(StockImageMatcher::passesIngestionGuards('water, drop, toilet, nature, gout', 'https://pixabay.com/photos/water-drop-toilet-nature-gout-4531474/', '', ['gadgets']));
        $this->assertFalse(StockImageMatcher::passesIngestionGuards('parents, father, mother', 'https://pixabay.com/photos/parents-father-mother-pooping-7633294/', '', ['personalfinance']));
        $this->assertFalse(StockImageMatcher::passesIngestionGuards('google, marketing', 'https://pixabay.com/photos/google-grants-google-adwords-4297725/', '', ['science']));
        $this->assertFalse(StockImageMatcher::passesIngestionGuards('bill, gates, statue', 'https://pixabay.com/photos/boston-bill-gates-wise-saying-680404/', '', ['itpro']));

        $this->assertTrue(StockImageMatcher::violatesCrossDomainGuard('kimono, geisha, dancer, lantern', ['retirement', 'ira']));
        $this->assertTrue(StockImageMatcher::violatesCrossDomainGuard('lego, minifigure, toy, figurine', ['smallbiz', 'business']));
        $this->assertTrue(StockImageMatcher::violatesCrossDomainGuard('milling-machine, industrial, power-pole, pylon', ['ai', 'software']));
        $this->assertTrue(StockImageMatcher::violatesCrossDomainGuard('cherry-blossoms, pink, spring', ['remodeling', 'cabinet', 'wood']));
        $this->assertTrue(StockImageMatcher::violatesCrossDomainGuard('bottles, alcohol, liquor, glass', ['photography', 'camera']));
        $this->assertTrue(StockImageMatcher::violatesCrossDomainGuard('girlfriends, friendship, hug, trust', ['realestate', 'construction']));
        $this->assertTrue(StockImageMatcher::violatesCrossDomainGuard('cockpit, pilot, motorcycle, floppy-disk', ['itpro', 'software']));
        $this->assertFalse(StockImageMatcher::violatesCrossDomainGuard('glacier, snow, mountain, river, wildlife', ['climate', 'environment', 'ecology', 'conservation']));

        // 4. 上沉的条件垂类词过滤
        $this->assertSame(['kitchen', 'cabinet'], StockImageMatcher::filterConditionalDomainTokens(['kitchen', 'dining', 'treatment', 'cabinet'], 'remodeling'));
        $this->assertSame(['kitchen', 'treatment'], StockImageMatcher::filterConditionalDomainTokens(['kitchen', 'dining', 'treatment'], 'health'));
    }

    public function test_v263_atomic_guards_guard_domain_tokens_and_second_batch_ambiguous_words(): void
    {
        // 1. guardDomainTokens 隔离栏目描述泛词（living space / auto insurance / credit history 不再击穿守卫）
        $remodelingGuard = StockImageMatcher::guardDomainTokens('remodeling', 'Home Remodeling');
        $this->assertNotContains('space', $remodelingGuard);
        $this->assertTrue(StockImageMatcher::violatesCrossDomainGuard('motorcycle, motorbike, garage', $remodelingGuard));
        $this->assertFalse(StockImageMatcher::violatesCrossDomainGuard('faucet, showerhead, bathroom, vanity', $remodelingGuard));

        $financeGuard = StockImageMatcher::guardDomainTokens('finance', 'Personal Finance & Markets');
        $this->assertNotContains('auto', $financeGuard);
        $this->assertNotContains('history', $financeGuard);
        $this->assertTrue(StockImageMatcher::violatesCrossDomainGuard('cockpit, helicopter, pilot, russian', $financeGuard));
        $this->assertTrue(StockImageMatcher::violatesCrossDomainGuard('floppy-disk, computer-file, data', $financeGuard));

        // 2. 原子守卫组精准拦截（含 Round 2 实测漏网：jet-engine/power-plant/honey/remote-control/suitcase/dartboard/frog/ferrari）
        $this->assertTrue(StockImageMatcher::violatesCrossDomainGuard('jet-engine, turbofan, turbine', ['ai', 'software']));
        $this->assertTrue(StockImageMatcher::violatesCrossDomainGuard('power-plant, cooling-tower, nuclear-power', ['ai', 'software']));
        $this->assertFalse(StockImageMatcher::violatesCrossDomainGuard('power-plant, cooling-tower, nuclear-power', ['climate', 'energy']));

        $this->assertTrue(StockImageMatcher::violatesCrossDomainGuard('honey, honeycomb, beeswax', ['auto', 'automotive']));
        $this->assertFalse(StockImageMatcher::violatesCrossDomainGuard('honey, honeycomb, beeswax', ['food', 'cooking']));

        $this->assertTrue(StockImageMatcher::violatesCrossDomainGuard('remote-control, tv-remote', ['realestate', 'housing']));
        $this->assertTrue(StockImageMatcher::violatesCrossDomainGuard('suitcase, luggage, leather', ['gadgets', 'hardware']));
        $this->assertFalse(StockImageMatcher::violatesCrossDomainGuard('suitcase, luggage, travel', ['travel', 'tourism']));

        $this->assertTrue(StockImageMatcher::violatesCrossDomainGuard('dartboard, darts, target', ['personalfinance', 'finance']));
        $this->assertTrue(StockImageMatcher::violatesCrossDomainGuard('tree-frog, frog, amphibian', ['architecture', 'exterior']));
        $this->assertTrue(StockImageMatcher::violatesCrossDomainGuard('ferrari, sports-car, automobile', ['gardening', 'garden']));

        // 3. EXCLUDE_SUBJECT 与第二批单字多义词过滤
        foreach (['greeting-card', 'kermit', 'covid-19', 'face-mask', 'christmas-motif', 'take-down-my-photo'] as $bad) {
            $this->assertTrue(StockImageMatcher::isExcludedSubject($bad), "Expected EXCLUDE_SUBJECT for {$bad}");
        }

        $tokens = StockImageMatcher::tokenizeRelevantWords('Remote Plant Panel Core Model Score Target Control Leak Pad Smoking Window Independence Round Storage');
        $this->assertSame([], $tokens);

        // 复合短语依然优先匹配
        $this->assertTrue(StockImageMatcher::matchesDomainPhrases(
            'data storage, server rack, datacenter',
            'https://pixabay.com/photos/server-rack-123/',
            ['data storage'],
            [],
            'itpro'
        ));
    }
}
