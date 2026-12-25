<?php

namespace Inova\NovaRewrite;

use Illuminate\Contracts\Foundation\CachesConfiguration;
use Illuminate\Support\ServiceProvider;
use Inova\NovaAdmin\NovaAdminServiceProvider;
use Inova\NovaRewrite\Collect\FeedReader;
use Inova\NovaRewrite\Collect\Fetch;
use Inova\NovaRewrite\Collect\PageText;
use Inova\NovaRewrite\Collect\StockImageClient;
use Inova\NovaRewrite\Collect\StockImageProcessor;
use Inova\NovaRewrite\Console\Commands\ContentDoctorCommand;
use Inova\NovaRewrite\Console\Commands\ContentInstallCommand;
use Inova\NovaRewrite\Console\Commands\DownscaleStockImagesCommand;
use Inova\NovaRewrite\Pipeline\AiClient;
use Inova\NovaRewrite\Pipeline\ArticleRenderer;
use Inova\NovaRewrite\Pipeline\DecisionClient;
use Inova\NovaRewrite\Pipeline\DripScheduler;
use Inova\NovaRewrite\Pipeline\HtmlAssembler;
use Inova\NovaRewrite\Rules\RuleSet;
use Inova\NovaRewrite\Support\ContentConfig;

class NovaRewriteServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigRecursively(__DIR__.'/../config/nova-rewrite.php', 'nova-rewrite');

        $this->app->singleton(ContentConfig::class);
        $this->app->singleton(RuleSet::class);
        $this->app->singleton(AiClient::class);
        $this->app->singleton(DecisionClient::class);
        $this->app->singleton(ArticleRenderer::class);
        $this->app->singleton(DripScheduler::class);
        $this->app->singleton(HtmlAssembler::class);
        $this->app->singleton(Fetch::class);
        $this->app->singleton(FeedReader::class);
        $this->app->singleton(PageText::class);
        $this->app->singleton(StockImageClient::class);
        $this->app->singleton(StockImageProcessor::class);
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'nova-rewrite');

        if ($this->app->runningInConsole()) {
            $this->commands([
                ContentDoctorCommand::class,
                ContentInstallCommand::class,
                DownscaleStockImagesCommand::class,
            ]);

            $this->publishes([
                __DIR__.'/../config/nova-rewrite.php' => config_path('nova-rewrite.php'),
            ], 'nova-rewrite-config');
        }
    }

    protected function mergeConfigRecursively(string $path, string $key): void
    {
        if ($this->app instanceof CachesConfiguration && $this->app->configurationIsCached()) {
            return;
        }

        $config = $this->app->make('config');
        $config->set($key, NovaAdminServiceProvider::mergeConfig(require $path, (array) $config->get($key, [])));
    }
}
