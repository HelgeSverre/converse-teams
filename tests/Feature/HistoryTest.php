<?php

declare(strict_types=1);

use HelgeSverre\ConverseTeams\TeamsDriver;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Thread;

const GRAPH_TEAM = '19:efa9296d959346209fea44151c742e73@thread.skype';
const GRAPH_CHANNEL = '19:3629591d4b774aa08cb0887902eee7c1@thread.skype';
const GRAPH_ROOT = '1575667808184';
const GRAPH_MESSAGES = 'graph.microsoft.com/v1.0/teams/group-1/channels/'.GRAPH_CHANNEL.'/messages';

beforeEach(function (): void {
    $this->driver = new TeamsDriver(['name' => 'teams', 'graph' => true] + config('converse.connections.teams'));
    $this->thread = new Thread('teams', GRAPH_CHANNEL, GRAPH_ROOT);
});

function seeChannel(array $channelData = []): void
{
    $payload = payload('channel-message');
    $payload['channelData'] = array_replace_recursive($payload['channelData'], $channelData);

    iterator_to_array(test()->driver->events($payload), false);
}

function chatMessage(string $id, string $created, array $overrides = []): array
{
    return $overrides + [
        'id' => $id,
        'messageType' => 'message',
        'createdDateTime' => $created,
        'lastEditedDateTime' => null,
        'deletedDateTime' => null,
        'from' => ['application' => null, 'user' => ['id' => 'c33aafc4-646d-4543-9d4c-abd28e4d2110', 'displayName' => 'Megan Bowen']],
        'body' => ['contentType' => 'text', 'content' => "Message {$id}"],
        'mentions' => [],
    ];
}

function history(?int $limit = null, ?string $cursor = null, ?Thread $thread = null): array
{
    return collect(test()->driver->listMessages($thread ?? test()->thread, $limit, $cursor))->values()->all();
}

it('leaves history to the stored transcript until Graph is enabled', function (): void {
    Http::fake();

    expect(Converse::connection('teams')->listMessages($this->thread))->toBe([]);

    Http::assertNothingSent();
});

it('lists a channel thread newest first', function (): void {
    seeChannel(['team' => ['aadGroupId' => 'group-1']]);

    fakeRoutes([
        GRAPH_MESSAGES.'/'.GRAPH_ROOT.'/replies' => ['value' => [
            chatMessage('3', '2026-01-01T10:02:00.5Z', [
                'lastEditedDateTime' => '2026-01-01T10:05:00Z',
                'from' => ['application' => ['id' => TEAMS_APP_ID, 'displayName' => 'Teams TestAgent'], 'user' => null],
                'body' => ['contentType' => 'html', 'content' => '<p>Done &amp; <b>shipped</b>, <at id="0">Megan Bowen</at><br>See you</p>'],
            ]),
            chatMessage('2', '2026-01-01T10:01:00Z', [
                'from' => null,
                'mentions' => [['id' => 0, 'mentioned' => ['application' => ['id' => TEAMS_APP_ID]]]],
            ]),
            chatMessage('9', '2026-01-01T10:03:00Z', ['messageType' => 'systemEventMessage']),
            chatMessage('8', '2026-01-01T10:04:00Z', ['deletedDateTime' => '2026-01-01T10:06:00Z']),
            'broken',
        ]],
        GRAPH_MESSAGES.'/'.GRAPH_ROOT => chatMessage(GRAPH_ROOT, '2026-01-01T10:00:00Z'),
    ]);

    [$bot, $anonymous, $root] = history();

    expect(history())->toHaveCount(3)
        ->and($bot->id())->toBe('3')
        ->and($bot->text())->toBe("Done & shipped, @Megan Bowen\nSee you")
        ->and($bot->user()->id())->toBe('28:'.TEAMS_APP_ID)
        ->and($bot->user()->isSelf())->toBeTrue()
        ->and($bot->user()->isBot())->toBeTrue()
        ->and($bot->editedAt()->toIso8601String())->toBe('2026-01-01T10:05:00+00:00')
        ->and($bot->isMention())->toBeFalse()
        ->and($anonymous->user()->isAnonymous())->toBeTrue()
        ->and($anonymous->isMention())->toBeTrue()
        ->and($anonymous->editedAt())->toBeNull()
        ->and($root->id())->toBe(GRAPH_ROOT)
        ->and($root->text())->toBe('Message '.GRAPH_ROOT)
        ->and($root->user()->id())->toBe('29:1I9Is_Sx0O-Iy2rQ7Xz1lcaPKlO9eqmBRTBuW6XzkFtcjqxTjPaCMij8BVMdBcL9L_RwWNJyAHFQb0TRzXgyQvA')
        ->and($root->user()->name())->toBe('Megan Bowen')
        ->and($root->sentAt()->toIso8601String())->toBe('2026-01-01T10:00:00+00:00')
        ->and($root->thread())->toBe($this->thread);

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'graph.microsoft.com') && $request->hasHeader('Authorization', 'Bearer graph-token'));
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'login.microsoftonline.com') && $request['scope'] === 'https://graph.microsoft.com/.default');
});

