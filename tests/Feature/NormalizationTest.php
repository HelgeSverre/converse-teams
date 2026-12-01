<?php

declare(strict_types=1);

use HelgeSverre\ConverseTeams\TeamsDriver;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\MessageDeleted;
use Laravel\Converse\BotEvents\MessageUpdated;
use Laravel\Converse\BotEvents\Reaction;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Thread;

beforeEach(function (): void {
    $this->driver = Converse::connection('teams');
});

function events(array $payload): array
{
    return iterator_to_array(test()->driver->events($payload), false);
}

it('normalizes a personal chat message into a direct message event', function (): void {
    [$event] = events(payload('personal-message'));

    expect($event)->toBeInstanceOf(Message::class)
        ->and($event->text())->toBe('Hello Teams TestAgent.')
        ->and($event->isDirectMessage())->toBeTrue()
        ->and($event->isMention())->toBeFalse()
        ->and($event->user()->id())->toBe('29:1XJKJMvc5GBtc2JwZq0oj8tHZmzrQgFmB39ATiQWA85gQtHieVkKilBZ9XHoq9j7Zaqt7CZ-NJWi7me2kHTL3Bw')
        ->and($event->user()->name())->toBe('Megan Bowen')
        ->and($event->user()->isBot())->toBeFalse()
        ->and($event->user()->isSelf())->toBeFalse()
        ->and($event->thread()->channel()->id())->toBe('a:17I0kl9EkpE1O9PH5TWrzrLNwnWWcfrU7QZjKR0WSfOpzbfcAg2IaydGElSo10tVr4C7Fc6GtieTJX663WuJCc1uA83n4CSrHSgGBj5XNYLcVlJAs2ZX8DbYBPck201w-')
        ->and($event->thread()->id())->toBeNull()
        ->and($event->id())->toBe('1485983408511')
        ->and($event->eventId())->toBe('1485983408511')
        ->and($event->sentAt()->toIso8601ZuluString('millisecond'))->toBe('2017-02-01T21:10:07.437Z');
});

it('keeps personal chat thread keys within the thread column', function (): void {
    [$event] = events(payload('personal-message'));

    expect(strlen($event->thread()->externalId()))->toBeLessThan(255);
});

it('maps a channel message onto the channel and its reply chain', function (): void {
    [$event] = events(payload('channel-message'));

    expect($event)->toBeInstanceOf(Message::class)
        ->and($event->isDirectMessage())->toBeFalse()
        ->and($event->thread()->channel()->id())->toBe('19:3629591d4b774aa08cb0887902eee7c1@thread.skype')
        ->and($event->thread()->id())->toBe('1575667808184');
});

it('prefers the reply chain id over the conversation id', function (): void {
    $payload = payload('channel-message');
    $payload['id'] = '1575667809999';
    $payload['channelData']['replyChain'] = ['id' => '1575667800000'];

    [$event] = events($payload);

    expect($event->thread()->id())->toBe('1575667800000')
        ->and($event->id())->toBe('1575667809999');
});

it('falls back to the conversation id when channel data names no channel', function (): void {
    $payload = payload('channel-message');
    unset($payload['channelData']['channel']);

    [$event] = events($payload);

    expect($event->thread()->channel()->id())->toBe('19:3629591d4b774aa08cb0887902eee7c1@thread.skype')
        ->and($event->thread()->id())->toBe('1575667808184');
});

it('uses the message itself as the thread root when nothing else identifies one', function (): void {
    $payload = payload('channel-message');
    $payload['conversation']['id'] = '19:3629591d4b774aa08cb0887902eee7c1@thread.skype';

    [$event] = events($payload);

    expect($event->thread()->id())->toBe('1575667808184');
});

it('uses the chat id for group chats', function (): void {
    $payload = payload('personal-message');
    $payload['conversation'] = ['conversationType' => 'groupChat', 'id' => '19:meeting@thread.v2;messageid=1'];
    $payload['channelData']['chat'] = ['id' => '19:meeting@thread.v2'];

    [$event] = events($payload);

    expect($event->thread()->channel()->id())->toBe('19:meeting@thread.v2')
        ->and($event->thread()->id())->toBeNull()
        ->and($event->isDirectMessage())->toBeFalse();
});

it('strips the bot mention and keeps other mentions readable', function (): void {
    [$event] = events(payload('channel-message'));

    expect($event->isMention())->toBeTrue()
        ->and($event->text())->toBe('summarize what @Pranav Smith said');
});

it('strips mentions that carry no text of their own', function (): void {
    $payload = payload('channel-message');
    unset($payload['entities'][0]['text'], $payload['entities'][1]['text']);

    [$event] = events($payload);

    expect($event->text())->toBe('summarize what @Pranav Smith said');
});

it('recognizes the bot by its app id when the recipient is missing', function (): void {
    $payload = payload('channel-message');
    unset($payload['recipient']);

    [$event] = events($payload);

    expect($event->isMention())->toBeTrue();
});

it('flags messages sent by the bot itself', function (): void {
    $payload = payload('personal-message');
    $payload['from'] = ['id' => '28:'.TEAMS_APP_ID, 'name' => 'Teams TestAgent'];

    [$event] = events($payload);

    expect($event->user()->isSelf())->toBeTrue()
        ->and($event->user()->isBot())->toBeTrue();
});

