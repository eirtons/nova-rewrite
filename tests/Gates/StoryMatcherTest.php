<?php

namespace Inova\NovaRewrite\Tests\Gates;

use Inova\NovaRewrite\Gates\StoryMatcher;
use Inova\NovaRewrite\Tests\TestCase;

class StoryMatcherTest extends TestCase
{
    public function test_tokens_splits_concatenated_words_and_preserves_mixed_case_surnames(): void
    {
        $tokens = StoryMatcher::tokens('Company extends streak, ending short stintDeRozan & L.A.Lakers Dončić');

        $this->assertContains('derozan', $tokens);
        $this->assertContains('lakers', $tokens);
        $this->assertContains('doncic', $tokens);
        $this->assertNotContains('stintderozan', $tokens);

        $preserves = StoryMatcher::tokens('LeBron and McCollum lead iPhone launch');
        $this->assertContains('lebron', $preserves);
        $this->assertContains('mccollum', $preserves);
        $this->assertContains('iphone', $preserves);
    }

    public function test_tokens_applies_synonyms_phrases_and_extra_stopwords(): void
    {
        $synonyms = ['boston' => 'celtics', 'cleveland' => 'cavaliers'];
        $phrases = ['golden state' => 'warriors'];
        $extraStopwords = ['league', 'matchup'];

        $a = StoryMatcher::tokens("Boston's 36-11 Run Turns Back Cleveland in League Matchup", $synonyms, $phrases, $extraStopwords);
        $b = StoryMatcher::tokens("Celtics' Defensive Edge Set the Terms for Golden State Visit", $synonyms, $phrases, $extraStopwords);

        $this->assertContains('celtics', $a);
        $this->assertContains('cavaliers', $a);
        $this->assertContains('36', $a);
        $this->assertNotContains('league', $a);
        $this->assertNotContains('matchup', $a);
        $this->assertContains('warriors', $b);
    }

    public function test_similarity_returns_shared_count_jaccard_and_common_tokens(): void
    {
        $synonyms = ['boston' => 'celtics', 'cleveland' => 'cavaliers'];
        $a = StoryMatcher::tokens("Boston's 36-11 Run Turns Back Cleveland", $synonyms);
        $b = StoryMatcher::tokens("Celtics' Defensive Edge Set the Terms for Cleveland's Visit", $synonyms);

        $res = StoryMatcher::similarity($a, $b, 2, 0.14);
        $this->assertTrue($res['matched']);
        $this->assertSame(2, $res['shared']);
        $this->assertSame(['celtics', 'cavaliers'], $res['common']);
        $this->assertGreaterThan(0.14, $res['jaccard']);

        $unrelated = StoryMatcher::tokens('Tesla Cuts Model Y Price in Europe');
        $miss = StoryMatcher::similarity($a, $unrelated);
        $this->assertFalse($miss['matched']);
        $this->assertSame(0, $miss['shared']);
    }

    public function test_domain_normalization_and_matching(): void
    {
        $this->assertSame('espn.com', StoryMatcher::normalizeDomain('https://www.espn.com/nba/story/_/id/123'));
        $this->assertSame('sports.yahoo.com', StoryMatcher::normalizeDomain('https://sports.yahoo.com/nba/article/1'));
        $this->assertNull(StoryMatcher::normalizeDomain(''));

        $domains = ['espn.com', 'yahoo.com', 'cbssports.com'];
        $this->assertTrue(StoryMatcher::matchesDomain('https://www.cbssports.com/nba/news/x', $domains));
        $this->assertTrue(StoryMatcher::matchesDomain('https://sports.yahoo.com/nba/rss.xml', $domains));
        $this->assertFalse(StoryMatcher::matchesDomain('https://hoopswire.com/feed/', $domains));
    }

