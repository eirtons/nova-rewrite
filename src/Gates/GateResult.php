<?php

namespace Inova\NovaRewrite\Gates;

final class GateResult
{
    /**
     * @param  'pass'|'needs_revision'|'reject'  $status
     * @param  array<int, array{rule: string, severity: string, message: string, fix?: string}>  $issues
     * @param  array<string, mixed>  $metrics
     */
    public function __construct(
        public readonly string $status,
        public readonly array $issues = [],
        public readonly array $metrics = [],
    ) {}

    /** 修订时保留命中原句和连续短语，仅合并上下文完全相同的问题。 */
    public static function revisionIssues(array $issues): array
    {
        $items = array_map(static fn (array $issue): array => array_filter([
            'rule' => $issue['rule'] ?? $issue['type'] ?? null,
            'problem' => $issue['fix'] ?? $issue['detail'] ?? $issue['message'] ?? null,
            'detail' => isset($issue['fix']) && ($issue['detail'] ?? null) !== $issue['fix'] ? ($issue['detail'] ?? null) : null,
            'sentence' => $issue['sentence'] ?? null,
            'matched' => $issue['matched'] ?? null,
        ], static fn ($value) => $value !== null && $value !== ''), $issues);

        return array_values(array_unique($items, SORT_REGULAR));
    }

    public function passed(): bool
    {
        return $this->status === 'pass';
    }

    public function needsRevision(): bool
    {
        return $this->status === 'needs_revision';
    }

    public function rejected(): bool
    {
        return $this->status === 'reject';
    }
}
