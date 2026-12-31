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
        $this->assertSame([2 => 3, 1 => 3], $plan['redirect_map']);
    }

    public function test_plan_prune_builds_redirect_map_to_strongest_kept_article(): void
    {
        // perSource=2 时同源保留前 2 篇，但被淘汰稿仍统一指向同组最强的保留稿（10）
        $multiPerSource = SourceQuota::planPrune([
            ['id' => 12, 'source_keys' => ['s1'], 'timestamp' => 100],
            ['id' => 11, 'source_keys' => ['s1'], 'timestamp' => 200],
            ['id' => 10, 'source_keys' => ['s1'], 'timestamp' => 300],
            ['id' => 13, 'source_keys' => [], 'timestamp' => 50],
        ], perSource: 2);

        $this->assertSame([10, 11, 13], $multiPerSource['keep']);
        $this->assertSame([12], $multiPerSource['prune']);
        $this->assertSame([12 => 10], $multiPerSource['redirect_map']);

        // 被淘汰稿命中多个已满来源时，不受 source_keys 顺序影响，确定性指向全局最强的保留稿（20）
        $multiKeyOverlap = SourceQuota::planPrune([
            ['id' => 20, 'source_keys' => ['s1', 's3'], 'timestamp' => 300],
            ['id' => 21, 'source_keys' => ['s2', 's4'], 'timestamp' => 200],
            ['id' => 22, 'source_keys' => ['s2', 's1'], 'timestamp' => 100],
        ], perSource: 1);

        $this->assertSame([20, 21], $multiKeyOverlap['keep']);
        $this->assertSame([22], $multiKeyOverlap['prune']);
        $this->assertSame([22 => 20], $multiKeyOverlap['redirect_map']);

        // 空输入返回空结构
        $this->assertSame(
            ['keep' => [], 'prune' => [], 'redirect_map' => []],
            SourceQuota::planPrune([]),
        );
    }
}
