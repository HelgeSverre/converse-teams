<?php

declare(strict_types=1);

use HelgeSverre\ConverseTeams\Tests\Fixtures\MessageHandler;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Converse\Facades\Converse;

beforeEach(function (): void {
    $this->environment = sys_get_temp_dir().'/converse-teams-env-'.Str::random(8);

    File::makeDirectory($this->environment);
    File::put($this->environment.'/.env', "APP_KEY=base64:key\n");

    $this->app->useEnvironmentPath($this->environment);

    config()->set('app.url', 'https://bots.example.com');

    Converse::bot('support', MessageHandler::class)->connection('teams');
});

afterEach(function (): void {
    File::deleteDirectory($this->environment);
});

it('asks for credentials until Microsoft accepts them and writes the environment', function (): void {
    Http::fake([
        'login.microsoftonline.com/22222222-2222-2222-2222-222222222222/*' => Http::response(['expires_in' => 3600, 'access_token' => 'connector-token']),
        'login.microsoftonline.com/*' => Http::response(['error' => 'invalid_client'], 401),
    ]);

    $this->artisan('converse:setup', ['connection' => 'teams'])
        ->expectsQuestion('What is the public URL of your application?', 'https://bots.example.com')
        ->expectsOutputToContain('https://bots.example.com/converse/support/teams')
        ->expectsQuestion('What is the bot (app) ID?', ' 11111111-1111-1111-1111-111111111111 ')
        ->expectsQuestion('What is the tenant ID?', '33333333-3333-3333-3333-333333333333')
        ->expectsQuestion('What is the client secret?', 'wrong')
        ->expectsOutputToContain('Microsoft rejected these credentials.')
        ->expectsQuestion('What is the bot (app) ID?', ' 11111111-1111-1111-1111-111111111111 ')
        ->expectsQuestion('What is the tenant ID?', '22222222-2222-2222-2222-222222222222')
        ->expectsQuestion('What is the client secret?', ' s3cret ')
        ->expectsOutputToContain('Teams is ready')
        ->assertSuccessful();

    expect(File::get($this->environment.'/.env'))
        ->toContain('TEAMS_APP_ID="11111111-1111-1111-1111-111111111111"')
        ->toContain("TEAMS_APP_SECRET=s3cret\n")
        ->toContain('TEAMS_TENANT_ID="22222222-2222-2222-2222-222222222222"');
});

it('lists what setup needs', function (): void {
    expect(Converse::connection('teams')->setupRequirements())->toHaveCount(2);
});