    public function test_tokens_folds_thousand_separators_and_filters_generic_months_and_filler_words(): void
    {
        $a = StoryMatcher::tokens("New Jersey's \$1,700 Credit Could Fund Tutoring in December 2026");
        $b = StoryMatcher::tokens('$5,000 Retirement Withdrawals Range From 10 Feet and 20 Pounds in 2027 Edition');

        $this->assertContains('1700', $a);
        $this->assertNotContains('700', $a);
        $this->assertNotContains('december', $a);
        $this->assertNotContains('2026', $a);

        $this->assertContains('5000', $b);
        $this->assertNotContains('000', $b);
        foreach (['range', 'feet', 'pounds', '2027', 'edition'] as $stop) {
            $this->assertNotContains($stop, $b);
        }

        // 保留 SharePoint / PowerShell 等品牌驼峰完整词元，同时继续拆分 stintDeRozan 漏空格词
        $camels = StoryMatcher::tokens('SharePoint and PowerShell Updates After stintDeRozan');
        $this->assertContains('sharepoint', $camels);
        $this->assertContains('powershell', $camels);
        $this->assertContains('derozan', $camels);
    }

    public function test_is_same_event_catches_all_round1_true_collisions_and_eliminates_false_positives(): void
    {
        // 8 组 Round 1 真实同事件撞车必须全部精准命中
        $truePairs = [
            'C10' => [
                'AI Use Climbs as Developer Confidence Falls',
                '73% of AI Coding Assistant Users Work With Them Daily',
                [
                    'source_title_a' => 'Getting ready for 2026 results: A look back on Developer Survey findings',
                    'source_title_b' => 'The results of the 2026 Developer Survey are here!',
                ],
            ],
            'C29' => [
                "João Pedro's Hat-Trick Puts Chelsea's Ipswich Plans in Doubt",
                "Pedro's Hat-Trick Return Ends With Chelsea Knee Injury Concern",
                [],
            ],
            'C30' => [
                "Lacey Turner's Injury Removes Strictly's Top Scorer From the Final",
                "Lacey Turner's Exit Puts Strictly's Glitterball Race in Flux",
                [],
            ],
            'C41' => [
                "New Jersey's \$1,700 Credit Could Fund Tutoring and Student Services",
                '$1,700 Credit Could Direct New Jersey Donations Elsewhere',
                [],
            ],
            'C47' => [
                'Floating-Rate Loans Drive Most Weak Multifamily Coverage',
                'Floating-Rate Debt Drives $32.5 Billion in Weak Multifamily Coverage',
                [],
            ],
            'C58' => [
                'Can State Action Move Clean Energy Forward in 2027?',
                'Can 2027 Keep U.S. Clean Energy Growth Moving?',
                [],
            ],
            'C69' => [
                "When Does a Structured Note's 70% Barrier Put Principal at Risk?",
                'A 30% Barrier Can Still Leave a Structured Note With Large Losses',
                [],
            ],
            'C70' => [
                "A Child's 2026 Roth IRA Limit Follows Their Earned Income",
                "A Child's 2026 Roth IRA Gift Is Capped by Their Earnings",
                [],
            ],
        ];

        foreach ($truePairs as $cluster => [$a, $b, $opts]) {
            $res = StoryMatcher::isSameEvent($a, $b, $opts);
            $this->assertTrue($res['same_event'], "{$cluster} should match: ".json_encode($res));
        }

        // Round 1 典型误报反例（含 C02 千分位 000、C07 月报、C28 澳中 EV、C37 主题民宿、C45 印度赛道、C50/C51 高频虚词、C62 建筑榜单、C65/C66/C68 微软工具）必须全部归零
        $falsePairs = [
            'C02' => [
                'A $20,000 Giving Plan Can Miss $18,000 in Tax Benefits',
                'A $17,000 Shortfall Shows What an Airbnb Sale Can Miss',
                [],
            ],
            'C04' => [
                '29 Push Present Ideas That Fit Your Budget and Your Life',
                'Could Investing £50 a Month Fit Your Budget?',
                [],
            ],
            'C06' => [
                'How Eight Annunciation Paintings Recast a Familiar Encounter',
                "Botticelli's Nativity Turns Florence's Turmoil Into an Apocalypse",
                [
                    'source_url_a' => 'https://eclecticlight.co/2026/12/24/christmas-paintings-the-annunciation/',
                    'source_url_b' => 'https://eclecticlight.co/2026/12/25/christmas-paintings-the-nativity/',
                ],
            ],
            'C07' => [
                'Can Svelte Components Move Beyond the Browser?',
                "Can Swift's New APIs Cut Server Tasks and Build Dependencies?",
                [
                    'source_title_a' => "What's new in Svelte: December and November 2026",
                    'source_title_b' => "What's new in Swift: December 2026 Edition",
                    'source_url_a' => 'https://svelte.dev/blog/whats-new-in-svelte-december-2026/',
                    'source_url_b' => 'https://www.swift.org/blog/whats-new-in-swift-december-2026/',
                ],
            ],
            'C16' => [
                'Projector Coverage Runs From 323 to 5,069 Square Feet',
                'Marble Sealer Coverage Ranges From 50 to 1,600 Square Feet',
                [],
            ],
            'C19' => [
                'Blue Florals and a White Iron Bed Give This Bedroom Its Charm',
                "Can Classic Patterns Make a Child's Room Last Longer?",
                [
                    'source_title_a' => "The Nancy Meyers Project: A Girl's Bedroom Full of Charm",
                    'source_title_b' => "The Nancy Meyers Project: A Timeless Boy's Bedroom",
                ],
            ],
            'C22' => [
                "Can a Home's Surprises Become the Details You Love Most?",
                'Can Christmas Decor Work With the Colors You Already Love?',
                [],
            ],
            'C28' => [
                "Plug-Ins Take Nearly 35% of Australia's November Car Sales",
                "Plug-Ins Reach 73% of China's November Car Sales",
                [],
            ],
            'C36' => [
                'Curry-Roasted Cauliflower and Black Rice Salad Takes 45 Minutes',
                'Red Lentil Curry Builds a Creamy Sauce in 45 Minutes',
                [],
            ],
            'C37' => [
                'Which Themed Airbnb Fits Your U.S. Trip? 10 Stays to Compare',
                'Which Hobbit House Fits Your Trip? 10 Stays Across the U.S.',
                [],
            ],
            'C44' => [
                'Does Your Dog Need Colostrum Alone or a Broader Chew?',
                'What to Check Before Giving Your Dog a Calming Chew',
                ['domain_tokens' => ['pets', 'dog']],
            ],
            'C45' => [
                "India's Deeptech Startups Face a Customer Test in 2027",
                "India's Ecommerce Brands Face a Repeat-Buyer Test in 2027",
                [],
            ],
            'C50' => [
                '9 Jeans Styles for Busy Days and Family Plans',
                '65 Slow Cooker Meals for Busy Family Days',
                [],
            ],
            'C51' => [
                '35 Black History Activities Families Can Explore Together',
                'What Can Families Do Together During Winter Break?',
                [],
            ],
            'C59' => [
                'Wordle 2018 Answer: SLEET Rewards a Double E Check',
                'Can IMPLY Fit the Clues in Wordle 2019?',
                [],
            ],
            'C62' => [
                '10 Skyscrapers Give Cities Distinctive New Silhouettes in 2026',
                '10 UK Projects Rework Theatres, Workshops and Civic Buildings',
                [],
            ],
            'C65' => [
                'SharePoint Reindexing Can Stall Other Search Updates for Weeks',
                'SharePoint Guest and Device Controls Carry Delays and Exceptions',
                [],
            ],
            'C66' => [
                'Should PowerShell Output Go in a Variable or Down the Pipeline?',
                'Windows PowerShell 5.1 Can Garble UTF-8 Files Without an Encoding Flag',
                [],
            ],
            'C68' => [
                'Power Automate Returns 201 for Repeat SharePoint Group Adds',
                "Power Automate's 100-Item Default Can Leave SharePoint Rows Behind",
                [],
            ],
        ];

        foreach ($falsePairs as $cluster => [$a, $b, $opts]) {
            $res = StoryMatcher::isSameEvent($a, $b, $opts);
            $this->assertFalse($res['same_event'], "{$cluster} should NOT match: ".json_encode($res));
        }

        // eventFingerprint 对词序调整稳定且不依赖千分位格式
        $fpA = StoryMatcher::eventFingerprint("New Jersey's \$1,700 Credit");
        $fpB = StoryMatcher::eventFingerprint('1700 Credit in New Jersey');
        $fpC = StoryMatcher::eventFingerprint('Tesla Cuts Model Y Prices');
        $this->assertNotSame('', $fpA);
        $this->assertSame(16, strlen($fpA));
        $this->assertSame($fpA, $fpB);
        $this->assertNotSame($fpA, $fpC);
    }

