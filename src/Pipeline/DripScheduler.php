<?php

namespace Inova\NovaRewrite\Pipeline;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Inova\NovaRewrite\Support\ContentConfig;

/**
 * 库存缓释发布调度器（纯算法 + 缓存，零业务表依赖）：
 * - 仅受 drip.enabled 开关控制，与 AI 自动写稿暂停开关（paused）完全解耦；
 * - 按每日剩余工作窗口与剩余配额动态计算随机分钟间隔，避免整点/固定间隔机器节律。
 */
class DripScheduler
{
    public const NEXT_AT_KEY = 'nova_rewrite:drip:next_at';

    public function __construct(
        private readonly ?ContentConfig $config = null,
    ) {}

    public function enabled(): bool
    {
        return $this->config()->dripEnabled();
    }

    public function dailyLimit(): int
    {
        return max(0, (int) $this->config()->get('drip.daily_limit', 12));
    }

    /** 计算有效缓释日上限：传入站点每日最大文章数时，严格取两者较小值。 */
    public function effectiveDailyLimit(?int $siteDailyLimit = null): int
    {
        $dripLimit = $this->dailyLimit();

        return $siteDailyLimit === null
            ? $dripLimit
            : max(0, min($siteDailyLimit, $dripLimit));
    }

    public function windowStart(): int
    {
        return max(0, min(23, (int) $this->config()->get('drip.window_start', 8)));
    }

    public function windowEnd(): int
    {
        return max($this->windowStart() + 1, min(24, (int) $this->config()->get('drip.window_end', 22)));
    }

    public function timezone(): string
    {
        return (string) $this->config()->get('drip.timezone', 'America/New_York');
    }

    public function due(int $publishedToday, ?int $dailyLimit = null, ?CarbonInterface $now = null): bool
    {
        if (! $this->enabled()) {
            return false;
        }

        $limit = $dailyLimit ?? $this->dailyLimit();
        if ($limit <= 0 || $publishedToday >= $limit) {
            return false;
        }

        $current = $this->normalizeNow($now);
        if (! $this->inWindow($current)) {
            return false;
        }

        $nextAt = $this->nextReleaseAt();

        return $nextAt === null || $current->greaterThanOrEqualTo($nextAt);
    }

    /**
     * 在站点成功释放 1 篇草稿后调用，计算并缓存下一次随机放稿时刻。
     */
    public function markReleased(int $publishedToday, ?int $dailyLimit = null, ?CarbonInterface $now = null): CarbonInterface
    {
        $current = $this->normalizeNow($now);
        $limit = $dailyLimit ?? $this->dailyLimit();
        $remainingQuota = max(1, $limit - $publishedToday);

        $windowEnd = $current->copy()->startOfDay()->addHours($this->windowEnd());
        $remainingMinutes = max(10, (int) $current->diffInMinutes($windowEnd, false));

        // 以平均间隔为基准叠加 ±35% 随机抖动，最小间隔 5 分钟
        $baseInterval = max(5, (int) floor($remainingMinutes / $remainingQuota));
        $minGap = max(5, (int) floor($baseInterval * 0.65));
        $maxGap = max($minGap, (int) ceil($baseInterval * 1.35));
        $delayMinutes = random_int($minGap, $maxGap);

        $nextAt = $current->copy()->addMinutes($delayMinutes);
        Cache::put(self::NEXT_AT_KEY, $nextAt->toIso8601String(), now()->addDay());

        return $nextAt;
    }

    public function nextReleaseAt(): ?CarbonInterface
    {
        $raw = Cache::get(self::NEXT_AT_KEY);
        if (! is_string($raw) || $raw === '') {
            return null;
        }

        return Carbon::parse($raw);
    }

    public function reset(): void
    {
        Cache::forget(self::NEXT_AT_KEY);
    }

    private function inWindow(CarbonInterface $time): bool
    {
        $hour = (int) $time->format('G');

        return $hour >= $this->windowStart() && $hour < $this->windowEnd();
    }

    private function normalizeNow(?CarbonInterface $now): CarbonInterface
    {
        $tz = $this->timezone();

        return $now !== null ? Carbon::instance($now)->setTimezone($tz) : Carbon::now($tz);
    }

    private function config(): ContentConfig
    {
        return $this->config ?? app(ContentConfig::class);
    }
}
