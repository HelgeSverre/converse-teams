<?php

declare(strict_types=1);

use HelgeSverre\ConverseTeams\TeamsDriver;
use HelgeSverre\ConverseTeams\Tests\Fixtures\MessageHandler;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Laravel\Converse\Contracts\Drivers\ProvidesSetup;
use Laravel\Converse\Contracts\Drivers\ReceivesWebhooks;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Jobs\HandleInboundEvent;

beforeEach(function (): void {
    MessageHandler::$messages = [];

    $this->key = signingKey();

    fakeSigningKeys([$this->key['jwk']]);

    Converse::bot('demo', MessageHandler::class)->connection('teams');
});

function deliver(array $activity, ?string $token = null)
{
    return test()->postJson('/converse/demo/teams', $activity, ['Authorization' => 'Bearer '.($token ?? jwt(test()->key['private']))]);
}

it('registers the teams driver with its default connection', function (): void {
    expect(Converse::connection('teams'))->toBeInstanceOf(TeamsDriver::class)
        ->toBeInstanceOf(ReceivesWebhooks::class)
        ->toBeInstanceOf(ProvidesSetup::class)
        ->and(Converse::connection('teams')->platform())->toBe('teams')
        ->and(config('converse.connections.teams.service_url'))->toBe('https://smba.trafficmanager.net/teams')
        ->and(config('converse.connections.teams.app_secret'))->toBe('test-secret');
});

it('answers a verified activity with 200 and hands it to the bot', function (): void {
    deliver(payload('personal-message'))->assertOk()->assertContent('');

    expect(MessageHandler::$messages)->toHaveCount(1)
        ->and(MessageHandler::$messages[0]->text())->toBe('Hello Teams TestAgent.');
});

it('queues the activity for the bot and connection it arrived on', function (): void {
    Queue::fake();

    deliver(payload('personal-message'))->assertOk();

    Queue::assertPushed(fn (HandleInboundEvent $job): bool => $job->bot() === 'demo'
        && $job->chatConnection() === 'teams'
        && $job->payload()['id'] === '1485983408511');
});

it('rejects activities that fail verification', function (): void {
    deliver(payload('personal-message'), jwt($this->key['private'], ['aud' => 'another-app']))->assertNotFound();

    expect(MessageHandler::$messages)->toBeEmpty();
});

it('answers an adaptive card invoke with an invoke response', function (): void {
    Queue::fake();

    $activity = ['type' => 'invoke', 'name' => 'adaptiveCard/action'] + payload('card-submit');

    deliver($activity)->assertOk()->assertExactJson([
        'statusCode' => 200,
        'type' => 'application/vnd.microsoft.activity.message',
        'value' => 'OK',
    ]);

    Queue::assertPushed(HandleInboundEvent::class);
});

it('declines invokes it does not implement', function (): void {
    Queue::fake();

    deliver(['type' => 'invoke', 'name' => 'task/fetch'] + payload('card-submit'))->assertStatus(501);

    Queue::assertNothingPushed();
});

it('leaves non-POST requests to the webhook controller', function (): void {
    $this->getJson('/converse/demo/teams', ['Authorization' => 'Bearer '.jwt($this->key['private'])])->assertNotFound();

    expect(Converse::connection('teams')->createInlineResponse(Request::create('/converse/demo/teams', 'GET')))->toBeNull();
});