    public function test_v263_series_installment_conflict_and_round2_edge_cases(): void
    {
        // 1. 连载分卷序号互斥负门控：Chapter 4 vs 5、Part 1 vs 2、Part 3 vs 4 必须不判同事件
        $c46 = StoryMatcher::isSameEvent(
            'Dr. Acula Walkthrough: Exploring the Mansion',
            'Dr. Acula Walkthrough: Escaping the Attic',
            [
                'source_title_a' => 'Dr. Acula Chapter 4 Walkthrough',
                'source_title_b' => 'Dr. Acula Chapter 5 Walkthrough',
                'source_url_a' => 'https://example.com/dr-acula-chapter-4-walkthrough',
                'source_url_b' => 'https://example.com/dr-acula-chapter-5-walkthrough',
            ]
        );
        $this->assertFalse($c46['same_event']);
        $this->assertSame('series_index_conflict', $c46['reason']);

        $c39 = StoryMatcher::isSameEvent(
            'Marelux Underwater Photo Book Review',
            'Marelux Underwater Photo Book Follow-Up',
            [
                'source_title_a' => 'Marelux Photo Book Part 1',
                'source_title_b' => 'Marelux Photo Book Part 2',
            ]
        );
        $this->assertFalse($c39['same_event']);
        $this->assertSame('series_index_conflict', $c39['reason']);

        // 2. Round 2 漏检堵死：C20 双专名锚点、C44 相近金额 15% 内、C36 短源题
        $c20 = StoryMatcher::isSameEvent(
            "Humbert Targets the Top 10 With Rusedski's Serve-and-Volley Plan",
            'Humbert Overhauls Return Game Before January Swing',
            [
                'source_title_a' => 'Ugo Humbert hires Greg Rusedski for top 10 push',
                'source_title_b' => 'Ugo Humbert explains Greg Rusedski coaching linkup',
            ]
        );
        $this->assertTrue($c20['same_event']);

        $c44 = StoryMatcher::isSameEvent(
            'Texas Nuclear Fund Opens $350 Million for Reactor Bids',
            'Texas Nuclear Fund Awards $345 Million for Reactor Sites',
            []
        );
        $this->assertTrue($c44['same_event']);

        $c36 = StoryMatcher::isSameEvent(
            'Why Female Dogs Hump Toys and Guests',
            'Why Dogs Hump During Play',
            [
                'source_title_a' => 'Why Female Dogs Hump',
                'source_title_b' => 'Why Dogs Hump',
            ]
        );
        $this->assertTrue($c36['same_event']);

        // 3. Round 2 误报归零：shape / activities / building / game
        $shapeFp = StoryMatcher::isSameEvent(
            'Five Storage Ideas Shape a Small Mudroom',
            'Warm Wood Finishes Shape a Modern Kitchen',
            []
        );
        $this->assertFalse($shapeFp['same_event']);

        $stemFp = StoryMatcher::isSameEvent(
            'Spring STEM Activities for Elementary Science',
            'Fall STEM Activities for Middle School',
            []
        );
        $this->assertFalse($stemFp['same_event']);
    }

