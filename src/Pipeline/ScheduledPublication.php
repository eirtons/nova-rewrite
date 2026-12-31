<?php

namespace Inova\NovaRewrite\Pipeline;

use Illuminate\Database\Eloquent\Builder;
use Inova\NovaAdmin\Facades\UrlGovernance;

/** 存量定时稿到点后，定时扫描和延迟任务共用同一个上线标记。 */
final class ScheduledPublication
{
    /**
     * 适用于有 went_live_at 的内容模型。调用方仅在返回正数时刷新边缘缓存和 Sitemap。
     * 延迟任务应同时限定主键并传入投递时的时间戳，避免误处理已改期文章。
     */
    public static function claim(Builder $articles, ?int $expectedTimestamp = null): int
    {
        $now = now();
        $due = (clone $articles)->published($now)->whereNull('went_live_at');
        $key = $due->getModel()->getKeyName();

        $count = 0;

        // 先只读筛出候选主键，再锁定当批仍符合条件的记录，避免空扫描锁住整张文章表。
        (clone $due)->select($key)->chunkById(100, function ($candidates) use ($due, $now, $expectedTimestamp, &$count): void {
            $count += $due->getConnection()->transaction(function () use ($due, $candidates, $now, $expectedTimestamp): int {
                $rows = (clone $due)->whereKey($candidates->modelKeys())->lockForUpdate()->get();
                $ids = [];
                foreach ($rows as $article) {
                    if ($expectedTimestamp !== null
                        && $article->getAttribute($article->articlePublishedAtColumn())?->getTimestamp() !== $expectedTimestamp) {
                        continue;
                    }
                    if (! $article->isLive($now) || blank($path = $article->urlGovernancePath())) {
                        continue;
                    }

                    UrlGovernance::removeSourceRules($path);
                    $ids[] = $article->getKey();
                }

                return $ids === [] ? 0 : (clone $due)->whereKey($ids)->update(['went_live_at' => $now]);
            });
        }, $key);

        return $count;
    }
}
