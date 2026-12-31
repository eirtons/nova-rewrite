<?php

namespace Inova\NovaRewrite\Tests\Console;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inova\NovaAdmin\Concerns\RecordsGoneOnDelete;
use Inova\NovaRewrite\Concerns\HasArticleStatus;
use Inova\NovaRewrite\Enums\ArticleStatus;
use Inova\NovaRewrite\Tests\TestCase;

class ContentDoctorCommandTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('doctor_articles');
        Schema::create('doctor_articles', function (Blueprint $table) {
            $table->id();
            $table->string('status', 20)->default('draft');
            $table->timestamp('published_at')->nullable();
        });
    }

    public function test_strict_static_check_never_queries_database_or_database_cache(): void
    {
        config(['cache.default' => 'database']);
        $queries = [];
        DB::connection()->beforeExecuting(function ($sql) use (&$queries) {
            $queries[] = $sql;
        });

        $this->artisan('content:doctor --strict')
            ->expectsOutputToContain('未检查')
            ->assertSuccessful();
        $this->assertSame([], $queries);
    }

    public function test_explicit_database_check_reports_unavailable_cache_without_sql(): void
    {
        config(['cache.default' => 'database']);
        DB::connection()->beforeExecuting(fn () => throw new \PDOException('private SQL'));
        $this->artisan('content:doctor --check-db')
            ->expectsOutputToContain('数据库或缓存不可用')
            ->doesntExpectOutputToContain('private SQL')
            ->assertFailed();
    }

    public function test_skips_article_contract_when_no_article_model_exists(): void
    {
        $this->artisan('content:doctor')
            ->expectsOutputToContain('跳过（未检测到 App\\Models\\Article）')
            ->assertSuccessful();
    }

    public function test_passes_when_article_model_uses_trait_or_enum_cast(): void
    {
        $this->artisan('content:doctor', [
            '--model' => DoctorTraitArticle::class,
            '--strict' => true,
        ])
            ->expectsOutputToContain('HasArticleStatus + ArticleStatus')
            ->assertSuccessful();

        $this->artisan('content:doctor', [
            '--model' => DoctorCastOnlyArticle::class,
            '--strict' => true,
        ])
            ->expectsOutputToContain('ArticleStatus cast')
            ->assertSuccessful();
    }

    public function test_warns_on_unaligned_model_and_fails_in_strict_mode(): void
    {
        $this->artisan('content:doctor', [
            '--model' => DoctorRawArticle::class,
        ])
            ->expectsOutputToContain('未对齐')
            ->assertSuccessful();

        $this->artisan('content:doctor', [
            '--model' => DoctorRawArticle::class,
            '--strict' => true,
        ])
            ->expectsOutputToContain('未对齐')
            ->assertFailed();
    }

    public function test_check_db_passes_for_canonical_values_and_fails_on_dirty_values(): void
    {
        DB::table('doctor_articles')->insert([
            ['status' => 'draft', 'published_at' => null],
            ['status' => 'published', 'published_at' => now()],
            ['status' => 'archived', 'published_at' => now()],
        ]);

        $this->artisan('content:doctor', [
            '--model' => DoctorTraitArticle::class,
            '--check-db' => true,
            '--strict' => true,
        ])
            ->expectsOutputToContain('仅含标准 3 态')
            ->assertSuccessful();

        DB::table('doctor_articles')->insert([
            ['status' => 'gone', 'published_at' => null],
            ['status' => 'held', 'published_at' => null],
        ]);

        $this->artisan('content:doctor', [
            '--model' => DoctorTraitArticle::class,
            '--check-db' => true,
        ])
            ->expectsOutputToContain('存在非法状态（gone, held）')
            ->expectsOutputToContain('脏值：gone, held。')
            ->assertFailed();
    }

    public function test_warns_non_blocking_when_has_article_status_model_lacks_records_gone_on_delete(): void
    {
        // 使用 HasArticleStatus 但未挂 RecordsGoneOnDelete：输出 warn 提示，但普通与 --strict 均不改变退出码
        $this->artisan('content:doctor', [
            '--model' => DoctorTraitArticle::class,
        ])
            ->expectsOutputToContain(RecordsGoneOnDelete::class)
            ->assertSuccessful();

        $this->artisan('content:doctor', [
            '--model' => DoctorTraitArticle::class,
            '--strict' => true,
        ])
            ->expectsOutputToContain(RecordsGoneOnDelete::class)
            ->assertSuccessful();

        // 已同时挂载 HasArticleStatus + RecordsGoneOnDelete：不输出该提示
        $this->artisan('content:doctor', [
            '--model' => DoctorGovernedArticle::class,
            '--strict' => true,
        ])
            ->expectsOutputToContain('HasArticleStatus + ArticleStatus')
            ->doesntExpectOutputToContain(RecordsGoneOnDelete::class)
            ->assertSuccessful();

        // 仅做 ArticleStatus cast、未引入 HasArticleStatus：不输出该提示
        $this->artisan('content:doctor', [
            '--model' => DoctorCastOnlyArticle::class,
            '--strict' => true,
        ])
            ->doesntExpectOutputToContain(RecordsGoneOnDelete::class)
            ->assertSuccessful();
    }
}

class DoctorTraitArticle extends Model
{
    use HasArticleStatus;

    protected $table = 'doctor_articles';

    public $timestamps = false;
}

class DoctorGovernedArticle extends Model
{
    use HasArticleStatus;
    use RecordsGoneOnDelete;

    protected $table = 'doctor_articles';

    public $timestamps = false;

    public function urlGovernancePath(): ?string
    {
        return '/articles/'.$this->getKey();
    }
}

class DoctorCastOnlyArticle extends Model
{
    protected $table = 'doctor_articles';

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'status' => ArticleStatus::class,
        ];
    }
}

class DoctorRawArticle extends Model
{
    protected $table = 'doctor_articles';

    public $timestamps = false;
}