    public function test_v264_cross_product_model_conflict_and_comparative_stopwords(): void
    {
        // 1. 跨产品型号/代际严禁因共享比较级 (faster/longer) 或品牌词误判同事件
        $pixelR3 = StoryMatcher::isSameEvent(
            'Pixel Watch 6 Needs Longer Battery Life and Better GPS',
            'Pixel 11a Leak Points to Longer Battery Life and Tensor G6',
            []
        );
        $this->assertFalse($pixelR3['same_event']);

        $pixel = StoryMatcher::isSameEvent(
            'Google Pixel Watch 6 Could Bring Faster Charging and Longer Battery',
            'Pixel 11a Leaks Hint at Faster Charging and Longer Battery Life',
            []
        );
        $this->assertFalse($pixel['same_event']);

        $galaxy = StoryMatcher::isSameEvent(
            'Samsung Galaxy S25 Adds Faster Chip and Brighter Screen',
            'Samsung Galaxy S24 Gets Brighter Screen and Longer Support',
            []
        );
        $this->assertFalse($galaxy['same_event']);

        $macbook = StoryMatcher::isSameEvent(
            'Apple MacBook Pro M4 Delivers Faster Export Speeds',
            'Apple MacBook Pro M3 Offers Longer Battery Life',
            []
        );
        $this->assertFalse($macbook['same_event']);

        // 2. 同数值真实撞车样本不得被误杀
        $dolphins = StoryMatcher::isSameEvent(
            'Dolphins Convert 98% of Red-Zone Drives in December',
            'How Dolphins Converted 98% of Red-Zone Drives',
            []
        );
        $this->assertTrue($dolphins['same_event']);

        $fbar = StoryMatcher::isSameEvent(
            'Foreign Bank Account Over $10,000 Faces IRS Filing Rule',
            'IRS Reminds Taxpayers About $10,000 Foreign Account Filing Rule',
            []
        );
        $this->assertTrue($fbar['same_event']);
    }

