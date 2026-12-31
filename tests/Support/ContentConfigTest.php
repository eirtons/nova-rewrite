<?php

namespace Inova\NovaRewrite\Tests\Support;

use Inova\NovaAdmin\Models\SiteConfig;
use Inova\NovaAdmin\NovaAdminServiceProvider;
use Inova\NovaRewrite\Pipeline\AiClient;
use Inova\NovaRewrite\Support\ContentConfig;
use Inova\NovaRewrite\Tests\TestCase;

class ContentConfigTest extends TestCase
{
    public function test_provides_gateway_defaults_without_env(): void
    {
        $cfg = app(ContentConfig::class);

        $this->assertSame('https://magpie.h5devops.top/v1/chat/completions', $cfg->get('gateway.url'));
        $this->assertSame('rewrite-default', $cfg->get('gateway.model'));
        $this->assertSame('enforce', $cfg->gateMode());
        $this->assertFalse($cfg->hasSecret('gateway.api_key'));
    }

    public function test_secrets_are_rejected_from_database_and_read_from_env_or_config(): void
    {
        $cfg = app(ContentConfig::class);

        $this->expectException(\InvalidArgumentException::class);
        $cfg->set('gateway.api_key', 'sk-test-secret-value');
    }

    public function test_ordinary_settings_persist_in_database(): void
    {
        $cfg = app(ContentConfig::class);
        $cfg->set('gateway.model', 'custom-route');

        $row = SiteConfig::query()->where('key', 'nova_rewrite.gateway.model')->firstOrFail();
        $this->assertSame('custom-route', $row->value);
        $this->assertSame('custom-route', $cfg->get('gateway.model'));
    }

    public function test_ai_client_sampling_and_json_decode_fallbacks(): void
    {
        $client = app(AiClient::class);

        $this->assertSame(['temperature' => 0.2], $client->samplingFor('extraction'));
        $this->assertSame(['temperature' => 0.35], $client->samplingFor('revision'));
        $this->assertSame(['temperature' => 0.55, 'frequency_penalty' => 0.15], $client->samplingFor('generation'));

        $decoded = AiClient::decodeJsonObject("Sure, here it is:\n```json\n{\"title\":\"Hello\"}\n```");
        $this->assertSame(['title' => 'Hello'], $decoded);
    }

    public function test_fast_fill_defaults_to_false_in_all_environments_and_respects_db_override(): void
    {
        $cfg = app(ContentConfig::class);
        $this->assertFalse($cfg->fastFill()); // testing 环境默认关

        $this->app['env'] = 'local';
        $this->assertFalse($cfg->fastFill()); // local 环境默认同样关

        config()->set('nova-rewrite.fast_fill', null);
        $this->assertFalse($cfg->fastFill()); // 即使配置为 null 仍按关闭处理

        $cfg->set('fast_fill', true);
        $this->assertTrue($cfg->fastFill()); // 后台显式开启优先

        $cfg->set('fast_fill', false);
        $this->assertFalse($cfg->fastFill()); // 后台显式关闭优先
    }

    public function test_config_file_binds_env_values_for_config_cache_compatibility(): void
    {
        $this->withEnv([
            'REWRITE_API_KEY' => 'sk-cache-test-value',
            'REWRITE_MODEL' => 'custom-cached-model',
            'IMAGE_API_KEY' => 'img-cache-test-value',
            'CONTENT_WINDOW_START' => '0',
            'CONTENT_FAST_FILL' => 'true',
            'CONTENT_GATE_MODE' => 'observe',
            'REWRITE_GEN_FREQUENCY_PENALTY' => '0',
        ], function (): void {
            $loaded = require __DIR__.'/../../config/nova-rewrite.php';

            $this->assertSame('sk-cache-test-value', $loaded['gateway']['api_key']);
            $this->assertSame('custom-cached-model', $loaded['gateway']['model']);
            $this->assertSame('img-cache-test-value', $loaded['stock_images']['api_key']);
            $this->assertSame(0, $loaded['pace']['window_start']);
            $this->assertTrue($loaded['fast_fill']);
            $this->assertSame('observe', $loaded['gate_mode']);
            $this->assertSame(0.0, $loaded['gateway']['sampling']['generation']['frequency_penalty']);
        });
    }

