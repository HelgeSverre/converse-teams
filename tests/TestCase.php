<?php

declare(strict_types=1);

namespace HelgeSverre\ConverseTeams\Tests;

use HelgeSverre\ConverseTeams\TeamsServiceProvider;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\AiServiceProvider;
use Laravel\Converse\ConverseServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    use RefreshDatabase;

    /**
     * @param  Application  $app
     */
    protected function defineEnvironment($app): void
    {
        $app['config']->set('cache.default', 'array');
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('database.default', 'testing');
        $app['config']->set('converse.connections.teams.app_id', 'c9e8c047-2a74-40a2-b28a-b162d5f5327c');
        $app['config']->set('converse.connections.teams.app_secret', 'test-secret');
        $app['config']->set('converse.connections.teams.tenant_id', '72f988bf-86f1-41af-91ab-2d7cd011db47');
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../vendor/laravel/converse/database/migrations');
        $this->loadMigrationsFrom(__DIR__.'/../vendor/laravel/ai/database/migrations');
    }

    /**
     * @param  Application  $app
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            AiServiceProvider::class,
            ConverseServiceProvider::class,
            TeamsServiceProvider::class,
        ];
    }
}