it('normalizes configured commands into command events', function (string $text, string $arguments): void {
    $payload = payload('personal-message');
    $payload['text'] = $text;

    $driver = new TeamsDriver(['name' => 'teams', 'driver' => 'teams', 'app_id' => TEAMS_APP_ID, 'commands' => ['Summarize']]);

    [$event] = iterator_to_array($driver->events($payload), false);

    expect($event)->toBeInstanceOf(Command::class)
        ->and($event->name())->toBe('summarize')
        ->and($event->text())->toBe($arguments)
        ->and($event->eventId())->toBe('1485983408511')
        ->and($event->isDirectMessage())->toBeTrue();
})->with([
    ['summarize', ''],
    ['/summarize the last hour ', 'the last hour'],
]);

it('treats unknown commands as ordinary messages', function (): void {
    $payload = payload('personal-message');
    $payload['text'] = '/unknown';

    [$event] = events($payload);

    expect($event)->toBeInstanceOf(Message::class);
});

it('normalizes an edit into a message updated event', function (): void {
    [$event] = events(payload('message-update'));

    expect($event)->toBeInstanceOf(MessageUpdated::class)
        ->and($event->message()->text())->toBe('Edited text')
        ->and($event->message()->id())->toBe('1666977568748')
        ->and($event->message()->editedAt()?->getTimestamp())->toBe(1666977579)
        ->and($event->eventId())->toBe('edited:1666977568748:2022-10-28T17:19:39.4615413Z');
});

it('ignores message updates that are not edits', function (): void {
    $payload = payload('message-update');
    $payload['channelData']['eventType'] = 'undeleteMessage';

    expect(events($payload))->toBeEmpty();
});

it('normalizes a soft delete into a message deleted event', function (): void {
    [$event] = events(payload('message-delete'));

    expect($event)->toBeInstanceOf(MessageDeleted::class)
        ->and($event->messageId())->toBe('1666977568748')
        ->and($event->eventId())->toBe('deleted:1666977568748')
        ->and($event->isDirectMessage())->toBeTrue()
        ->and($event->user()->name())->toBe('Alex Wilber');
});

it('normalizes added and removed reactions', function (): void {
    $payload = payload('reaction');
    $payload['reactionsRemoved'] = [['type' => 'custom_reaction']];

    [$added, $removed] = events($payload);

    expect($added)->toBeInstanceOf(Reaction::class)
        ->and($added->emoji())->toBe('👍')
        ->and($added->isAdded())->toBeTrue()
        ->and($added->messageId())->toBe('1575667808184')
        ->and($added->eventId())->toBe('f:9f78d1f3:added:like')
        ->and($added->thread()->channel()->id())->toBe('19:3629591d4b774aa08cb0887902eee7c1@thread.skype')
        ->and($added->thread()->id())->toBe('1575667808184')
        ->and($removed->emoji())->toBe('custom_reaction')
        ->and($removed->isAdded())->toBeFalse()
        ->and($removed->eventId())->toBe('f:9f78d1f3:removed:custom_reaction');
});

it('normalizes a submitted card button into an action event', function (): void {
    [$event] = events(payload('card-submit'));

    expect($event)->toBeInstanceOf(Action::class)
        ->and($event->actionId())->toBe('approve')
        ->and($event->value())->toBe('42')
        ->and($event->messageId())->toBe('1575667808500')
        ->and($event->eventId())->toBe('1575667809000')
        ->and($event->thread()->id())->toBe('1575667808184')
        ->and($event->user()->name())->toBe('Megan Bowen');
});

it('reads the chosen option of a submitted select', function (): void {
    $payload = payload('card-submit');
    $payload['value'] = ['converse' => ['select' => 'priority'], 'priority' => 'high'];
    unset($payload['replyToId']);

    [$event] = events($payload);

    expect($event->actionId())->toBe('priority')
        ->and($event->value())->toBe('high')
        ->and($event->messageId())->toBeNull();
});

it('normalizes an adaptive card invoke into an action event', function (): void {
    $payload = payload('card-submit');
    $payload['type'] = 'invoke';
    $payload['name'] = 'adaptiveCard/action';
    $payload['value'] = ['action' => ['type' => 'Action.Execute', 'data' => ['converse' => ['id' => 'approve']]]];

    [$event] = events($payload);

    expect($event)->toBeInstanceOf(Action::class)
        ->and($event->actionId())->toBe('approve')
        ->and($event->value())->toBeNull();
});

it('ignores invokes it does not understand', function (): void {
    $payload = payload('card-submit');
    $payload['type'] = 'invoke';
    $payload['name'] = 'task/fetch';

    expect(events($payload))->toBeEmpty();
});

it('ignores activities without events or a conversation', function (): void {
    expect(events(['type' => 'conversationUpdate'] + payload('personal-message')))->toBeEmpty()
        ->and(events(['type' => 'message', 'text' => 'Hello']))->toBeEmpty();
});

it('remembers the service URL of a conversation for later sends', function (): void {
    fakeConnector();

    $payload = payload('personal-message');
    $payload['serviceUrl'] = 'https://smba.trafficmanager.net/emea/';

    events($payload);
    events($payload);

    $this->driver->sendMessage(new Thread('teams', $payload['conversation']['id']), 'Hi');
    $this->driver->sendMessage(new Thread('teams', 'unknown'), 'Hi');

    Http::assertSent(fn ($request): bool => str_starts_with($request->url(), 'https://smba.trafficmanager.net/emea/v3/conversations/a:17I0'));
    Http::assertSent(fn ($request): bool => $request->url() === 'https://smba.trafficmanager.net/teams/v3/conversations/unknown/activities');
});
