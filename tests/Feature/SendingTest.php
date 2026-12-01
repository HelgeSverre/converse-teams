<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Enums\Emoji;
use Laravel\Converse\Enums\ThreadStatus;
use Laravel\Converse\Exceptions\DriverRequestException;
use Laravel\Converse\Exceptions\RateLimitedException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Markdown;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

beforeEach(function (): void {
    $this->driver = Converse::connection('teams');
    $this->chat = new Thread('teams', 'a:chat', directMessage: true);
    $this->channel = new Thread('teams', '19:channel@thread.tacv2', '1700000000000');
});

function connectorRequests(): array
{
    return Http::recorded(fn (Request $request): bool => str_contains($request->url(), '/v3/'))
        ->map(fn (array $pair): Request => $pair[0])
        ->values()
        ->all();
}

it('sends plain strings as plain text', function (): void {
    fakeConnector();

    $sent = $this->driver->sendMessage($this->chat, 'Hello **there**.');

    [$request] = connectorRequests();

    expect($sent->id())->toBe('1700000000001')
        ->and($request->method())->toBe('POST')
        ->and($request->url())->toBe('https://smba.trafficmanager.net/teams/v3/conversations/a:chat/activities')
        ->and($request->hasHeader('Authorization', 'Bearer connector-token'))->toBeTrue()
        ->and($request->data())->toBe(['type' => 'message', 'text' => 'Hello **there**.', 'textFormat' => 'plain']);
});

it('sends markdown as extended markdown', function (): void {
    fakeConnector();

    $this->driver->sendMessage($this->chat, Markdown::make("| a | b |\n| - | - |"));

    expect(connectorRequests()[0]->data())->toBe(['type' => 'message', 'text' => "| a | b |\n| - | - |", 'textFormat' => 'extendedmarkdown']);
});

it('replies inside the reply chain of a channel thread', function (): void {
    fakeConnector();

    $this->driver->sendMessage($this->channel, 'Hi');
    $this->driver->sendMessage($this->channel->forChannel(), 'Hi');

    [$reply, $post] = connectorRequests();

    expect($reply->url())->toBe('https://smba.trafficmanager.net/teams/v3/conversations/19:channel@thread.tacv2;messageid=1700000000000/activities')
        ->and($post->url())->toBe('https://smba.trafficmanager.net/teams/v3/conversations/19:channel@thread.tacv2/activities');
});

it('turns mentions into mention entities', function (): void {
    fakeConnector();

    $megan = new User('29:megan', 'Megan <Bowen>');

    expect((string) $this->driver->mention('29:someone'))->toBe('<at id="29:someone">29:someone</at>');

    $this->driver->sendMessage($this->chat, Markdown::make('Hello '.$this->driver->mention($megan).'!'));

    expect(connectorRequests()[0]->data())->toBe([
        'type' => 'message',
        'text' => 'Hello <at>Megan &lt;Bowen&gt;</at>!',
        'textFormat' => 'markdown',
        'entities' => [[
            'type' => 'mention',
            'text' => '<at>Megan &lt;Bowen&gt;</at>',
            'mentioned' => ['id' => '29:megan', 'name' => 'Megan <Bowen>'],
        ]],
    ]);
});

it('sends cards as adaptive card attachments', function (): void {
    fakeConnector();

    $this->driver->sendMessage($this->chat, Card::make('Deploy')->add(Actions::make(Button::make('go')->withLabel('Go'))));

    $data = connectorRequests()[0]->data();

    expect($data['type'])->toBe('message')
        ->and($data)->not->toHaveKey('text')
        ->and($data['attachments'][0]['contentType'])->toBe('application/vnd.microsoft.card.adaptive')
        ->and($data['attachments'][0]['content']['type'])->toBe('AdaptiveCard');
});

it('edits and deletes messages', function (): void {
    fakeConnector();

    $edited = $this->driver->editMessage($this->channel, '1700000000005', 'Updated');
    $this->driver->deleteMessage($this->channel, '1700000000005');

    [$put, $delete] = connectorRequests();

    expect($edited->id())->toBe('1700000000005')
        ->and($put->method())->toBe('PUT')
        ->and($put->url())->toBe('https://smba.trafficmanager.net/teams/v3/conversations/19:channel@thread.tacv2;messageid=1700000000000/activities/1700000000005')
        ->and($put['text'])->toBe('Updated')
        ->and($delete->method())->toBe('DELETE')
        ->and($delete->url())->toBe($put->url())
        ->and($delete->body())->toBe('');
});

it('adds and removes reactions by their Teams reaction id', function (): void {
    fakeConnector();

    $this->driver->addReaction($this->chat, '5', Emoji::ThumbsUp);
    $this->driver->addReaction($this->chat, '5', 'eyes');
    $this->driver->removeReaction($this->chat, '5', '1f44b_wavinghand-tone1');

    [$like, $eyes, $custom] = connectorRequests();

    expect($like->method())->toBe('PUT')
        ->and($like->url())->toBe('https://smba.trafficmanager.net/teams/v3/conversations/a:chat/activities/5/reactions/like')
        ->and($like->body())->toBe('')
        ->and($eyes->url())->toEndWith('/reactions/1f440_eyes')
        ->and($custom->method())->toBe('DELETE')
        ->and($custom->url())->toEndWith('/reactions/1f44b_wavinghand-tone1');
});

