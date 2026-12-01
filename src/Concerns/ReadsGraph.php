<?php

declare(strict_types=1);

namespace HelgeSverre\ConverseTeams\Concerns;

use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Str;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

/** @see https://learn.microsoft.com/graph/api/resources/chatmessage */
trait ReadsGraph
{
    protected const string GRAPH = 'https://graph.microsoft.com';

    protected const int GRAPH_PAGE = 50;

    /**
     * @return iterable<int, Message>
     */
    public function listMessages(Thread $thread, ?int $limit = null, ?string $cursor = null): iterable
    {
        $limit = $limit === null ? static::MAX_MESSAGES : max(1, min($limit, static::MAX_MESSAGES));
        $path = $this->usesGraph() ? $this->messagesPath($thread) : null;

        if ($path === null) {
            return [];
        }

        return LazyCollection::make(function () use ($thread, $path, $limit, $cursor): Generator {
            $messages = collect($this->graphMessages($thread, $path))
                ->filter(fn (array $message): bool => ($message['messageType'] ?? null) === 'message' && ($message['deletedDateTime'] ?? null) === null)
                ->sortByDesc(fn (array $message): int => (int) CarbonImmutable::parse((string) ($message['createdDateTime'] ?? 'now'))->getPreciseTimestamp(3))
                ->values();

            if ($cursor !== null && $cursor !== '') {
                $position = $messages->search(fn (array $message): bool => (string) ($message['id'] ?? '') === $cursor);
                $messages = $position === false ? collect() : $messages->slice((int) $position + 1);
            }

            yield from $messages->take($limit)->map(fn (array $message): Message => $this->graphMessage($message, $thread))->values();
        });
    }

    /** @see https://learn.microsoft.com/graph/api/user-list */
    public function findUser(string $username): ?User
    {
        if (! $this->usesGraph()) {
            return null;
        }

        $value = str_replace("'", "''", Str::ltrim($username, '@'));

        $found = $this->graph('users', [
            '$filter' => "mail eq '{$value}' or userPrincipalName eq '{$value}' or displayName eq '{$value}'",
            '$select' => 'id,displayName,userPrincipalName',
            '$top' => '1',
        ])['value'][0] ?? null;

        return is_array($found) && ($found['id'] ?? '') !== ''
            ? new User((string) $found['id'], $found['displayName'] ?? null, $found['userPrincipalName'] ?? null)
            : null;
    }

    protected function usesGraph(): bool
    {
        return (bool) ($this->config['graph'] ?? false);
    }

    protected function messagesPath(Thread $thread): ?string
    {
        $channel = $thread->channel()->id();
        $context = $this->context($channel);

        if (! is_string($context['team'] ?? null)) {
            return $thread->id() === null && Str::startsWith($channel, '19:') ? "chats/{$channel}/messages" : null;
        }

        $group = $context['group'] ?? $this->api('GET', $thread, "teams/{$context['team']}")['aadGroupId'] ?? null;

        if (! is_string($group) || $group === '') {
            return null;
        }

        $this->rememberContext($channel, ['group' => $group]);

        return "teams/{$group}/channels/{$channel}/messages".($thread->id() === null ? '' : '/'.$thread->id());
    }

    /**
     * @return Generator<int, array<string, mixed>>
     */
    protected function graphMessages(Thread $thread, string $path): Generator
    {
        $limit = static::MAX_MESSAGES;

        if ($thread->id() !== null) {
            yield $this->graph($path);

            $path .= '/replies';
            $limit--;
        }

        $url = static::GRAPH.'/v1.0/'.$path;
        $query = ['$top' => (string) static::GRAPH_PAGE];

        do {
            $page = $this->request('GET', $url, static::GRAPH.'/.default', query: $query);

            foreach ((array) ($page['value'] ?? []) as $message) {
                if (is_array($message)) {
                    yield $message;

                    if (--$limit === 0) {
                        return;
                    }
                }
            }

            $url = (string) ($page['@odata.nextLink'] ?? '');
            $query = [];
        } while (Str::startsWith($url, static::GRAPH.'/'));
    }

    /**
     * @param  array<string, string>  $query
     * @return array<string, mixed>
     */
    protected function graph(string $path, array $query = []): array
    {
        return $this->request('GET', static::GRAPH.'/v1.0/'.$path, static::GRAPH.'/.default', query: $query);
    }

    /**
     * @param  array<string, mixed>  $message
     */
    protected function graphMessage(array $message, Thread $thread): Message
    {
        $edited = $message['lastEditedDateTime'] ?? null;
        $appId = $this->token('app_id');

        return Message::make(
            thread: $thread,
            text: $this->graphText($message),
            user: $this->graphUser($message),
            sentAt: CarbonImmutable::parse((string) ($message['createdDateTime'] ?? 'now'), 'UTC'),
        )->withMention(array_any((array) ($message['mentions'] ?? []), fn (mixed $mention): bool => data_get($mention, 'mentioned.application.id') === $appId))
            ->withDirectMessage($thread->isDirectMessage())
            ->withId((string) ($message['id'] ?? ''))
            ->withEditedAt(is_string($edited) ? CarbonImmutable::parse($edited, 'UTC') : null);
    }

    /**
     * @param  array<string, mixed>  $message
     */
    protected function graphText(array $message): string
    {
        $content = (string) data_get($message, 'body.content', '');

        if (data_get($message, 'body.contentType') !== 'html') {
            return Str::trim($content);
        }

        $content = (string) preg_replace(['~<at\b[^>]*>(.*?)</at>~is', '~<br\s*/?>|</p>|</div>~i'], ['@$1', "\n"], $content);

        return Str::trim(html_entity_decode(strip_tags($content), ENT_QUOTES | ENT_HTML5));
    }

    /**
     * @param  array<string, mixed>  $message
     */
    protected function graphUser(array $message): User
    {
        $application = data_get($message, 'from.application.id');

        if (is_string($application)) {
            return new User('28:'.$application, data_get($message, 'from.application.displayName'), isBot: true, isSelf: $application === $this->token('app_id'));
        }

        $id = data_get($message, 'from.user.id');

        if (! is_string($id)) {
            return User::anonymous();
        }

        $known = data_get($this->cache()->get($this->cacheKey('member', $id)), 'id');

        return new User(is_string($known) ? $known : $id, data_get($message, 'from.user.displayName'));
    }
}
