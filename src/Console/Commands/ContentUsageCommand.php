<?php

namespace Inova\NovaRewrite\Console\Commands;

use Illuminate\Console\Command;
use SplFileObject;

final class ContentUsageCommand extends Command
{
    protected $signature = 'content:usage {--date= : 站点日志日期 YYYY-MM-DD，默认今天}';

    protected $description = '按阶段汇总本站 AI 调用、耗时和输入缓存命中率';

    public function handle(): int
    {
        $date = $this->option('date') ?? now()->toDateString();
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts) || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            $this->error('日期无效');

            return self::FAILURE;
        }

        $totals = [];
        foreach (['laravel-'.$date.'.log', 'laravel.log'] as $name) {
            $path = storage_path('logs/'.$name);
            if (! is_readable($path)) {
                continue;
            }
            foreach (new SplFileObject($path) as $line) {
                if (! str_starts_with($line, '['.$date.' ') || ! str_contains($line, 'nova_rewrite.ai_call ')) {
                    continue;
                }
                $event = json_decode(trim(explode('nova_rewrite.ai_call ', $line, 2)[1]), true);
                if (! is_array($event) || ($event['failure'] ?? '') === 'cooldown') {
                    continue;
                }
                $phase = match ($event['stage'] ?? '') {
                    'rewrite_all' => 'generation',
                    'revise' => 'revision',
                    default => $event['stage'] ?? 'unknown',
                };
                $totals[$phase] ??= [0, 0, 0, 0, 0, 0];
                $totals[$phase][0]++;
                $totals[$phase][1] += (int) ! empty($event['failure']);
                $totals[$phase][2] += (int) ($event['prompt_tokens'] ?? $event['input'] ?? 0);
                $totals[$phase][3] += (int) ($event['cached_tokens'] ?? $event['cached'] ?? 0);
                $totals[$phase][4] += (int) ($event['completion_tokens'] ?? $event['output'] ?? 0);
                $totals[$phase][5] += (int) ($event['elapsed_ms'] ?? 0);
            }
        }

        $this->line(config('nova-rewrite.project').' '.$date);
        $rows = [];
        ksort($totals);
        foreach ($totals as $phase => [$count, $failed, $input, $cached, $output, $ms]) {
            $rows[] = [$phase, $count, $failed, $input - $cached, $cached, $output,
                $input ? sprintf('%.2f%%', 100 * $cached / $input) : '—', round($ms / $count)];
        }
        $this->table(['阶段', '调用', '失败', '未缓存输入', '缓存输入', '输出', '缓存率', '平均毫秒'], $rows);

        return self::SUCCESS;
    }
}
