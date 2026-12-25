<?php

namespace Inova\NovaRewrite\Console\Commands;

use Illuminate\Console\Command;
use Inova\NovaRewrite\Pipeline\AiClient;
use Inova\NovaRewrite\Rules\RuleSet;
use Inova\NovaRewrite\Support\ContentConfig;

class ContentDoctorCommand extends Command
{
    protected $signature = 'content:doctor';

    protected $description = '检查内容引擎规则版本、站点覆盖项、AI 网关默认参数与密钥来源（不输出密钥明文）。';

    public function handle(ContentConfig $config, RuleSet $rules, AiClient $client): int
    {
        $summary = $rules->summary();

        $this->table(['项目', '当前值'], [
            ['规则版本', $summary['rules_version']],
            ['门禁模式', $config->gateMode()],
            ['自动写稿暂停', $config->paused() ? '是' : '否'],
            ['AI 网关地址', (string) $config->get('gateway.url')],
            ['默认模型路由', (string) $config->get('gateway.model')],
            ['AI API Key 来源', $config->secretSource('gateway.api_key')],
            ['语义分诊开关', ((bool) $config->get('decision.enabled', false) ? '开' : '关').'（'.(string) $config->get('decision.mode', 'observe').'）'],
            ['DECISION_API_KEY 来源', $config->secretSource('decision.api_key')],
            ['图库驱动', (string) $config->get('stock_images.driver', 'pixabay')],
            ['图库地址', filled($config->get('stock_images.url')) ? (string) $config->get('stock_images.url') : '默认官方地址'],
            ['IMAGE_API_KEY 来源', $config->secretSource('stock_images.api_key')],
            ['429 冷却中', $client->coolingDown() ? '是' : '否'],
            ['追加口癖词数', (string) $summary['extra_stock_phrases']],
            ['追加泄露正则数', (string) $summary['extra_prompt_leaks']],
            ['专名豁免词数', (string) $summary['exempt_phrases']],
            ['站点违禁词数', (string) $summary['avoid_terms']],
            ['已禁用规则', $summary['disabled_rules'] !== [] ? implode(', ', $summary['disabled_rules']) : '无'],
        ]);

        if (! $config->hasSecret('gateway.api_key')) {
            $this->warn('未检测到 AI API Key：请在 .env 中配置 REWRITE_API_KEY（或由 webdeploy 统一下发）。');
        }

        return self::SUCCESS;
    }
}
