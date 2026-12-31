<?php

namespace Inova\NovaRewrite\Pipeline;

use Inova\NovaRewrite\Support\UrlNormalizer;

/**
 * 单源多文硬上限与确定性去重计算器（零业务表依赖）：
 * - 事前拦截（canUse / filterAvailable / record）：结合 UrlNormalizer 规范化 URL，强制限制同栏目与全站衍生篇数；
 * - 事后精简规划（planPrune）：按 [关联来源数 DESC, 时间戳 DESC, id DESC] 确定性输出 keep/prune ID 列表及 redirect_map 合并映射。
 */
class SourceQuota
{
    /** @var array<string, int> */
    private array $globalCounts = [];

    /** @var array<string, array<string, int>> */
    private array $sectionCounts = [];

    private int $maxPerSection;

    private int $maxGlobal;

    public function __construct(?int $maxPerSection = null, ?int $maxGlobal = null)
    {
        $cfg = (array) config('nova-rewrite.source_quota', []);
        $this->maxPerSection = max(1, $maxPerSection ?? (int) ($cfg['max_per_section'] ?? 1));
        $this->maxGlobal = max($this->maxPerSection, $maxGlobal ?? (int) ($cfg['max_global'] ?? 2));
    }

    /**
     * 载入既有选题/文章的引用记录，用于事前统计。
     *
     * 流水线口径：已下线（Archived）稿件的防重采靠上游 WorkStatus 或将对应历史来源纳入本方法拦截，
     * 但必须排除出 PublishGate 近期句式样本、OriginalityGate 自重合语料及站内互链白名单。
     *
     * @param  iterable<array{section: string|int, urls: list<string>}>  $existing
     */
    public function seed(iterable $existing): static
    {
        foreach ($existing as $row) {
            $this->record((string) ($row['section'] ?? ''), (array) ($row['urls'] ?? []));
        }

        return $this;
    }

    /** @param  list<string>  $urls */
    public function record(string|int $section, array $urls): void
    {
        $sec = (string) $section;
        $unique = [];
        foreach ($urls as $url) {
            $norm = UrlNormalizer::normalize((string) $url);
            if ($norm !== '') {
                $unique[$norm] = true;
            }
        }

        foreach (array_keys($unique) as $norm) {
            $this->globalCounts[$norm] = ($this->globalCounts[$norm] ?? 0) + 1;
            $this->sectionCounts[$sec][$norm] = ($this->sectionCounts[$sec][$norm] ?? 0) + 1;
        }
    }

    public function canUse(string|int $section, string $url): bool
    {
        $norm = UrlNormalizer::normalize($url);
        if ($norm === '') {
            return false;
        }

        $sec = (string) $section;

        return ($this->sectionCounts[$sec][$norm] ?? 0) < $this->maxPerSection
            && ($this->globalCounts[$norm] ?? 0) < $this->maxGlobal;
    }

    /**
     * 过滤掉已达同栏或全站衍生上限的候选 URL。
     *
     * @param  iterable<string>  $urls
     * @return list<string>
     */
    public function filterAvailable(string|int $section, iterable $urls): array
    {
        $out = [];
        foreach ($urls as $url) {
            if ($this->canUse($section, (string) $url)) {
                $out[] = (string) $url;
            }
        }

        return $out;
    }

    /**
     * 事后同源冗余文章精简规划（纯算法，数据库写入与退场由宿主在事务内完成）。
     * 保留优先级：关联来源数更多 > 发布时间更新 > id 更大。
     *
     * 退场指引：
     * - 已公开发布的同源冗余稿优先按 redirect_map（prune_id => keep_id）交由 nova-admin
     *   UrlGovernance 做 301 合并，避免直接删库丢失权重；
     * - 从未发布草稿仍可直接删除。
     *
     * @param  list<array{id: int, source_keys: list<string|int>, timestamp?: int}>  $articles
     * @return array{keep: list<int>, prune: list<int>, redirect_map: array<int, int>}
     */
    public static function planPrune(array $articles, int $perSource = 1): array
    {
        $perSource = max(1, $perSource);

        usort($articles, function (array $a, array $b): int {
            $cmpSources = count($b['source_keys'] ?? []) <=> count($a['source_keys'] ?? []);
            if ($cmpSources !== 0) {
                return $cmpSources;
            }
            $cmpTime = ($b['timestamp'] ?? 0) <=> ($a['timestamp'] ?? 0);
            if ($cmpTime !== 0) {
                return $cmpTime;
            }

            return ($b['id'] ?? 0) <=> ($a['id'] ?? 0);
        });

        $keptCounts = [];
        $primaryKeptBySource = [];
        $keptRank = [];
        $keep = [];
        $prune = [];
        $redirectMap = [];

        foreach ($articles as $rank => $article) {
            $id = (int) $article['id'];
            $keys = array_values(array_unique(array_map('strval', (array) ($article['source_keys'] ?? []))));
            if ($keys === []) {
                $keep[] = $id;
                $keptRank[$id] = $rank;

                continue;
            }

            $targetId = null;
            foreach ($keys as $key) {
                if (($keptCounts[$key] ?? 0) >= $perSource) {
                    $candidateId = $primaryKeptBySource[$key];
                    if ($targetId === null || $keptRank[$candidateId] < $keptRank[$targetId]) {
                        $targetId = $candidateId;
                    }
                }
            }

            if ($targetId !== null) {
                $prune[] = $id;
                $redirectMap[$id] = $targetId;

                continue;
            }

            $keep[] = $id;
            $keptRank[$id] = $rank;
            foreach ($keys as $key) {
                $keptCounts[$key] = ($keptCounts[$key] ?? 0) + 1;
                if (! isset($primaryKeptBySource[$key])) {
                    $primaryKeptBySource[$key] = $id;
                }
            }
        }

        return ['keep' => $keep, 'prune' => $prune, 'redirect_map' => $redirectMap];
    }
}
