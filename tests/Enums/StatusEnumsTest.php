<?php

namespace Inova\NovaRewrite\Tests\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;
use Inova\NovaRewrite\Enums\ArticleStatus;
use Inova\NovaRewrite\Enums\WorkStatus;
use PHPUnit\Framework\TestCase;

class StatusEnumsTest extends TestCase
{
    public function test_article_status_exposes_three_canonical_states_and_filament_contracts(): void
    {
        $this->assertSame(['draft', 'published', 'archived'], ArticleStatus::values());
        $this->assertSame([
            'draft' => '草稿',
            'published' => '已发布',
            'archived' => '已下线',
        ], ArticleStatus::options());

        $this->assertSame([
            'draft' => '草稿',
            'published' => '已发布',
        ], ArticleStatus::options([ArticleStatus::Published, 'draft']));

        foreach (ArticleStatus::cases() as $case) {
            $this->assertInstanceOf(HasLabel::class, $case);
            $this->assertInstanceOf(HasColor::class, $case);
            $this->assertSame($case->getLabel(), $case->label());
            $this->assertSame($case->getColor(), $case->color());
        }

        $this->assertFalse(ArticleStatus::Draft->isLive());
        $this->assertTrue(ArticleStatus::Published->isLive());
        $this->assertFalse(ArticleStatus::Archived->isLive());

        $this->assertSame('gray', ArticleStatus::Draft->getColor());
        $this->assertSame('success', ArticleStatus::Published->getColor());
        $this->assertSame('danger', ArticleStatus::Archived->getColor());
        $this->assertNull(ArticleStatus::tryFrom('gone'));
        $this->assertNull(ArticleStatus::tryFrom('rejected'));
    }

    public function test_work_status_exposes_six_states_terminal_flags_and_subset_options(): void
    {
        $this->assertSame([
            'pending',
            'queued',
            'done',
            'rejected',
            'failed',
            'skipped',
        ], WorkStatus::values());

        $this->assertCount(6, WorkStatus::options());
        $this->assertSame([
            'pending' => '待写',
            'done' => '已成稿',
            'skipped' => '已跳过',
        ], WorkStatus::options([
            WorkStatus::Done,
            WorkStatus::Pending,
            'skipped',
        ]));

        foreach (WorkStatus::cases() as $case) {
            $this->assertInstanceOf(HasLabel::class, $case);
            $this->assertInstanceOf(HasColor::class, $case);
            $this->assertSame($case->getLabel(), $case->label());
            $this->assertSame($case->getColor(), $case->color());
        }

        $this->assertFalse(WorkStatus::Pending->isTerminal());
        $this->assertFalse(WorkStatus::Queued->isTerminal());
        foreach ([
            WorkStatus::Done,
            WorkStatus::Rejected,
            WorkStatus::Failed,
            WorkStatus::Skipped,
        ] as $terminal) {
            $this->assertTrue($terminal->isTerminal(), "{$terminal->value} should be terminal");
        }

        $this->assertNull(WorkStatus::tryFrom('duplicate'));
        $this->assertNull(WorkStatus::tryFrom('expired'));
    }
}
