<?php

namespace Inova\NovaRewrite\Tests;

class ContentUsageTest extends TestCase
{
    public function test_usage_weights_input_tokens_and_ignores_other_dates(): void
    {
        $this->artisan('content:usage --date=2026-02-30')->assertFailed();
        $path = storage_path('logs/laravel-2099-01-01.log');
        $file = fopen($path, 'x');
        try {
            foreach ([[100, 50], [300, 100]] as [$input, $cached]) {
                fwrite($file, '[2099-01-01 00:01:00] test.INFO: nova_rewrite.ai_call '.json_encode([
                    'stage' => 'rewrite_all', 'prompt_tokens' => $input, 'cached_tokens' => $cached,
                    'completion_tokens' => 20, 'elapsed_ms' => 300,
                ])."\n");
            }
            fwrite($file, '[2099-01-02 00:01:00] test.INFO: nova_rewrite.ai_call {"stage":"generation"}'."\n");
            fwrite($file, '[2099-01-01 00:01:02] test.WARNING: nova_rewrite.ai_call {"stage":"revision_patch","failure":"cooldown"}'."\n");
            fwrite($file, '[2099-01-01 00:01:03] test.INFO: nova_rewrite.ai_call {"stage":"revision_patch","input":20,"cached":15,"output":2,"elapsed_ms":10}'."\n");
            fwrite($file, '[2099-01-01 00:01:04] test.WARNING: nova_rewrite.ai_call {"stage":"revise","failure":"timeout","elapsed_ms":500}'."\n");
            $this->artisan('content:usage --date=2099-01-01')
                ->expectsTable(['阶段', '调用', '失败', '未缓存输入', '缓存输入', '输出', '缓存率', '平均毫秒'],
                    [
                        ['generation', 2, 0, 250, 150, 40, '37.50%', 300],
                        ['revision', 1, 1, 0, 0, 0, '—', 500],
                        ['revision_patch', 1, 0, 5, 15, 2, '75.00%', 10],
                    ])
                ->assertSuccessful();
        } finally {
            fclose($file);
            unlink($path);
        }
    }
}
