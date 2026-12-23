<?php

namespace Inova\NovaRewrite\Tests;

use Filament\Panel;
use Illuminate\Support\Facades\File;
use Inova\NovaRewrite\Filament\Pages\ContentEngineSettingsPage;
use Inova\NovaRewrite\NovaRewritePlugin;

class PluginAndInstallTest extends TestCase
{
    public function test_plugin_registers_settings_page(): void
    {
        $plugin = NovaRewritePlugin::make();
        $panel = Panel::make()->id('admin');
        $plugin->register($panel);

        $this->assertSame('nova-rewrite', $plugin->getId());
        $this->assertContains(ContentEngineSettingsPage::class, $panel->getPages());
    }

    public function test_install_command_writes_stub_without_overwriting_existing(): void
    {
        $target = config_path('nova-rewrite.php');
        File::delete($target);

        $this->artisan('content:install')->assertSuccessful();
        $this->assertFileExists($target);
        $this->assertStringContainsString('site_profile', (string) File::get($target));

        File::put($target, "<?php return ['custom' => true];\n");
        $this->artisan('content:install')->assertSuccessful();
        $this->assertStringContainsString("'custom' => true", (string) File::get($target));

        File::delete($target);
    }

    public function test_window_hour_helper_shows_concise_beijing_time(): void
    {
        $page = new ContentEngineSettingsPage();
        $method = new \ReflectionMethod($page, 'formatWindowHourHelper');

        config()->set('nova-rewrite.drip.timezone', 'UTC');
        $this->assertSame('UTC · 北京 14:00', $method->invoke($page, 6, false));
        $this->assertSame('UTC · 北京 次日 07:00（不含）', $method->invoke($page, 23, true));
        $this->assertSame('UTC · 北京 次日 08:00（不含）', $method->invoke($page, 24, true));
        $this->assertSame('UTC', $method->invoke($page, '', false));

        config()->set('nova-rewrite.drip.timezone', 'Asia/Shanghai');
        $this->assertSame('北京时间', $method->invoke($page, 9, false));
        $this->assertSame('北京时间（不含）', $method->invoke($page, 22, true));
    }

    public function test_next_drip_at_distinguishes_window_states(): void
    {
        $page = new ContentEngineSettingsPage();
        $method = new \ReflectionMethod($page, 'renderNextDripAt');

        config()->set('nova-rewrite.drip.timezone', 'UTC');
        config()->set('nova-rewrite.drip.window_start', 6);
        config()->set('nova-rewrite.drip.window_end', 23);

        try {
            ContentEngineSettingsPage::resolveNextDripAtUsing(fn () => null);

            $before = (string) $method->invoke($page, \Illuminate\Support\Carbon::parse('2026-12-23 03:00:00', 'UTC'));
            $this->assertStringContainsString('当前未到放稿窗口，预计 2026-12-23 06:00 UTC（北京时间 12-23 14:00）开启并自动排期', $before);

            $after = (string) $method->invoke($page, \Illuminate\Support\Carbon::parse('2026-12-23 23:30:00', 'UTC'));
            $this->assertStringContainsString('当前未到放稿窗口，预计 2026-12-24 06:00 UTC（北京时间 12-24 14:00）开启并自动排期', $after);

            $inside = (string) $method->invoke($page, \Illuminate\Support\Carbon::parse('2026-12-23 08:00:00', 'UTC'));
            $this->assertStringContainsString('已进入放稿窗口，等待下次调度排期', $inside);

            ContentEngineSettingsPage::resolveNextDripAtUsing(fn () => \Illuminate\Support\Carbon::parse('2026-12-23 08:25:00', 'UTC'));
            $scheduled = (string) $method->invoke($page, \Illuminate\Support\Carbon::parse('2026-12-23 08:00:00', 'UTC'));
            $this->assertStringContainsString('下次预计放稿：2026-12-23 08:25 UTC（北京时间 12-23 16:25）', $scheduled);
        } finally {
            ContentEngineSettingsPage::resolveNextDripAtUsing(null);
        }
    }
}
