<?php

namespace Inova\NovaRewrite;

use Filament\Contracts\Plugin;
use Filament\Panel;
use Inova\NovaRewrite\Filament\Pages\ContentEngineSettingsPage;

class NovaRewritePlugin implements Plugin
{
    public static function make(): static
    {
        return app(static::class);
    }

    public function getId(): string
    {
        return 'nova-rewrite';
    }

    public function register(Panel $panel): void
    {
        $panel->pages([
            ContentEngineSettingsPage::class,
        ]);
    }

    public function boot(Panel $panel): void
    {
        //
    }
}
