<?php

namespace Inova\NovaRewrite\Support;

final class WriteSchedule
{
    /** 同站点固定时隙，容器内路径相同时由项目与站点地址区分。 */
    public static function slot(int $period): int
    {
        return crc32(config('nova-rewrite.project').':'.config('app.url').':'.base_path()) % $period;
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
