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
