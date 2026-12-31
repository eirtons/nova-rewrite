<?php

namespace Inova\NovaRewrite\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inova\NovaAdmin\Concerns\RecordsGoneOnDelete;
use Inova\NovaRewrite\Concerns\HasArticleStatus;
use Inova\NovaRewrite\Enums\ArticleStatus;
use Inova\NovaRewrite\Pipeline\AiClient;
use Inova\NovaRewrite\Rules\RuleSet;
use Inova\NovaRewrite\Support\ContentConfig;

class ContentDoctorCommand extends Command
{
    protected $signature = 'content:doctor
        {--model= : 指定文章模型类（默认自动探测 App\\Models\\Article 或 config nova-rewrite.article_model）}
        {--check-db : 读取后台配置、缓存并扫描文章表中的 status 分布，拦截标准 3 态之外的脏值}
        {--strict : 严格模式：检测到文章状态契约未对齐时返回非零退出码}';

    protected $description = '检查内容引擎规则版本、文章状态契约、AI 网关默认参数与密钥来源（不输出密钥明文）。';

    public function handle(ContentConfig $config, RuleSet $rules, AiClient $client): int
    {
        $summary = $rules->summary();
        $articleCheck = $this->inspectArticleStatusContract();

        $cooldown = '未检查（需 --check-db）';
        if ($this->option('check-db')) {
            try {
                $cooldown = $client->coolingDown() ? '是' : '否';
                $dbCheck = $this->inspectArticleStatusInDatabase($articleCheck['model']);
            } catch (\Exception) {
                $this->error('数据库或缓存不可用，请检查连接及迁移状态。');

                return self::FAILURE;
            }
        } else {
            $config = new ContentConfig(useDatabase: false);
        }

        $rows = [
            ['规则版本', $summary['rules_version']],
            ['门禁模式', $config->gateMode()],
            ['自动写稿暂停', $config->paused() ? '是' : '否'],
            ['AI 网关地址', (string) $config->get('gateway.url')],
            ['默认模型路由', (string) $config->get('gateway.model')],
            ['AI API Key 来源', $config->secretSource('gateway.api_key')],
            ['图库驱动', (string) $config->get('stock_images.driver', 'pixabay')],
            ['图库地址', filled($config->get('stock_images.url')) ? (string) $config->get('stock_images.url') : '默认官方地址'],
            ['IMAGE_API_KEY 来源', $config->secretSource('stock_images.api_key')],
            ['429 冷却中', $cooldown],
            ['追加口癖词数', (string) $summary['extra_stock_phrases']],
            ['追加泄露正则数', (string) $summary['extra_prompt_leaks']],
            ['专名豁免词数', (string) $summary['exempt_phrases']],
            ['站点违禁词数', (string) $summary['avoid_terms']],
            ['已禁用规则', $summary['disabled_rules'] !== [] ? implode(', ', $summary['disabled_rules']) : '无'],
            ['文章状态契约', $articleCheck['label']],
        ];

        $hasFailure = false;

        if (isset($dbCheck)) {
            $rows[] = ['文章库状态巡检', $dbCheck['label']];
            if (! $dbCheck['ok']) {
                $hasFailure = true;
            }
        }

        $this->table(['项目', isset($dbCheck) ? '当前值' : '静态配置（未读取后台覆盖值）'], $rows);

        if (! $config->hasSecret('gateway.api_key')) {
            $this->warn('未检测到 AI API Key：请在 .env 中配置 REWRITE_API_KEY（或由 webdeploy 统一下发）。');
        }

        if ($articleCheck['warning'] !== null) {
            $this->warn($articleCheck['warning']);
            if ($this->option('strict')) {
                $hasFailure = true;
            }
        }

        if ($articleCheck['advisory'] !== null) {
            $this->warn($articleCheck['advisory']);
        }

        if (isset($dbCheck) && $dbCheck['error'] !== null) {
            $this->error($dbCheck['error']);
        }

        return $hasFailure ? self::FAILURE : self::SUCCESS;
    }

