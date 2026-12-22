<?php

namespace Inova\NovaRewrite\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class ContentInstallCommand extends Command
{
    protected $signature = 'content:install {--force : 覆盖已有 config/nova-rewrite.php}';

    protected $description = '为宿主项目写入只含差异插槽的精简 config/nova-rewrite.php，并执行自检。';

    private const STUB = <<<'PHP'
<?php

// 只填写本站差异插槽；默认网关、模型、采样、门禁词表与 3 档 WebP 尺寸全部继承自 inova/nova-rewrite 包。
return [
    'site_profile' => [
        'role' => 'Senior domain editor writing accurate, direct analysis.',
        'reader' => 'Informed US readers looking for verified facts and clear context.',
        'emphasize' => [],
        'avoid' => [],
        'tone' => 'Clear, direct, restrained, and factual.',
    ],
    'exempt_phrases' => [],
    'avoid_terms' => [],
    'structure_headings' => [],
    'extra_stock_phrases' => [],
    'extra_prompt_leaks' => [],
    'extra_vague_attributions' => [],
    'disabled_rules' => [],
];
PHP;

    public function handle(): int
    {
        $target = config_path('nova-rewrite.php');
        if (File::exists($target) && ! $this->option('force')) {
            $this->info('已存在 config/nova-rewrite.php，跳过（加 --force 可覆盖）。');
        } else {
            File::ensureDirectoryExists(dirname($target));
            File::put($target, self::STUB."\n");
            $this->info('已写入精简插槽配置：config/nova-rewrite.php');
        }

        $this->line('下一步：在 AdminPanelProvider 注册 ->plugin(\Inova\NovaRewrite\NovaRewritePlugin::make())');
        $this->newLine();

        return $this->call('content:doctor');
    }
}