it('follows Graph pages up to the limit and pages on from a cursor', function (): void {
    seeChannel(['team' => ['aadGroupId' => 'group-1']]);

    fakeRoutes([
        GRAPH_MESSAGES.'?$skiptoken=2' => ['value' => [chatMessage('1', '2026-01-01T10:01:00Z')], '@odata.nextLink' => 'https://evil.test/v1.0/more'],
        GRAPH_MESSAGES.'?$top=50' => [
            'value' => [chatMessage('3', '2026-01-01T10:03:00Z'), chatMessage('2', '2026-01-01T10:02:00Z')],
            '@odata.nextLink' => 'https://'.GRAPH_MESSAGES.'?$skiptoken=2',
        ],
    ]);

    $channel = $this->thread->forChannel();

    expect(array_map(fn ($message) => $message->id(), history(thread: $channel)))->toBe(['3', '2', '1'])
        ->and(array_map(fn ($message) => $message->id(), history(2, thread: $channel)))->toBe(['3', '2'])
        ->and(array_map(fn ($message) => $message->id(), history(cursor: '3', thread: $channel)))->toBe(['2', '1'])
        ->and(history(cursor: 'unknown', thread: $channel))->toBeEmpty()
        ->and(history(cursor: '', thread: $channel))->toHaveCount(3);

    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'evil.test'));
});

it('stops reading once it holds the most messages Converse asks for', function (): void {
    seeChannel(['team' => ['aadGroupId' => 'group-1']]);

    $page = array_map(fn (int $index): array => chatMessage((string) $index, '2026-01-01T10:00:00Z'), range(1, 50));

    fakeRoutes([GRAPH_MESSAGES => ['value' => $page, '@odata.nextLink' => 'https://'.GRAPH_MESSAGES.'?$skiptoken=next']]);

    expect(history(thread: $this->thread->forChannel()))->toHaveCount(500);

    Http::assertSentCount(11);
});

it('asks Teams for the group of a team it only knows by thread id', function (): void {
    seeChannel();

    fakeRoutes([
        '/v3/teams/'.GRAPH_TEAM => ['id' => GRAPH_TEAM, 'aadGroupId' => 'group-1'],
        GRAPH_MESSAGES => ['value' => [chatMessage('1', '2026-01-01T10:00:00Z')]],
    ]);

    history(thread: $this->thread->forChannel());
    history(thread: $this->thread->forChannel());

    Http::assertSentCount(5);
});

it('lists nothing for conversations Graph cannot address', function (Thread $thread): void {
    seeChannel();
    fakeRoutes(['/v3/teams/' => ['id' => GRAPH_TEAM]]);

    expect(history(thread: $thread))->toBeEmpty();

    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'graph.microsoft.com'));
})->with([
    'a team without a group' => [fn (): Thread => new Thread('teams', GRAPH_CHANNEL)],
    'a personal chat known by its bot id' => [fn (): Thread => new Thread('teams', 'a:17I0kl8EkpE1O9PH5TWrzrLNwnWWcfrU7QZjKR0WSfOpzbfcAg2IaydGElSo10tVr4C7Fc6GtieTJX663WuJCc1uA83n4CSrHSgGBj5XNYLcVlJAs2ZX8DbYBPck201w-', directMessage: true)],
    'a thread in an unknown channel' => [fn (): Thread => new Thread('teams', '19:unknown@thread.tacv2', '1')],
]);

it('lists a chat by its chat id', function (): void {
    fakeRoutes(['graph.microsoft.com/v1.0/chats/19:chat@thread.v2/messages' => ['value' => [chatMessage('1', '2026-01-01T10:00:00Z')]]]);

    [$message] = history(thread: new Thread('teams', '19:chat@thread.v2'));

    expect($message->user()->id())->toBe('c33aafc4-646d-4543-9d4c-abd28e4d2110')
        ->and($message->isDirectMessage())->toBeFalse();
});

it('finds a user by email, sign-in name or display name', function (): void {
    fakeRoutes(['graph.microsoft.com/v1.0/users' => ['value' => [['id' => 'c33aafc4', 'displayName' => "Megan O'Brien", 'userPrincipalName' => 'megan@contoso.com']]]]);

    $user = $this->driver->findUser("@Megan O'Brien");

    expect($user->id())->toBe('c33aafc4')
        ->and($user->name())->toBe("Megan O'Brien")
        ->and($user->username())->toBe('megan@contoso.com');

    Http::assertSent(fn (Request $request): bool => str_contains(urldecode($request->url()), "\$filter=mail eq 'Megan O''Brien' or userPrincipalName eq 'Megan O''Brien' or displayName eq 'Megan O''Brien'"));
});

it('finds no user Graph does not return', function (): void {
    fakeRoutes(['graph.microsoft.com/v1.0/users' => ['value' => []]]);

    expect($this->driver->findUser('nobody@contoso.com'))->toBeNull();
});

it('finds no user until Graph is enabled', function (): void {
    Http::fake();

    expect(Converse::connection('teams')->findUser('megan@contoso.com'))->toBeNull();

    Http::assertNothingSent();
});