    public function test_gateway_enabled_only_reads_rewrite_api_enabled_and_treats_blank_as_true(): void
    {
        // 旧变量 AI_GATEWAY_ENABLED 已移除，不再影响结果
        $this->withEnv(['REWRITE_API_ENABLED' => null, 'AI_GATEWAY_ENABLED' => 'false'], function (): void {
            $loaded = require __DIR__.'/../../config/nova-rewrite.php';
            $this->assertTrue($loaded['gateway']['enabled']);
        });

        // 空字符串视为未配置，保持默认 true
        $this->withEnv(['REWRITE_API_ENABLED' => '', 'AI_GATEWAY_ENABLED' => null], function (): void {
            $loaded = require __DIR__.'/../../config/nova-rewrite.php';
            $this->assertTrue($loaded['gateway']['enabled']);
        });

        // 显式 false 生效
        $this->withEnv(['REWRITE_API_ENABLED' => 'false', 'AI_GATEWAY_ENABLED' => null], function (): void {
            $loaded = require __DIR__.'/../../config/nova-rewrite.php';
            $this->assertFalse($loaded['gateway']['enabled']);
        });
    }

    public function test_image_judge_config_defaults_env_binding_and_client_switch(): void
    {
        $this->withEnv(['REWRITE_IMAGE_JUDGE_ENABLED' => null, 'REWRITE_IMAGE_JUDGE_MODEL' => null], function (): void {
            $loaded = require __DIR__.'/../../config/nova-rewrite.php';
            $this->assertTrue($loaded['gateway']['image_judge_enabled']);
            $this->assertNull($loaded['gateway']['image_judge_model']);
        });

        $this->withEnv(['REWRITE_IMAGE_JUDGE_ENABLED' => '', 'REWRITE_IMAGE_JUDGE_MODEL' => ''], function (): void {
            $loaded = require __DIR__.'/../../config/nova-rewrite.php';
            $this->assertTrue($loaded['gateway']['image_judge_enabled']);
            $this->assertNull($loaded['gateway']['image_judge_model']);
        });

        $this->withEnv(['REWRITE_IMAGE_JUDGE_ENABLED' => 'false', 'REWRITE_IMAGE_JUDGE_MODEL' => 'judge-mini'], function (): void {
            $loaded = require __DIR__.'/../../config/nova-rewrite.php';
            $this->assertFalse($loaded['gateway']['image_judge_enabled']);
            $this->assertSame('judge-mini', $loaded['gateway']['image_judge_model']);
        });

        $client = app(AiClient::class);
        config()->set('nova-rewrite.gateway.api_key', null);
        $this->assertFalse($client->imageJudgeEnabled());

        config()->set('nova-rewrite.gateway.api_key', 'sk-test');
        config()->set('nova-rewrite.gateway.enabled', true);
        config()->set('nova-rewrite.gateway.image_judge_enabled', true);
        $this->assertTrue($client->imageJudgeEnabled());

        config()->set('nova-rewrite.gateway.image_judge_enabled', false);
        $this->assertFalse($client->imageJudgeEnabled());

        config()->set('nova-rewrite.gateway.image_judge_enabled', true);
        app(ContentConfig::class)->set('gateway.image_judge_enabled', false);
        $this->assertFalse($client->imageJudgeEnabled());
    }

    public function test_get_uses_config_as_single_non_db_source_without_runtime_env_override(): void
    {
        $cfg = app(ContentConfig::class);
        config()->set('nova-rewrite.gateway.enabled', false);

        $this->withEnv(['REWRITE_API_ENABLED' => 'true'], function () use ($cfg): void {
            // 运行期 env 不再绕过 config()，保证本地/测试与 config:cache 行为一致
            $this->assertFalse($cfg->get('gateway.enabled', true));
        });
    }

