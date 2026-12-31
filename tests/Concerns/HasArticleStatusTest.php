<?php

namespace Inova\NovaRewrite\Tests\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Inova\NovaAdmin\Concerns\RecordsGoneOnDelete;
use Inova\NovaAdmin\Models\UrlRule;
use Inova\NovaRewrite\Concerns\HasArticleStatus;
use Inova\NovaRewrite\Enums\ArticleStatus;
use Inova\NovaRewrite\Pipeline\ScheduledPublication;
use Inova\NovaRewrite\Tests\TestCase;
use ValueError;

class HasArticleStatusTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('test_articles');
        Schema::create('test_articles', function (Blueprint $table) {
            $table->id();
            $table->string('slug')->unique();
            $table->string('status', 20)->default('draft');
            $table->timestamp('published_at')->nullable();
            $table->timestamp('went_live_at')->nullable();
            $table->timestamps();
        });

        Schema::dropIfExists('test_legacy_articles');
        Schema::create('test_legacy_articles', function (Blueprint $table) {
            $table->id();
            $table->string('slug')->unique();
            $table->string('status', 20)->default('draft');
            $table->timestamp('publish_time')->nullable();
            $table->timestamps();
        });

        Schema::dropIfExists('url_rules');
        Schema::create('url_rules', function (Blueprint $table) {
            $table->id();
            $table->string('source_path')->unique();
            $table->unsignedSmallInteger('status_code');
            $table->string('target_path')->nullable();
            $table->string('reason')->nullable();
            $table->timestamps();
        });
    }

    public function test_scheduled_publications_are_claimed_once_and_respect_reschedules_and_withdrawals(): void
    {
        $now = now()->startOfSecond();
        foreach (['due', 'future', 'draft', 'archived'] as $slug) {
            TestGovernedArticleModel::create([
                'status' => in_array($slug, ['draft', 'archived']) ? $slug : 'published',
                'slug' => $slug,
                'published_at' => $slug === 'future' ? $now->copy()->addHour() : $now,
            ]);
            UrlRule::create(['source_path' => '/articles/'.$slug, 'status_code' => 410]);
        }
        $due = TestGovernedArticleModel::whereSlug('due');
        $this->assertSame(0, ScheduledPublication::claim($due, $now->timestamp - 1));
        $this->assertDatabaseCount('url_rules', 4);
        $this->assertSame(1, ScheduledPublication::claim($due, $now->timestamp));
        $this->assertNotNull($due->first()->went_live_at);
        $this->assertDatabaseMissing('url_rules', ['source_path' => '/articles/due']);
        $this->assertSame(0, ScheduledPublication::claim(TestGovernedArticleModel::query()));
        $this->assertDatabaseCount('url_rules', 3);
    }

    public function test_casts_scopes_and_state_transitions(): void
    {
        $now = Carbon::parse('2026-12-30 10:00:00');
        Carbon::setTestNow($now);

        try {
            $live = TestArticleModel::create([
                'slug' => 'live-post',
                'status' => ArticleStatus::Published,
                'published_at' => $now->copy()->subHour(),
            ]);
            $scheduled = TestArticleModel::create([
                'slug' => 'scheduled-post',
                'status' => ArticleStatus::Published,
                'published_at' => $now->copy()->addHour(),
            ]);
            $publishedNullTime = TestArticleModel::create([
                'slug' => 'no-date-post',
                'status' => ArticleStatus::Published,
                'published_at' => null,
            ]);
            $draft = TestArticleModel::create([
                'slug' => 'draft-post',
                'status' => ArticleStatus::Draft,
                'published_at' => $now->copy()->subDay(),
            ]);
            $archived = TestArticleModel::create([
                'slug' => 'archived-post',
                'status' => ArticleStatus::Archived,
                'published_at' => $now->copy()->subDays(2),
            ]);

            $this->assertSame(ArticleStatus::Published, $live->fresh()->status);
            $this->assertInstanceOf(Carbon::class, $live->fresh()->published_at);

            $this->assertSame(['live-post'], TestArticleModel::query()->published()->pluck('slug')->all());
            $this->assertSame(['draft-post'], TestArticleModel::query()->draft()->pluck('slug')->all());
            $this->assertSame(['archived-post'], TestArticleModel::query()->archived()->pluck('slug')->all());

            $this->assertTrue($live->isLive());
            $this->assertTrue($live->isPublished());
            $this->assertFalse($scheduled->isLive());
            $this->assertFalse($publishedNullTime->isLive());
            $this->assertTrue($draft->isDraft());
            $this->assertTrue($archived->isArchived());

            // 撤稿不改动历史首发时间
            $originalPublishedAt = $live->published_at->toDateTimeString();
            $live->markAsArchived()->save();
            $this->assertTrue($live->fresh()->isArchived());
            $this->assertSame($originalPublishedAt, $live->fresh()->published_at->toDateTimeString());

            // 重新上线默认保留已有历史首发时间
            $live->markAsPublished()->save();
            $this->assertTrue($live->fresh()->isLive());
            $this->assertSame($originalPublishedAt, $live->fresh()->published_at->toDateTimeString());

            // 首次发布（无 published_at）自动填当前时间
            $freshDraft = TestArticleModel::create(['slug' => 'fresh-draft', 'status' => ArticleStatus::Draft]);
            $freshDraft->markAsPublished()->save();
            $this->assertTrue($freshDraft->fresh()->isLive());
            $this->assertSame($now->toDateTimeString(), $freshDraft->fresh()->published_at->toDateTimeString());

            // 非法状态赋值立刻被 Enum cast 拦截
            $this->expectException(ValueError::class);
            $freshDraft->status = 'gone';
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_custom_published_at_column_compatibility(): void
    {
        $now = Carbon::parse('2026-12-30 10:00:00');
        Carbon::setTestNow($now);

        try {
            $live = TestLegacyArticleModel::create([
                'slug' => 'legacy-live',
                'status' => ArticleStatus::Published,
                'publish_time' => $now->copy()->subMinutes(10),
            ]);
            TestLegacyArticleModel::create([
                'slug' => 'legacy-future',
                'status' => ArticleStatus::Published,
                'publish_time' => $now->copy()->addMinutes(10),
            ]);

            $this->assertTrue($live->isLive());
            $this->assertSame(['legacy-live'], TestLegacyArticleModel::query()->published()->pluck('slug')->all());
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_works_with_nova_admin_records_gone_on_delete_trait(): void
    {
        $now = Carbon::parse('2026-12-30 10:00:00');
        Carbon::setTestNow($now);

        try {
            $live = TestGovernedArticleModel::create([
                'slug' => 'live-deleted',
                'status' => ArticleStatus::Published,
                'published_at' => $now->copy()->subHour(),
            ]);
            $live->delete();

            $this->assertDatabaseHas('url_rules', [
                'source_path' => '/articles/live-deleted',
                'status_code' => UrlRule::STATUS_GONE,
            ]);

            // 未来定时稿、草稿、已下线稿删除不自动生成 410
            foreach ([
                ['slug' => 'future-deleted', 'status' => ArticleStatus::Published, 'published_at' => $now->copy()->addHour()],
                ['slug' => 'draft-deleted', 'status' => ArticleStatus::Draft, 'published_at' => null],
                ['slug' => 'archived-deleted', 'status' => ArticleStatus::Archived, 'published_at' => $now->copy()->subDay()],
            ] as $row) {
                $item = TestGovernedArticleModel::create($row);
                $item->delete();

                $this->assertDatabaseMissing('url_rules', [
                    'source_path' => '/articles/'.$row['slug'],
                ]);
            }
        } finally {
            Carbon::setTestNow();
        }
    }
}

class TestArticleModel extends Model
{
    use HasArticleStatus;

    protected $table = 'test_articles';

    protected $guarded = [];
}

class TestLegacyArticleModel extends Model
{
    use HasArticleStatus;

    protected $table = 'test_legacy_articles';

    protected $guarded = [];

    public function articlePublishedAtColumn(): string
    {
        return 'publish_time';
    }
}

class TestGovernedArticleModel extends Model
{
    use HasArticleStatus;
    use RecordsGoneOnDelete;

    protected $table = 'test_articles';

    protected $guarded = [];

    public function urlGovernancePath(): ?string
    {
        return '/articles/'.$this->slug;
    }
}