    /**
     * 零 DB 静态检查宿主文章模型是否已对齐 ArticleStatus 契约。
     *
     * @return array{ok: bool, label: string, warning: ?string, advisory: ?string, model: ?Model}
     */
    protected function inspectArticleStatusContract(): array
    {
        $configured = $this->option('model') ?: config('nova-rewrite.article_model');
        $explicit = is_string($configured) && trim($configured) !== '';
        $modelClass = $explicit ? trim($configured) : 'App\\Models\\Article';

        if (! class_exists($modelClass) || ! is_subclass_of($modelClass, Model::class)) {
            if ($explicit) {
                return [
                    'ok' => false,
                    'label' => "模型无效（{$modelClass}）",
                    'warning' => "指定的文章模型 {$modelClass} 不存在或不是 Eloquent Model。",
                    'advisory' => null,
                    'model' => null,
                ];
            }

            return [
                'ok' => true,
                'label' => '跳过（未检测到 App\\Models\\Article）',
                'warning' => null,
                'advisory' => null,
                'model' => null,
            ];
        }

        /** @var Model $model */
        $model = new $modelClass;
        $statusColumn = method_exists($model, 'articleStatusColumn') ? (string) $model->articleStatusColumn() : 'status';
        $casts = $model->getCasts();
        $traits = class_uses_recursive($modelClass);
        $usesTrait = in_array(HasArticleStatus::class, $traits, true);
        $usesGoneOnDelete = in_array(RecordsGoneOnDelete::class, $traits, true);
        $hasEnumCast = ($casts[$statusColumn] ?? null) === ArticleStatus::class;
        $advisory = ($usesTrait && ! $usesGoneOnDelete)
            ? "{$modelClass} 使用了 HasArticleStatus 但未挂载 ".RecordsGoneOnDelete::class.'；已公开文章若被直接删除不会自动记录 410，建议挂载该 Trait 或统一走 nova-admin UrlGovernance 退场。'
            : null;

        if ($hasEnumCast) {
            return [
                'ok' => true,
                'label' => $usesTrait
                    ? "已合规（{$modelClass}：HasArticleStatus + ArticleStatus）"
                    : "已合规（{$modelClass}：ArticleStatus cast）",
                'warning' => null,
                'advisory' => $advisory,
                'model' => $model,
            ];
        }

        return [
            'ok' => false,
            'label' => "未对齐（{$modelClass}::{$statusColumn} 未使用 ArticleStatus）",
            'warning' => "{$modelClass} 的 {$statusColumn} 尚未 cast 为 ".ArticleStatus::class.'；建议引入 HasArticleStatus Trait 统一 3 态契约。',
            'advisory' => $advisory,
            'model' => $model,
        ];
    }

    /**
     * 可选库检（仅 --check-db 触发）：扫描文章表 DISTINCT status 是否全落标准 3 态内。
     *
     * @return array{ok: bool, label: string, error: ?string}
     */
    protected function inspectArticleStatusInDatabase(?Model $model): array
    {
        if ($model === null) {
            return [
                'ok' => true,
                'label' => '跳过（无文章模型）',
                'error' => null,
            ];
        }

        $table = $model->getTable();
        $statusColumn = method_exists($model, 'articleStatusColumn') ? (string) $model->articleStatusColumn() : 'status';

        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $statusColumn)) {
            return [
                'ok' => true,
                'label' => "跳过（未找到表 {$table}.{$statusColumn}）",
                'error' => null,
            ];
        }

        $allowed = ArticleStatus::values();
        $distinct = DB::table($table)->select($statusColumn)->distinct()->pluck($statusColumn)->all();
        $invalid = [];

        foreach ($distinct as $value) {
            if (! is_string($value) || ! in_array($value, $allowed, true)) {
                $invalid[] = $value === null ? 'NULL' : (string) $value;
            }
        }

        if ($invalid === []) {
            return [
                'ok' => true,
                'label' => "正常（{$table}.{$statusColumn} 仅含标准 3 态）",
                'error' => null,
            ];
        }

        sort($invalid);
        $list = implode(', ', $invalid);

        return [
            'ok' => false,
            'label' => "存在非法状态（{$list}）",
            'error' => "表 {$table}.{$statusColumn} 存在标准 ArticleStatus（".implode('/', $allowed)."）之外的脏值：{$list}。",
        ];
    }
}
