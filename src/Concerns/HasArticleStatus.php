<?php

namespace Inova\NovaRewrite\Concerns;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Inova\NovaRewrite\Enums\ArticleStatus;

/**
 * 轻量文章状态契约 Trait（供宿主自定义 Article Model 引入）：
 * - 自动将 status cast 为 ArticleStatus（3 态）、published_at cast 为 datetime；
 * - 统一 scopePublished / isLive 口径，并与 nova-admin 的 RecordsGoneOnDelete 天然联动；
 * - 宿主可按需覆写 articleStatusColumn() / articlePublishedAtColumn() 兼容历史列名（如 publish_time）；
 * - 流水线口径：已下线（Archived，含 301/410 退场）稿件防重采应靠上游 WorkStatus / SourceQuota 拦截，
 *   但必须排除出 PublishGate 近期句式样本、OriginalityGate 自重合语料及站内互链白名单。
 */
trait HasArticleStatus
{
    public function initializeHasArticleStatus(): void
    {
        $this->mergeCasts([
            $this->articleStatusColumn() => ArticleStatus::class,
            $this->articlePublishedAtColumn() => 'datetime',
        ]);
    }

    public function articleStatusColumn(): string
    {
        return 'status';
    }

    public function articlePublishedAtColumn(): string
    {
        return 'published_at';
    }

    /**
     * 前台公开可见查询基线：status = published 且已到发布时间。
     * 垂类若有额外可见条件（如配图审核），请在站点自定义 scopeVisible() 中叠加 ->published()。
     */
    public function scopePublished(Builder $query, ?DateTimeInterface $at = null): Builder
    {
        $statusColumn = $this->qualifyColumn($this->articleStatusColumn());
        $publishedAtColumn = $this->qualifyColumn($this->articlePublishedAtColumn());
        $now = $at ?? Carbon::now();

        return $query
            ->where($statusColumn, ArticleStatus::Published->value)
            ->whereNotNull($publishedAtColumn)
            ->where($publishedAtColumn, '<=', $now);
    }

    public function scopeDraft(Builder $query): Builder
    {
        return $query->where($this->qualifyColumn($this->articleStatusColumn()), ArticleStatus::Draft->value);
    }

    public function scopeArchived(Builder $query): Builder
    {
        return $query->where($this->qualifyColumn($this->articleStatusColumn()), ArticleStatus::Archived->value);
    }

    public function articleStatus(): ?ArticleStatus
    {
        $value = $this->getAttribute($this->articleStatusColumn());

        if ($value instanceof ArticleStatus) {
            return $value;
        }

        return is_string($value) ? ArticleStatus::tryFrom($value) : null;
    }

    public function isPublished(?DateTimeInterface $at = null): bool
    {
        if ($this->articleStatus() !== ArticleStatus::Published) {
            return false;
        }

        $publishedAt = $this->getAttribute($this->articlePublishedAtColumn());
        if (! $publishedAt instanceof DateTimeInterface) {
            return false;
        }

        return Carbon::instance($publishedAt)->lte($at ?? Carbon::now());
    }

    /**
     * 与 nova-admin 的 RecordsGoneOnDelete 联动：仅已真正公开上线的文章删稿时自动补 410。
     */
    public function isLive(?DateTimeInterface $at = null): bool
    {
        return $this->isPublished($at);
    }

    public function isDraft(): bool
    {
        return $this->articleStatus() === ArticleStatus::Draft;
    }

    public function isArchived(): bool
    {
        return $this->articleStatus() === ArticleStatus::Archived;
    }

    /**
     * 设为公开态（仅修改模型属性，由调用方负责 save()）：
     * - 未传 $at 时保留已有历史首发时间，为空才填当前时间。
     */
    public function markAsPublished(?DateTimeInterface $at = null): static
    {
        $this->setAttribute($this->articleStatusColumn(), ArticleStatus::Published);

        $publishedAtColumn = $this->articlePublishedAtColumn();
        if ($at !== null) {
            $this->setAttribute($publishedAtColumn, $at);
        } elseif ($this->getAttribute($publishedAtColumn) === null) {
            $this->setAttribute($publishedAtColumn, Carbon::now());
        }

        return $this;
    }

    /**
     * 设为草稿态（仅修改模型属性，不改动发布时间）。
     */
    public function markAsDraft(): static
    {
        $this->setAttribute($this->articleStatusColumn(), ArticleStatus::Draft);

        return $this;
    }

    /**
     * 设为已下线态（仅修改模型属性，严禁改动历史发布时间）。
     */
    public function markAsArchived(): static
    {
        $this->setAttribute($this->articleStatusColumn(), ArticleStatus::Archived);

        return $this;
    }
}
