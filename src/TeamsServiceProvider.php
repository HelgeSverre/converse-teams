<?php

declare(strict_types=1);

namespace HelgeSverre\ConverseTeams;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Laravel\Converse\Facades\Converse;

class TeamsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        config()->set('converse.connections.teams', array_replace(
            require __DIR__.'/../config/teams.php',
            (array) config('converse.connections.teams', []),
        ));

        Converse::extend('teams', fn (Application $app, array $config): TeamsDriver => new TeamsDriver($config));
    }
}
