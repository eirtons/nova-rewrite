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
}