    public function test_secret_source_matches_effective_config_value(): void
    {
        $cfg = app(ContentConfig::class);

        $this->withEnv([
            'REWRITE_API_KEY' => 'sk-stale-env-value',
            'IMAGE_API_KEY' => null,
            'PIXABAY_API_KEY' => 'pixabay-other-key',
        ], function () use ($cfg): void {
            // 1. config 为空时，即使进程中存在 env 也必须返回 missing（与 hasSecret() 一致）
            config()->set('nova-rewrite.gateway.api_key', null);
            $this->assertFalse($cfg->hasSecret('gateway.api_key'));
            $this->assertSame('missing', $cfg->secretSource('gateway.api_key'));

            // 2. config 与 env 一致时返回对应 env 键名
            config()->set('nova-rewrite.gateway.api_key', 'sk-stale-env-value');
            $this->assertSame('env:REWRITE_API_KEY', $cfg->secretSource('gateway.api_key'));

            // 3. 缓存中生效的是 IMAGE_API_KEY，进程切成了 PIXABAY_API_KEY（值不同）时返回 config，不误报 env:PIXABAY_API_KEY
            config()->set('nova-rewrite.stock_images.api_key', 'img-cached-key');
            $this->assertSame('config', $cfg->secretSource('stock_images.api_key'));

            // 4. 值与 PIXABAY_API_KEY 一致时才报告 env:PIXABAY_API_KEY
            config()->set('nova-rewrite.stock_images.api_key', 'pixabay-other-key');
            $this->assertSame('env:PIXABAY_API_KEY', $cfg->secretSource('stock_images.api_key'));
        });
    }

    public function test_legacy_secret_in_database_does_not_override_config_secret(): void
    {
        SiteConfig::query()->create([
            'key' => ContentConfig::DB_PREFIX.'gateway.api_key',
            'value' => 'sk-legacy-db-secret',
            'type' => 'string',
            'group' => ContentConfig::GROUP,
        ]);
        config()->set('nova-rewrite.gateway.api_key', 'sk-config-secret');

        $cfg = app(ContentConfig::class);
        $this->assertSame('sk-config-secret', $cfg->get('gateway.api_key'));
    }

    public function test_host_config_override_wins_over_package_env_default(): void
    {
        $this->withEnv(['CONTENT_WINDOW_START' => '6'], function (): void {
            $pkgDefaults = require __DIR__.'/../../config/nova-rewrite.php';
            $hostOverride = ['pace' => ['window_start' => 9, 'window_end' => 18]];
            $merged = NovaAdminServiceProvider::mergeConfig($pkgDefaults, $hostOverride);

            config()->set('nova-rewrite', $merged);
            $cfg = app(ContentConfig::class);

            $this->assertSame(9, $cfg->get('pace.window_start'));
            $this->assertSame(18, $cfg->get('pace.window_end'));
        });
    }

    /** @param array<string, ?string> $vars */
    private function withEnv(array $vars, callable $callback): void
    {
        $saved = [];
        foreach ($vars as $key => $value) {
            $saved[$key] = [
                'getenv' => getenv($key),
                'has_env' => array_key_exists($key, $_ENV),
                'env' => $_ENV[$key] ?? null,
                'has_server' => array_key_exists($key, $_SERVER),
                'server' => $_SERVER[$key] ?? null,
            ];

            if ($value === null) {
                putenv($key);
                unset($_ENV[$key], $_SERVER[$key]);
            } else {
                putenv("{$key}={$value}");
                $_ENV[$key] = $value;
                $_SERVER[$key] = $value;
            }
        }

        try {
            $callback();
        } finally {
            foreach ($saved as $key => $prev) {
                $prev['getenv'] === false ? putenv($key) : putenv("{$key}={$prev['getenv']}");
                if ($prev['has_env']) {
                    $_ENV[$key] = $prev['env'];
                } else {
                    unset($_ENV[$key]);
                }
                if ($prev['has_server']) {
                    $_SERVER[$key] = $prev['server'];
                } else {
                    unset($_SERVER[$key]);
                }
            }
        }
    }
}
