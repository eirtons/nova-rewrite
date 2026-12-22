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
}