    public function test_v265_source_title_overlap_catches_c15_same_outlet_reshoring_duplicate(): void
    {
        $c15 = StoryMatcher::isSameEvent(
            'SunWize Targets 2–4 MW of U.S. Solar Module Production',
            'Domestic Module Assembly Could Support Remote Solar Systems',
            [
                'source_title_a' => 'SunWize reshores rugged small-format solar modules for off-grid industrial applications',
                'source_title_b' => 'US solar manufacturer reshores specialty modules for off-grid use',
            ]
        );
        $this->assertTrue($c15['same_event']);
        $this->assertSame('source_title_match', $c15['reason']);
    }

    public function test_v281_strict_model_version_conflicts_quantity_tolerance_roman_numeral_one_and_source_title_guard(): void
    {
        // 1. 裸型号/版本号冲突严禁套 15% 容差，且不得被 jaccard >= 0.50 豁免
        $modelConflicts = [
            'iPhone 16 vs 15' => [
                'iPhone 16 Pro Camera Battery Performance Breakdown',
                'iPhone 15 Pro Camera Battery Performance Breakdown',
                [],
            ],
            'iPhone 16 Pro vs 15 Pro short' => [
                'Apple iPhone 16 Pro Thermal Throttling Benchmark Results',
                'Apple 15 Pro Thermal Throttling Benchmark Results',
                [],
            ],
            'Pixel 9a vs Pixel 9' => [
                'Google Pixel 9a Camera Battery Life Verdict',
                'Google Pixel 9 Camera Battery Life Verdict',
                [],
            ],
            'Windows 10 vs 11' => [
                'Windows 10 Security Patch Breaks Network Printer Spooler',
                'Windows 11 Security Patch Breaks Network Printer Spooler',
                [],
            ],
            'RTX 4070 vs 4080' => [
                'Nvidia RTX 4070 Drops Retail Street Price Across Stores',
                'Nvidia RTX 4080 Drops Retail Street Price Across Stores',
                [],
            ],
            'RTX 4070 vs 4080 with shared discount' => [
                'Nvidia RTX 4070 Drops $50 Across Retail Stores',
                'Nvidia RTX 4080 Drops $50 Across Retail Stores',
                [],
            ],
            'source_title_match model conflict (low title overlap)' => [
                'Midrange Graphics Card Cooling Curves Under Load',
                'Flagship Desktop GPU Acoustic Measurements in Compact Cases',
                [
                    'source_title_a' => 'Nvidia RTX 4070 Super thermal cooling benchmark results',
                    'source_title_b' => 'Nvidia RTX 4080 Super thermal cooling benchmark results',
                ],
            ],
            'source_title model conflict blocks high title overlap' => [
                'Midrange Graphics Card Thermal Benchmark Breakdown',
                'Flagship Graphics Card Thermal Benchmark Breakdown',
                [
                    'source_title_a' => 'Nvidia RTX 4070 Super thermal cooling benchmark results',
                    'source_title_b' => 'Nvidia RTX 4080 Super thermal cooling benchmark results',
                ],
            ],
            'title model conflict blocks source_title_match' => [
                'iPhone 16 Pro Overnight Standby Drain Results',
                'iPhone 15 Pro Overnight Standby Drain Results',
                [
                    'source_title_a' => 'Apple flagship smartphone overnight standby drain test',
                    'source_title_b' => 'Apple flagship smartphone overnight standby drain test',
                ],
            ],
        ];
        foreach ($modelConflicts as $label => [$a, $b, $opts]) {
            $res = StoryMatcher::isSameEvent($a, $b, $opts);
            $this->assertFalse($res['same_event'], "{$label} should NOT match: ".json_encode($res));
        }

        // 2. 同量纲金额/比例/量级在 15% 容差内正常匹配，跨量纲或超误差拒绝
        $compatibleQuantities = [
            '$350M vs $345M' => [
                'Texas Nuclear Fund Opens $350M for Reactor Bids',
                'Texas Nuclear Fund Awards $345M for Reactor Sites',
            ],
            '350m vs 345m' => [
                'Coastal Suspension Bridge Span Reaches 350m Across Harbor Channel',
                'Coastal Suspension Bridge Span Measures 345m Across Harbor Channel',
            ],
            '$1.2B vs $1.25B' => [
                'Regional Grid Operator Raises $1.2B for Transmission Substations',
                'Regional Grid Operator Secures $1.25B for Transmission Substations',
            ],
        ];
        foreach ($compatibleQuantities as $label => [$a, $b]) {
            $res = StoryMatcher::isSameEvent($a, $b);
            $this->assertTrue($res['same_event'], "{$label} should match: ".json_encode($res));
        }

        // 不同量纲（$350M vs $345K、$350M vs €345M）不套 15% 容差
        $diffScale = StoryMatcher::isSameEvent(
            'Harbor Freight Terminal Requests $350M Upgrade Grant',
            'Harbor Freight Terminal Requests $345K Maintenance Grant'
        );
        $this->assertFalse($diffScale['same_event']);

        $diffCurrency = StoryMatcher::isSameEvent(
            'Continental Rail Corridor Approves $350M Station Upgrade',
            'Continental Rail Corridor Approves €345M Station Upgrade'
        );
        $this->assertFalse($diffCurrency['same_event']);

        // 3. 罗马数字 I 补齐（Part I vs Part II / Phase I vs Phase II），同时不误杀代词 I
        $partRoman = StoryMatcher::isSameEvent(
            'Municipal Grid Modernization Chronicle: Part I',
            'Municipal Grid Modernization Chronicle: Part II'
        );
        $this->assertFalse($partRoman['same_event']);
        $this->assertSame('series_index_conflict', $partRoman['reason']);

        $phaseRoman = StoryMatcher::isSameEvent(
            'Substation Battery Rollout Enters Phase I',
            'Substation Battery Rollout Enters Phase II'
        );
        $this->assertFalse($phaseRoman['same_event']);
        $this->assertSame('series_index_conflict', $phaseRoman['reason']);

        // 正常英文代词 "part I liked" 不触发 series_index_conflict
        $pronounI = StoryMatcher::isSameEvent(
            'The part I liked about Rivian suspension tuning',
            'The part I liked about Rivian suspension tuning'
        );
        $this->assertTrue($pronounI['same_event']);
        $this->assertNotSame('series_index_conflict', $pronounI['reason']);
    }

