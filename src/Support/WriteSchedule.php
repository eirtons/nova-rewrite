<?php

namespace Inova\NovaRewrite\Support;

final class WriteSchedule
{
    /** 同站点固定时隙，容器内路径相同时由项目与站点地址区分。 */
    public static function slot(int $period): int
    {
        $hash = (int) sprintf('%u', crc32(config('nova-rewrite.project').':'.config('app.url').':'.base_path()));

        return $hash % $period;
    }

    /**
     * 计算单站在 UTC 写稿窗口内的错峰起始小时偏移，避免多站同时在 window_start 整点开闸。
     * 至少保留 $minActiveHours 小时运行期；默认 [6, 23) 内分散到 0..6 小时（UTC 06..12 起跑，覆盖到 23）。
     */
    public static function windowHourOffset(int $start, int $end, int $minActiveHours = 11, int $maxSpreadHours = 7): int
    {
        $span = $end - $start;
        if ($span <= $minActiveHours) {
            return 0;
        }

        $spread = min($maxSpreadHours, $span - $minActiveHours + 1);

        return $spread > 1 ? self::slot($spread) : 0;
    }

    public static function inStaggeredWindow(int $start, int $end, int $utcHour, int $minActiveHours = 11, int $maxSpreadHours = 7): bool
    {
        $effectiveStart = $start + self::windowHourOffset($start, $end, $minActiveHours, $maxSpreadHours);

        return $utcHour >= $effectiveStart && $utcHour < $end;
    }

    public static function workerCron(int $writeMinute): string
    {
        return implode(',', range($writeMinute % 5, 59, 5)).' * * * *';
    }

    /** 单批最多错开 479 秒，留在十分钟投递锁内。 */
    public static function batchDelay(int $index): int
    {
        return self::slot(300) + min(180, 5 * $index);
    }
}
