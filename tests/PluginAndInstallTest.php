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
        $labelMethod = new \ReflectionMethod($page, 'formatWindowHourLabel');
        $helperMethod = new \ReflectionMethod($page, 'formatWindowHourHelper');

        config()->set('nova-rewrite.drip.timezone', 'UTC');
        $this->assertSame('写稿开始时间（UTC）', $labelMethod->invoke($page, false, 'UTC', '写稿'));
        $this->assertSame('写稿结束时间（UTC）', $labelMethod->invoke($page, true, 'UTC', '写稿'));
        $this->assertSame('放稿开始时间（UTC）', $labelMethod->invoke($page, false, null, '放稿'));
        $this->assertSame('放稿结束时间（UTC）', $labelMethod->invoke($page, true, null, '放稿'));
        $this->assertSame('北京 14:00', $helperMethod->invoke($page, 6, false));
        $this->assertSame('北京 次日 07:00（不含）', $helperMethod->invoke($page, 23, true));
        $this->assertSame('北京 次日 08:00（不含）', $helperMethod->invoke($page, 24, true));
        $this->assertNull($helperMethod->invoke($page, '', false));
        $this->assertSame('不含该小时', $helperMethod->invoke($page, '', true));

        config()->set('nova-rewrite.drip.timezone', 'Asia/Shanghai');
        $this->assertSame('放稿开始时间（北京时间）', $labelMethod->invoke($page, false, null, '放稿'));
        $this->assertSame('放稿结束时间（北京时间）', $labelMethod->invoke($page, true, null, '放稿'));
        $this->assertNull($helperMethod->invoke($page, 9, false));
        $this->assertSame('不含该小时', $helperMethod->invoke($page, 22, true));

        config()->set('nova-rewrite.drip.timezone', 'America/New_York');
        $nyLabel = $labelMethod->invoke($page, false, null, '放稿');
        $this->assertContains($nyLabel, ['放稿开始时间（EST）', '放稿开始时间（EDT）']);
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
            $this->assertStringContainsString('当前未到放稿时间段，预计 2026-12-23 06:00 UTC（北京时间 12-23 14:00）开启并自动排期', $before);

            $after = (string) $method->invoke($page, \Illuminate\Support\Carbon::parse('2026-12-23 23:30:00', 'UTC'));
            $this->assertStringContainsString('当前未到放稿时间段，预计 2026-12-24 06:00 UTC（北京时间 12-24 14:00）开启并自动排期', $after);

            $inside = (string) $method->invoke($page, \Illuminate\Support\Carbon::parse('2026-12-23 08:00:00', 'UTC'));
            $this->assertStringContainsString('已进入放稿时间段，等待下次调度排期', $inside);

            config()->set('nova-rewrite.drip.timezone', 'America/New_York');
            config()->set('nova-rewrite.drip.window_start', 8);
            config()->set('nova-rewrite.drip.window_end', 22);
            $nyBefore = (string) $method->invoke($page, \Illuminate\Support\Carbon::parse('2026-12-23 05:00:00', 'America/New_York'));
            $this->assertStringContainsString('当前未到放稿时间段，预计 2026-12-23 08:00 EST（北京时间 12-23 21:00）开启并自动排期', $nyBefore);

            config()->set('nova-rewrite.drip.timezone', 'UTC');
            config()->set('nova-rewrite.drip.window_start', 6);
            config()->set('nova-rewrite.drip.window_end', 23);
            ContentEngineSettingsPage::resolveNextDripAtUsing(fn () => \Illuminate\Support\Carbon::parse('2026-12-23 08:25:00', 'UTC'));
            $scheduled = (string) $method->invoke($page, \Illuminate\Support\Carbon::parse('2026-12-23 08:00:00', 'UTC'));
            $this->assertStringContainsString('下次预计放稿：2026-12-23 08:25 UTC（北京时间 12-23 16:25）', $scheduled);
        } finally {
            ContentEngineSettingsPage::resolveNextDripAtUsing(null);
        }
    }

    public function test_auto_save_settings_view_and_field_validation(): void
    {
        $this->app->register(\Livewire\LivewireServiceProvider::class);
        $page = new ContentEngineSettingsPage();
        $page->setErrorBag(new \Illuminate\Support\MessageBag());
        $this->assertSame('UTC', config('nova-rewrite.drip.timezone'));
        $this->assertTrue(view()->exists('nova-rewrite::filament.pages.auto-save-settings'));
        $this->assertStringNotContainsString('type="submit"', view('nova-rewrite::filament.pages.auto-save-settings')->getPath()
            ? (string) File::get(view('nova-rewrite::filament.pages.auto-save-settings')->getPath())
            : '');

        $saveNumber = new \ReflectionMethod($page, 'saveNumberField');
        $saveWindow = new \ReflectionMethod($page, 'saveWindowHour');
        $cfg = app(\Inova\NovaRewrite\Support\ContentConfig::class);

        $saveWindow->invoke($page, 'drip_window_start', 'drip.window_start', 'drip.window_end', 25, false, '缓释开始小时已保存');
        $this->assertSame(8, (int) $cfg->get('drip.window_start'));
        $this->assertSame(8, $page->data['drip_window_start']);
        $this->assertSame('请输入 0–23 之间的整数', $page->getErrorBag()->first('data.drip_window_start'));

        $saveWindow->invoke($page, 'drip_window_start', 'drip.window_start', 'drip.window_end', 22, false, '缓释开始小时已保存');
        $this->assertSame(8, (int) $cfg->get('drip.window_start'));
        $this->assertSame(8, $page->data['drip_window_start']);
        $this->assertSame('开始小时必须小于结束小时', $page->getErrorBag()->first('data.drip_window_start'));

        $saveWindow->invoke($page, 'drip_window_end', 'drip.window_end', 'drip.window_start', 6, true, '缓释结束小时已保存');
        $this->assertSame(22, (int) $cfg->get('drip.window_end'));
        $this->assertSame(22, $page->data['drip_window_end']);
        $this->assertSame('结束小时必须大于开始小时', $page->getErrorBag()->first('data.drip_window_end'));

        $saveNumber->invoke($page, 'gen_temperature', 'gateway.sampling.generation.temperature', 1.5, 'float', 0, 1, '生成温度已保存');
        $this->assertSame(0.55, $page->data['gen_temperature']);
        $this->assertSame('请输入 0–1 之间的数字', $page->getErrorBag()->first('data.gen_temperature'));

        $saveWindow->invoke($page, 'drip_window_start', 'drip.window_start', 'drip.window_end', 4, false, '缓释开始小时已保存');
        $this->assertSame(4, (int) $cfg->get('drip.window_start'));
        $this->assertFalse($page->getErrorBag()->has('data.drip_window_start'));

        $saveGateMode = new \ReflectionMethod($page, 'saveGateMode');
        $saveGateMode->invoke($page, 'observe');
        $this->assertSame('observe', $cfg->gateMode());
        $saveGateMode->invoke($page, 'invalid');
        $this->assertSame('observe', $cfg->gateMode());

        $saveWriteMode = new \ReflectionMethod($page, 'saveWriteMode');
        $saveWriteMode->invoke($page, 'paused');
        $this->assertTrue($cfg->paused());
        $this->assertFalse($cfg->fastFill());
        $saveWriteMode->invoke($page, 'fast');
        $this->assertFalse($cfg->paused());
        $this->assertTrue($cfg->fastFill());
        $saveWriteMode->invoke($page, 'normal');
        $this->assertFalse($cfg->paused());
        $this->assertFalse($cfg->fastFill());
        $saveWriteMode->invoke($page, 'invalid');
        $this->assertFalse($cfg->paused());
        $this->assertFalse($cfg->fastFill());
    }
}
