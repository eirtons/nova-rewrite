<?php

namespace Inova\NovaRewrite\Tests\Pipeline;

use Inova\NovaRewrite\Pipeline\SourceQuota;
use Inova\NovaRewrite\Tests\TestCase;

class SourceQuotaTest extends TestCase
{
    public function test_defaults_to_one_per_section_and_two_global(): void
    {
        $quota = new SourceQuota();
        $quota->record('news', ['https://example.com/a?utm_source=rss']);

        // 同栏目已达默认上限 1 次，拒绝
        $this->assertFalse($quota->canUse('news', 'https://example.com/a/'));
        // 其他栏目仍可用 1 次（全站 1 < 2）
        $this->assertTrue($quota->canUse('guides', 'https://example.com/a/'));

        $quota->record('guides', ['https://example.com/a/']);
        // 全站已达默认上限 2 次，任何栏目都拒绝
        $this->assertFalse($quota->canUse('reviews', 'https://example.com/a/'));
    }

    public function test_enforces_section_and_global_limits_with_url_normalization(): void
    {
        $quota = new SourceQuota(maxPerSection: 2, maxGlobal: 3);
        $quota->seed([
            ['section' => 'news', 'urls' => ['https://Example.COM/a?utm_source=rss']],
            ['section' => 'news', 'urls' => ['https://example.com/a/']],
        ]);

        // 同栏目已达 2 次，拒绝
        $this->assertFalse($quota->canUse('news', 'https://example.com/a?fbclid=1'));
        // 其他栏目仍可用 1 次（全站 2 < 3）
        $this->assertTrue($quota->canUse('guides', 'https://example.com/a/'));

        $quota->record('guides', ['https://example.com/a/']);
        // 全站已达 3 次，任何栏目都拒绝
        $this->assertFalse($quota->canUse('reviews', 'https://example.com/a/'));
        $this->assertSame(['https://example.com/b/'], $quota->filterAvailable('reviews', [
            'https://example.com/a/',
            'https://example.com/b/',
        ]));
    }

    public function test_plan_prune_keeps_multi_source_and_newer_articles(): void
    {
        $plan = SourceQuota::planPrune([
            ['id' => 1, 'source_keys' => ['s1'], 'timestamp' => 100],
            ['id' => 2, 'source_keys' => ['s1'], 'timestamp' => 200],
            ['id' => 3, 'source_keys' => ['s1', 's2'], 'timestamp' => 50], // 多源优先保留
            ['id' => 4, 'source_keys' => ['s3'], 'timestamp' => 100],
        ], perSource: 1);

        $this->assertSame([3, 4], $plan['keep']);
        $this->assertSame([2, 1], $plan['prune']);
    }
}
