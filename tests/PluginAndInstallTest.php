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

        $this->assertSame('写稿开始时间（UTC）', $labelMethod->invoke($page, false, 'UTC', '写稿'));
        $this->assertSame('写稿结束时间（UTC）', $labelMethod->invoke($page, true, 'UTC', '写稿'));
        $this->assertSame('北京 14:00', $helperMethod->invoke($page, 6, false, 'UTC'));
        $this->assertSame('北京 次日 07:00（不含）', $helperMethod->invoke($page, 23, true, 'UTC'));
        $this->assertSame('北京 次日 08:00（不含）', $helperMethod->invoke($page, 24, true, 'UTC'));
        $this->assertNull($helperMethod->invoke($page, '', false, 'UTC'));
        $this->assertSame('不含该小时', $helperMethod->invoke($page, '', true, 'UTC'));

        $this->assertSame('写稿开始时间（北京时间）', $labelMethod->invoke($page, false, 'Asia/Shanghai', '写稿'));
        $this->assertSame('写稿结束时间（北京时间）', $labelMethod->invoke($page, true, 'Asia/Shanghai', '写稿'));
        $this->assertNull($helperMethod->invoke($page, 9, false, 'Asia/Shanghai'));
        $this->assertSame('不含该小时', $helperMethod->invoke($page, 22, true, 'Asia/Shanghai'));

        $nyLabel = $labelMethod->invoke($page, false, 'America/New_York', '写稿');
        $this->assertContains($nyLabel, ['写稿开始时间（EST）', '写稿开始时间（EDT）']);
    }

    public function test_auto_save_settings_view_and_field_validation(): void
    {
        $this->app->register(\Livewire\LivewireServiceProvider::class);
        $page = new ContentEngineSettingsPage();
        $page->setErrorBag(new \Illuminate\Support\MessageBag());
        $this->assertNull(config('nova-rewrite.drip'));
        $this->assertTrue(view()->exists('nova-rewrite::filament.pages.auto-save-settings'));
        $this->assertStringNotContainsString('type="submit"', view('nova-rewrite::filament.pages.auto-save-settings')->getPath()
            ? (string) File::get(view('nova-rewrite::filament.pages.auto-save-settings')->getPath())
            : '');

        $saveNumber = new \ReflectionMethod($page, 'saveNumberField');
        $saveWindow = new \ReflectionMethod($page, 'saveWindowHour');
        $cfg = app(\Inova\NovaRewrite\Support\ContentConfig::class);

        $saveWindow->invoke($page, 'window_start', 'pace.window_start', 'pace.window_end', 25, false, '写稿开始时间已保存');
        $this->assertSame(6, (int) $cfg->get('pace.window_start'));
        $this->assertSame(6, $page->data['window_start']);
        $this->assertSame('请输入 0–23 之间的整数', $page->getErrorBag()->first('data.window_start'));

        $saveWindow->invoke($page, 'window_start', 'pace.window_start', 'pace.window_end', 23, false, '写稿开始时间已保存');
        $this->assertSame(6, (int) $cfg->get('pace.window_start'));
        $this->assertSame(6, $page->data['window_start']);
        $this->assertSame('开始小时必须小于结束小时', $page->getErrorBag()->first('data.window_start'));

        $saveWindow->invoke($page, 'window_end', 'pace.window_end', 'pace.window_start', 5, true, '写稿结束时间已保存');
        $this->assertSame(23, (int) $cfg->get('pace.window_end'));
        $this->assertSame(23, $page->data['window_end']);
        $this->assertSame('结束小时必须大于开始小时', $page->getErrorBag()->first('data.window_end'));

        $saveNumber->invoke($page, 'gen_temperature', 'gateway.sampling.generation.temperature', 1.5, 'float', 0, 1, '生成温度已保存');
        $this->assertSame(0.55, $page->data['gen_temperature']);
        $this->assertSame('请输入 0–1 之间的数字', $page->getErrorBag()->first('data.gen_temperature'));

        $saveWindow->invoke($page, 'window_start', 'pace.window_start', 'pace.window_end', 4, false, '写稿开始时间已保存');
        $this->assertSame(4, (int) $cfg->get('pace.window_start'));
        $this->assertFalse($page->getErrorBag()->has('data.window_start'));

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