    public function test_v282_cross_dimension_quantities_do_not_false_conflict_and_single_digit_m_stays_model(): void
    {
        // 跨量纲（$350M vs 350 million、$2,000 vs 5%、300 miles vs 480 km）不判硬冲突
        $crossDimPairs = [
            '$350M vs 350 million' => [
                'Texas Nuclear Fund Opens $350M for Reactor Bids',
                'Texas Nuclear Fund Awards 350 million for Reactor Bids',
            ],
            '$2,000 vs 5%' => [
                'Rivian Cuts R1S Price by $2,000 for Spring Buyers',
                'Rivian Cuts R1S Price by 5% for Spring Buyers',
            ],
            '300 miles vs 480 km' => [
                'Volvo EX60 Prototype Reaches 300 miles in Winter Highway Test',
                'Volvo EX60 Prototype Reaches 480 km in Winter Highway Test',
            ],
        ];
        foreach ($crossDimPairs as $label => [$a, $b]) {
            $res = StoryMatcher::isSameEvent($a, $b);
            $this->assertTrue($res['same_event'], "{$label} should match: ".json_encode($res));
        }

        // 单字后缀 3M vs 4M 保留为型号/公司词，不走 scale 容差误判同事件
        $threeMvsFourM = StoryMatcher::isSameEvent(
            'Industrial Tape Recall Hits 3M Adhesive Batch in Ohio',
            'Industrial Tape Recall Hits 4M Adhesive Batch in Ohio'
        );
        $this->assertFalse($threeMvsFourM['same_event']);
    }
}
