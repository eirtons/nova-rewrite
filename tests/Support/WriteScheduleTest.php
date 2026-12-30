<?php

namespace Inova\NovaRewrite\Tests\Support;

use Inova\NovaRewrite\Support\WriteSchedule;
use Inova\NovaRewrite\Tests\TestCase;

class WriteScheduleTest extends TestCase
{
    public function test_stable_slot_and_worker_cadence(): void
    {
        config(['nova-rewrite.project' => 'demo', 'app.url' => 'https://a.example']);
        $slot = WriteSchedule::slot(30);
        $this->assertSame($slot, WriteSchedule::slot(30));
        $this->assertGreaterThanOrEqual(0, $slot);
        $this->assertLessThan(30, $slot);
        $this->assertSame('4,9,14,19,24,29,34,39,44,49,54,59 * * * *', WriteSchedule::workerCron(39));
    }

    public function test_batch_never_outlives_dispatch_lock(): void
    {
        $start = WriteSchedule::batchDelay(0);
        $this->assertSame($start + 5, WriteSchedule::batchDelay(1));
        $this->assertSame($start + 180, WriteSchedule::batchDelay(1000));
        $this->assertLessThan(600, WriteSchedule::batchDelay(1000));
    }

    public function test_staggered_window_spreads_start_hours_without_shrinking_narrow_windows(): void
    {
        config(['nova-rewrite.project' => 'newsflow']);
        $offsets = [];
        for ($i = 0; $i < 80; $i++) {
            config(['app.url' => "https://site-{$i}.example.com"]);
            $offset = WriteSchedule::windowHourOffset(6, 23);
            $offsets[$offset] = true;
            $this->assertGreaterThanOrEqual(0, $offset);
            $this->assertLessThan(7, $offset);
            $this->assertFalse(WriteSchedule::inStaggeredWindow(6, 23, 5));
            $this->assertTrue(WriteSchedule::inStaggeredWindow(6, 23, 12));
            $this->assertFalse(WriteSchedule::inStaggeredWindow(6, 23, 23));
        }
        $this->assertGreaterThanOrEqual(5, count($offsets));

        // 窄窗口不缩水，保持原始开闸时间
        $this->assertSame(0, WriteSchedule::windowHourOffset(8, 18));
        $this->assertTrue(WriteSchedule::inStaggeredWindow(8, 18, 8));
    }
}
