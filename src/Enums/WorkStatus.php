<?php

namespace Inova\NovaRewrite\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * 标准采编/改写工作单元状态（6 态，用于 rewrite_tasks / events / explainer_ideas 等上游任务表）：
 * - 重复、过期、超栏目、单源上限等主动放弃原因统一落 Skipped 并记录到 note / skip_reason，不再拆独立状态；
 * - 所有过程态与门禁拒稿留在任务表，严禁写入文章表 articles.status。
 */
enum WorkStatus: string implements HasColor, HasLabel
{
    case Pending = 'pending';
    case Queued = 'queued';
    case Done = 'done';
    case Rejected = 'rejected';
    case Failed = 'failed';
    case Skipped = 'skipped';

    public function getLabel(): string
    {
        return match ($this) {
            self::Pending => '待写',
            self::Queued => '排队中',
            self::Done => '已成稿',
            self::Rejected => '门禁拒稿',
            self::Failed => '写稿失败',
            self::Skipped => '已跳过',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Pending => 'gray',
            self::Queued => 'info',
            self::Done => 'success',
            self::Rejected, self::Failed => 'danger',
            self::Skipped => 'warning',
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
     * 是否已进入终态（不再等待派发或执行）。
     */
    public function isTerminal(): bool
    {
        return ! in_array($this, [self::Pending, self::Queued], true);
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