it('sends ephemeral messages as targeted messages', function (): void {
    fakeConnector();

    $this->driver->sendEphemeralMessage($this->channel, 'Only you', new User('29:megan', 'Megan'));

    [$request] = connectorRequests();

    expect($request->url())->toBe('https://smba.trafficmanager.net/teams/v3/conversations/19:channel@thread.tacv2;messageid=1700000000000/activities?isTargetedActivity=true')
        ->and($request['text'])->toBe('Only you')
        ->and($request['recipient'])->toBe(['id' => '29:megan', 'name' => 'Megan', 'isTargeted' => true]);
});

it('sends ephemeral messages in a personal chat as ordinary messages', function (): void {
    fakeConnector();

    $this->driver->sendEphemeralMessage($this->chat, 'Only you', new User('29:megan'));

    [$request] = connectorRequests();

    expect($request->url())->toBe('https://smba.trafficmanager.net/teams/v3/conversations/a:chat/activities')
        ->and($request->data())->not->toHaveKey('recipient');
});

it('sends a typing activity as its status and ignores idle', function (): void {
    fakeConnector();

    $this->driver->updateStatus($this->chat);
    $this->driver->updateStatus($this->chat, ThreadStatus::Idle);

    expect(connectorRequests())->toHaveCount(1)
        ->and(connectorRequests()[0]->data())->toBe(['type' => 'typing']);
});

it('opens a direct message through the default service URL', function (): void {
    fakeConnector(['smba.trafficmanager.net/teams/v3/conversations' => Http::response(['id' => 'a:new-chat'])]);

    $thread = $this->driver->openDirectMessage('29:megan');

    [$request] = connectorRequests();

    expect($thread->channel()->id())->toBe('a:new-chat')
        ->and($thread->isDirectMessage())->toBeTrue()
        ->and($request->url())->toBe('https://smba.trafficmanager.net/teams/v3/conversations')
        ->and($request->data())->toBe([
            'members' => [['id' => '29:megan']],
            'tenantId' => TEAMS_TENANT_ID,
            'channelData' => ['tenant' => ['id' => TEAMS_TENANT_ID]],
        ]);
});

it('requests a connector token once and caches it', function (): void {
    fakeConnector();

    $this->driver->sendMessage($this->chat, 'One');
    $this->driver->sendMessage($this->chat, 'Two');

    $tokens = Http::recorded(fn (Request $request): bool => str_contains($request->url(), 'login.microsoftonline.com'));

    expect($tokens)->toHaveCount(1)
        ->and($tokens[0][0]->url())->toBe('https://login.microsoftonline.com/'.TEAMS_TENANT_ID.'/oauth2/v2.0/token')
        ->and($tokens[0][0]->data())->toBe([
            'grant_type' => 'client_credentials',
            'client_id' => TEAMS_APP_ID,
            'client_secret' => 'test-secret',
            'scope' => 'https://api.botframework.com/.default',
        ]);
});

it('fails when Microsoft rejects the credentials', function (): void {
    Http::fake(['login.microsoftonline.com/*' => Http::response(['error' => 'invalid_client'], 401)]);

    expect(fn () => $this->driver->sendMessage($this->chat, 'Hi'))
        ->toThrow(DriverRequestException::class, 'Teams token request failed with status [401] and error [invalid_client].');
});

it('reports connector errors with their message', function (): void {
    fakeConnector(['smba.trafficmanager.net/*' => Http::response(['error' => ['code' => 'ConversationNotFound', 'message' => 'Conversation not found.']], 404)]);

    expect(fn () => $this->driver->sendMessage($this->chat, 'Hi'))
        ->toThrow(DriverRequestException::class, 'Teams API call [POST conversations/a:chat/activities] failed with status [404] and error [Conversation not found.].');
});

it('raises a rate limit that is too long to wait out', function (): void {
    fakeConnector(['smba.trafficmanager.net/*' => Http::response(['error' => ['code' => 'Throttled']], 429, ['Retry-After' => '120'])]);

    try {
        $this->driver->sendMessage($this->chat, 'Hi');
    } catch (RateLimitedException $rateLimitedException) {
        expect($rateLimitedException->retryAfter())->toBe(120)
            ->and($rateLimitedException->getMessage())->toContain('error [Throttled]');

        return;
    }

    $this->fail('Expected a rate limit exception.');
});

it('falls back to a default delay when a rate limit names none', function (): void {
    fakeConnector(['smba.trafficmanager.net/*' => Http::response(status: 429)]);

    try {
        $this->driver->sendMessage($this->chat, 'Hi');
    } catch (RateLimitedException $rateLimitedException) {
        expect($rateLimitedException->retryAfter())->toBe(60)
            ->and($rateLimitedException->getMessage())->toContain('error [unknown error]');

        return;
    }

    $this->fail('Expected a rate limit exception.');
});
