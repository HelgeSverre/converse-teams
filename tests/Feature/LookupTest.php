<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\Exceptions\DriverRequestException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Thread;

const TEAMS_TEAM = '19:efa9296d959346209fea44151c742e73@thread.skype';
const TEAMS_CHANNEL = '19:3629591d4b774aa08cb0887902eee7c1@thread.skype';
const TEAMS_USER = '29:1I9Is_Sx0O-Iy2rQ7Xz1lcaPKlO9eqmBRTBuW6XzkFtcjqxTjPaCMij8BVMdBcL9L_RwWNJyAHFQb0TRzXgyQvA';
const TEAMS_USER_OBJECT = 'c33aafc4-646d-4543-9d4c-abd28e4d2110';

beforeEach(function (): void {
    $this->driver = Converse::connection('teams');
});

function seeChannelMessage(): void
{
    iterator_to_array(test()->driver->events(payload('channel-message')), false);
}

function teamRoutes(array $routes = []): array
{
    return $routes + [
        '/v3/teams/'.TEAMS_TEAM.'/conversations' => ['conversations' => [
            ['id' => TEAMS_TEAM, 'name' => null, 'type' => 'standard'],
            ['id' => TEAMS_CHANNEL, 'name' => 'Releases', 'type' => 'standard'],
            'broken',
        ]],
        '/v3/teams/'.TEAMS_TEAM => ['id' => TEAMS_TEAM, 'name' => 'Engineering', 'aadGroupId' => 'group-1'],
    ];
}

it('cannot look up a user it has never seen', function (): void {
    Http::fake();

    expect($this->driver->getUser('29:stranger'))->toBeNull();

    Http::assertNothingSent();
});

it('looks up a user in the conversation they were last seen in', function (string $id): void {
    seeChannelMessage();
    seeChannelMessage();

    fakeRoutes(['/members/'.$id => ['id' => TEAMS_USER, 'name' => 'Megan Bowen', 'userPrincipalName' => 'megan@contoso.com', 'aadObjectId' => TEAMS_USER_OBJECT]]);

    $user = $this->driver->getUser($id);

    expect($user->id())->toBe(TEAMS_USER)
        ->and($user->name())->toBe('Megan Bowen')
        ->and($user->username())->toBe('megan@contoso.com');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://smba.trafficmanager.net/amer/v3/conversations/'.TEAMS_CHANNEL.'/members/'.$id);
})->with([TEAMS_USER, TEAMS_USER_OBJECT]);

it('falls back to the email and the requested id of a sparse member', function (): void {
    seeChannelMessage();
    fakeRoutes(['/members/' => ['email' => 'megan@contoso.com']]);

    $user = $this->driver->getUser(TEAMS_USER);

    expect($user->id())->toBe(TEAMS_USER)
        ->and($user->name())->toBeNull()
        ->and($user->username())->toBe('megan@contoso.com');
});

it('treats a member Teams no longer knows as missing', function (): void {
    seeChannelMessage();
    fakeRoutes([]);

    expect($this->driver->getUser(TEAMS_USER))->toBeNull();
});

it('reports other member lookup failures', function (): void {
    seeChannelMessage();
    fakeRoutes(['/members/' => Http::response(['error' => ['code' => 'ServiceError']], 500)]);

    $this->driver->getUser(TEAMS_USER);
})->throws(DriverRequestException::class, 'ServiceError');

it('describes chats without calling Teams', function (): void {
    Http::fake();

    $payload = payload('personal-message');
    iterator_to_array($this->driver->events($payload), false);

    $chat = $this->driver->getChannel($payload['conversation']['id']);
    $unknown = $this->driver->getChannel('19:unknown@thread.v2');

    expect($chat->isDirectMessage())->toBeTrue()
        ->and($chat->name())->toBeNull()
        ->and($unknown->id())->toBe('19:unknown@thread.v2')
        ->and($unknown->isDirectMessage())->toBeNull();

    Http::assertNothingSent();
});

it('names a channel from its team', function (): void {
    seeChannelMessage();
    fakeRoutes(teamRoutes());

    $channel = $this->driver->getChannel(TEAMS_CHANNEL);

    expect($channel->name())->toBe('Releases')
        ->and($channel->isDirectMessage())->toBeFalse();

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://smba.trafficmanager.net/amer/v3/teams/'.TEAMS_TEAM.'/conversations');
});

it('leaves a channel unnamed when its team does not list it', function (): void {
    seeChannelMessage();
    fakeRoutes(['/v3/teams/' => ['conversations' => []]]);

    expect($this->driver->getChannel(TEAMS_CHANNEL)->name())->toBeNull();
});

it('finds a channel by name in the teams it has heard from', function (string $name, string $id, string $found): void {
    seeChannelMessage();
    seeChannelMessage();
    fakeRoutes(teamRoutes());

    $channel = $this->driver->findChannel($name);

    expect($channel->id())->toBe($id)
        ->and($channel->name())->toBe($found)
        ->and($channel->isDirectMessage())->toBeFalse();
})->with([
    ['releases', TEAMS_CHANNEL, 'Releases'],
    ['#Releases', TEAMS_CHANNEL, 'Releases'],
    ['General', TEAMS_TEAM, 'General'],
    ['Engineering / General', TEAMS_TEAM, 'General'],
]);

it('finds no channel it cannot see', function (string $name): void {
    seeChannelMessage();
    fakeRoutes(teamRoutes());

    expect($this->driver->findChannel($name))->toBeNull();
})->with(['missing', 'Marketing/General']);

it('finds no channel before any team has been heard from', function (): void {
    Http::fake();

    expect($this->driver->findChannel('General'))->toBeNull();

    Http::assertNothingSent();
});

it('sends to a found channel through the service URL of its team', function (): void {
    seeChannelMessage();
    fakeRoutes(teamRoutes(['/activities' => ['id' => '1']]));

    $channel = $this->driver->findChannel('General');

    $this->driver->sendMessage(new Thread('teams', $channel->id()), 'Hi');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://smba.trafficmanager.net/amer/v3/conversations/'.TEAMS_TEAM.'/activities');
});
