<?php

namespace Inova\NovaRewrite\Tests\Pipeline;

use Illuminate\Support\Carbon;
use Inova\NovaRewrite\Pipeline\DripScheduler;
use Inova\NovaRewrite\Support\ContentConfig;
use Inova\NovaRewrite\Tests\TestCase;

class DripSchedulerTest extends TestCase
{
    public function test_disabled_by_default_and_decoupled_from_ai_paused(): void
    {
        $cfg = app(ContentConfig::class);
        $drip = app(DripScheduler::class);
        $drip->reset();

        $inWindow = Carbon::create(2026, 12, 22, 10, 0, 0, 'UTC');
        $this->assertFalse($drip->due(0, 12, $inWindow));

        // 暂停自动写稿（零 AI 费）但开启库存缓释发布
        $cfg->set('paused', true);
        $cfg->set('drip.enabled', true);

        $this->assertSame('UTC', $drip->timezone());
        $this->assertTrue($drip->due(0, 12, $inWindow));
        $this->assertFalse($drip->due(12, 12, $inWindow));
    }

    public function test_respects_window_and_schedules_random_next_release(): void
    {
        $cfg = app(ContentConfig::class);
        $cfg->set('drip.enabled', true);
        $cfg->set('drip.window_start', 8);
        $cfg->set('drip.window_end', 22);

        $drip = app(DripScheduler::class);
        $drip->reset();

        $beforeWindow = Carbon::create(2026, 12, 22, 6, 30, 0, 'UTC');
        $this->assertFalse($drip->due(0, 10, $beforeWindow));

        $now = Carbon::create(2026, 12, 22, 12, 0, 0, 'UTC');
        $nextAt = $drip->markReleased(1, 10, $now);

        $this->assertTrue($nextAt->greaterThan($now->copy()->addMinutes(4)));
        $this->assertFalse($drip->due(1, 10, $now->copy()->addMinute()));
        $this->assertTrue($drip->due(1, 10, $nextAt));
    }

    public function test_effective_daily_limit_takes_minimum_with_site_limit(): void
    {
        $cfg = app(ContentConfig::class);
        $cfg->set('drip.daily_limit', 12, 'integer');

        $drip = app(DripScheduler::class);
        $this->assertSame(12, $drip->effectiveDailyLimit(null));
        $this->assertSame(8, $drip->effectiveDailyLimit(8));
        $this->assertSame(12, $drip->effectiveDailyLimit(18));
        $this->assertSame(0, $drip->effectiveDailyLimit(0));
    }
}
