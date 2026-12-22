<?php

namespace Inova\NovaRewrite\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Inova\NovaAdmin\NovaAdminServiceProvider;
use Inova\NovaRewrite\NovaRewriteServiceProvider;
use Orchestra\Testbench\TestCase as OrchestraTestCase;

abstract class TestCase extends OrchestraTestCase
{
    protected function getPackageProviders($app): array
    {
        return [
            NovaAdminServiceProvider::class,
            NovaRewriteServiceProvider::class,
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('site_configs')) {
            Schema::create('site_configs', function (Blueprint $table) {
                $table->id();
                $table->string('key')->unique();
                $table->text('value')->nullable();
                $table->string('type')->default('string');
                $table->string('group')->nullable();
                $table->timestamps();
            });
        }
    }
}
