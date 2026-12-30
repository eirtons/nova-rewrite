<?php

namespace Inova\NovaRewrite\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * 标准文章成品状态（3 态，纯内容可见性）：
 * - 门禁拒稿留在上游采编/改写任务表（WorkStatus::Rejected），不污染文章表；
 * - 301 / 410 URL 治理统一交由 inova/nova-admin 的 url_rules 表，下线文章统一置为 Archived。
 */
enum ArticleStatus: string implements HasColor, HasLabel
{
    case Draft = 'draft';
    case Published = 'published';
    case Archived = 'archived';

    public function getLabel(): string
    {
        return match ($this) {
            self::Draft => '草稿',
            self::Published => '已发布',
            self::Archived => '已下线',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Draft => 'gray',
            self::Published => 'success',
            self::Archived => 'danger',
        };
    }

    public function label(): string
    {
        return $this->getLabel();
    }

    public function color(): string
    {
        return $this->getColor();
    }

    /**
     * 仅判定状态是否为公开态（是否到点可见由宿主结合 published_at 判断）。
     */
    public function isLive(): bool
    {
        return $this === self::Published;
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }

    /**
     * 后台表单/筛选下拉项，支持按子集过滤并保持声明顺序。
     *
     * @param  array<int, self|string>|null  $only
     * @return array<string, string>
     */
    public static function options(?array $only = null): array
    {
        $allowed = null;
        if ($only !== null) {
            $allowed = [];
            foreach ($only as $item) {
                $allowed[$item instanceof self ? $item->value : $item] = true;
            }
        }

        $options = [];
        foreach (self::cases() as $case) {
            if ($allowed !== null && ! isset($allowed[$case->value])) {
                continue;
            }
            $options[$case->value] = $case->getLabel();
        }

        return $options;
    }
}
