<?php

namespace Inova\NovaRewrite\Tests\Support;

use Inova\NovaAdmin\Models\SiteConfig;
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
}
