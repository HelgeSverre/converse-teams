<?php

declare(strict_types=1);

namespace HelgeSverre\ConverseTeams;

use Carbon\CarbonImmutable;
use HelgeSverre\ConverseTeams\Concerns\ConfiguresTeamsApp;
use HelgeSverre\ConverseTeams\Concerns\ReadsGraph;
use HelgeSverre\ConverseTeams\Concerns\ResolvesUsersAndChannels;
use HelgeSverre\ConverseTeams\Concerns\TransfersImages;
use HelgeSverre\ConverseTeams\Concerns\VerifiesActivities;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\MessageDeleted;
use Laravel\Converse\BotEvents\MessageUpdated;
use Laravel\Converse\BotEvents\Reaction;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Contracts\BotEvent;
use Laravel\Converse\Contracts\Drivers\ProvidesSetup;
use Laravel\Converse\Contracts\Drivers\ReceivesWebhooks;
use Laravel\Converse\Contracts\Drivers\SupportsAddReactions;
use Laravel\Converse\Contracts\Drivers\SupportsCreateInlineResponses;
use Laravel\Converse\Contracts\Drivers\SupportsDeleteMessages;
use Laravel\Converse\Contracts\Drivers\SupportsDownloadAttachments;
use Laravel\Converse\Contracts\Drivers\SupportsEditMessages;
use Laravel\Converse\Contracts\Drivers\SupportsFindChannels;
use Laravel\Converse\Contracts\Drivers\SupportsFindUsers;
use Laravel\Converse\Contracts\Drivers\SupportsGetChannels;
use Laravel\Converse\Contracts\Drivers\SupportsGetUsers;
use Laravel\Converse\Contracts\Drivers\SupportsListMessages;
use Laravel\Converse\Contracts\Drivers\SupportsOpenDirectMessages;
use Laravel\Converse\Contracts\Drivers\SupportsRemoveReactions;
use Laravel\Converse\Contracts\Drivers\SupportsSendAttachments;
use Laravel\Converse\Contracts\Drivers\SupportsSendEphemeralMessages;
use Laravel\Converse\Contracts\Drivers\SupportsUpdateStatuses;
use Laravel\Converse\Drivers\Concerns\RetriesRateLimits;
use Laravel\Converse\Drivers\Driver;
use Laravel\Converse\Enums\Emoji;
use Laravel\Converse\Enums\ThreadStatus;
use Laravel\Converse\Exceptions\DriverRequestException;
use Laravel\Converse\Jobs\HandleInboundEvent;
use Laravel\Converse\Markdown;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;
use Laravel\Converse\User;
use Symfony\Component\HttpFoundation\Response;

class TeamsDriver extends Driver implements ProvidesSetup, ReceivesWebhooks, SupportsAddReactions, SupportsCreateInlineResponses, SupportsDeleteMessages, SupportsDownloadAttachments, SupportsEditMessages, SupportsFindChannels, SupportsFindUsers, SupportsGetChannels, SupportsGetUsers, SupportsListMessages, SupportsOpenDirectMessages, SupportsRemoveReactions, SupportsSendAttachments, SupportsSendEphemeralMessages, SupportsUpdateStatuses
{
    use ConfiguresTeamsApp;
    use ReadsGraph;
    use ResolvesUsersAndChannels;
    use RetriesRateLimits;
    use TransfersImages;
    use VerifiesActivities;

    protected const string CARD_ACTION = 'adaptiveCard/action';

    protected const string MENTION = '/<at id="([^"]*)">(.*?)<\/at>/s';

    protected const string SCOPE = 'https://api.botframework.com/.default';

    protected const int TOKEN_EXPIRY_MARGIN = 300;

    /**
     * @var array<string, string>
     *
     * @see https://learn.microsoft.com/microsoftteams/platform/agents-in-teams/teams-reactions-reference
     */
    protected const array REACTIONS = [
        Emoji::ThumbsUp->value => 'like',
        Emoji::ThumbsDown->value => 'no',
        Emoji::Heart->value => 'heart',
        Emoji::Smile->value => 'blush',
        Emoji::Laugh->value => 'cwl',
        Emoji::Thinking->value => 'think',
        Emoji::Eyes->value => '1f440_eyes',
        Emoji::Fire->value => 'fire',
        Emoji::Check->value => '2705_whiteheavycheckmark',
        Emoji::Cross->value => '274c_crossmark',
        Emoji::Question->value => '2753_blackquestionmarkornament',
        Emoji::Party->value => '1f389_partypopper',
        Emoji::Rocket->value => 'launch',
        Emoji::Star->value => 'star',
        Emoji::Wave->value => '1f44b_wavinghand',
        Emoji::Clap->value => 'clap',
        Emoji::Hundred->value => '1f4af_hundredpointssymbol',
        Emoji::Warning->value => '26a0_warningsign',
        Emoji::RaisedHands->value => 'handsinair',
        Emoji::Muscle->value => 'muscle',
        Emoji::OkHand->value => 'ok',
        Emoji::Sad->value => 'cry',
        Emoji::Memo->value => '1f4dd_memo',
        Emoji::Gear->value => '2699_gear',
        Emoji::Wrench->value => '1f527_wrench',
        Emoji::Bug->value => 'bug',
        Emoji::Calendar->value => '1f4c5_calendar',
        Emoji::Clock->value => '1f550_oneoclock',
        Emoji::Sun->value => '2600_sunwithrays',
        Emoji::Rainbow->value => 'rainbow',
    ];

    /** @see https://learn.microsoft.com/microsoftteams/platform/agents-in-teams/connect-agent-without-sdk */
    public function createInlineResponse(Request $request): ?Response
    {
        if (! $request->isMethod('POST')) {
            return null;
        }

        $activity = $request->json()->all();
        $isInvoke = ($activity['type'] ?? null) === 'invoke';

        if ($isInvoke && ($activity['name'] ?? null) !== static::CARD_ACTION) {
            return response()->noContent(Response::HTTP_NOT_IMPLEMENTED);
        }

        HandleInboundEvent::dispatch((string) $request->route('bot'), $this->connection(), $activity);

        return $isInvoke
            ? response()->json(['statusCode' => 200, 'type' => 'application/vnd.microsoft.activity.message', 'value' => 'OK'])
            : response()->noContent(Response::HTTP_OK);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return iterable<int, BotEvent>
     */
    public function events(array $payload): iterable
    {
        if (! is_string(data_get($payload, 'conversation.id'))) {
            return;
        }

        $thread = $this->thread($payload);

        $this->remember($thread, $payload);

        yield from match ($payload['type'] ?? null) {
            'message' => $this->messageEvents($payload, $thread),
            'messageUpdate' => $this->messageUpdateEvents($payload, $thread),
            'messageDelete' => [new MessageDeleted($thread, $this->activityId($payload), $this->user($payload), $this->timestamp($payload), 'deleted:'.$this->activityId($payload), $payload, $thread->isDirectMessage())],
            'messageReaction' => $this->reactionEvents($payload, $thread),
            'invoke' => $this->invokeEvents($payload, $thread),
            default => [],
        };
    }

    /**
     * @param  array<string, mixed>  $activity
     * @return iterable<int, Message|Action|Command>
     */
    protected function messageEvents(array $activity, Thread $thread): iterable
    {
        $data = data_get($activity, 'value.'.AdaptiveCardRenderer::DATA_KEY);

        if (is_array($data)) {
            yield $this->action($activity, $thread, $data, (array) $activity['value']);

            return;
        }

        $text = $this->text($activity);
        [$command, $arguments] = $this->splitCommand($text);
        $command = Str::lower(Str::ltrim($command, '/'));

        if ($command !== '' && in_array($command, array_map(Str::lower(...), (array) ($this->config['commands'] ?? [])), true)) {
            yield new Command($thread, $command, $this->user($activity), Str::trim($arguments), $this->activityId($activity), $activity, $thread->isDirectMessage());

            return;
        }

        yield $this->message($activity, $thread);
    }

    /**
     * @param  array<string, mixed>  $activity
     * @return iterable<int, MessageUpdated>
     */
    protected function messageUpdateEvents(array $activity, Thread $thread): iterable
    {
        if (data_get($activity, 'channelData.eventType') !== 'editMessage') {
            return;
        }

        yield new MessageUpdated(
            $this->message($activity, $thread)
                ->withEventId('edited:'.$this->activityId($activity).':'.($activity['timestamp'] ?? ''))
                ->withEditedAt($this->timestamp($activity)),
        );
    }

    /**
     * @param  array<string, mixed>  $activity
     * @return iterable<int, Reaction>
     */
    protected function reactionEvents(array $activity, Thread $thread): iterable
    {
        foreach (['reactionsAdded' => true, 'reactionsRemoved' => false] as $key => $added) {
            foreach ((array) ($activity[$key] ?? []) as $reaction) {
                $type = (string) data_get($reaction, 'type', '');

                yield new Reaction(
                    thread: $thread,
                    emoji: array_flip(static::REACTIONS)[$type] ?? $type,
                    user: $this->user($activity),
                    messageId: isset($activity['replyToId']) ? (string) $activity['replyToId'] : null,
                    added: $added,
                    eventId: $this->activityId($activity).($added ? ':added:' : ':removed:').$type,
                    raw: $activity,
                    isDirectMessage: $thread->isDirectMessage(),
                );
            }
        }
    }

    /**
     * @param  array<string, mixed>  $activity
     * @return iterable<int, Action>
     */
    protected function invokeEvents(array $activity, Thread $thread): iterable
    {
        $inputs = data_get($activity, 'value.action.data');
        $data = data_get($inputs, AdaptiveCardRenderer::DATA_KEY);

        if (($activity['name'] ?? null) === static::CARD_ACTION && is_array($data)) {
            yield $this->action($activity, $thread, $data, (array) $inputs);
        }
    }

    /**
     * @param  array<string, mixed>  $activity
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $inputs
     */
    protected function action(array $activity, Thread $thread, array $data, array $inputs): Action
    {
        $select = $data['select'] ?? null;
        $value = is_string($select) ? ($inputs[$select] ?? null) : ($data['value'] ?? null);
        $messageId = isset($activity['replyToId']) ? (string) $activity['replyToId'] : null;

        return new Action(
            thread: $thread,
            actionId: (string) ($select ?? $data['id'] ?? ''),
            user: $this->user($activity),
            value: $value === null ? null : (string) $value,
            messageId: $messageId,
            eventId: $this->activityId($activity),
            raw: $activity,
            isDirectMessage: $thread->isDirectMessage(),
        );
    }

    /**
     * @param  array<string, mixed>  $activity
     */
    protected function message(array $activity, Thread $thread): Message
    {
        return Message::make(
            thread: $thread,
            text: $this->text($activity),
            user: $this->user($activity),
            sentAt: $this->timestamp($activity),
        )->withMention($this->mentionsBot($activity))
            ->withDirectMessage($thread->isDirectMessage())
            ->withId($this->activityId($activity))
            ->withEventId($this->activityId($activity))
            ->withAttachments($this->attachments($activity));
    }

    /**
     * @param  array<string, mixed>  $activity
     */
    protected function text(array $activity): string
    {
        $text = (string) ($activity['text'] ?? '');

        foreach ($this->mentions($activity) as $mention) {
            $name = (string) data_get($mention, 'mentioned.name', '');
            $tag = (string) ($mention['text'] ?? "<at>{$name}</at>");

            $text = str_replace($tag, $this->isBot($mention['mentioned'] ?? null, $activity) ? '' : '@'.Str::ltrim(strip_tags($tag), '@'), $text);
        }

        return Str::trim($text);
    }

    /**
     * @param  array<string, mixed>  $activity
     */
    protected function mentionsBot(array $activity): bool
    {
        return array_any($this->mentions($activity), fn (array $mention): bool => $this->isBot($mention['mentioned'] ?? null, $activity));
    }

    /**
     * @param  array<string, mixed>  $activity
     * @return array<int, array<string, mixed>>
     */
    protected function mentions(array $activity): array
    {
        return array_values(array_filter(
            (array) ($activity['entities'] ?? []),
            fn (mixed $entity): bool => is_array($entity) && ($entity['type'] ?? null) === 'mention',
        ));
    }

    /**
     * @param  array<string, mixed>  $activity
     */
    protected function isBot(mixed $account, array $activity): bool
    {
        $id = data_get($account, 'id');

        return is_string($id) && $id !== '' && in_array($id, [$this->botId(), data_get($activity, 'recipient.id')], true);
    }

    /**
     * @param  array<string, mixed>  $activity
     */
    protected function thread(array $activity): Thread
    {
        $conversation = (string) data_get($activity, 'conversation.id');
        $type = data_get($activity, 'conversation.conversationType');

        if ($type !== 'channel') {
            return new Thread($this->connection(), (string) (data_get($activity, 'channelData.chat.id') ?? $conversation), directMessage: $type === 'personal');
        }

        $root = data_get($activity, 'channelData.replyChain.id')
            ?? (Str::contains($conversation, ';messageid=') ? Str::after($conversation, ';messageid=') : null)
            ?? (($activity['type'] ?? null) === 'message' ? ($activity['id'] ?? null) : ($activity['replyToId'] ?? null));

        return new Thread(
            $this->connection(),
            (string) (data_get($activity, 'channelData.channel.id') ?? Str::before($conversation, ';')),
            $root === null ? null : (string) $root,
        );
    }

    /**
     * @param  array<string, mixed>  $activity
     */
    protected function user(array $activity): User
    {
        $id = (string) data_get($activity, 'from.id', '');

        return new User(
            id: $id,
            name: data_get($activity, 'from.name'),
            isBot: Str::startsWith($id, '28:'),
            isSelf: $id === $this->botId(),
        );
    }

    /**
     * @param  array<string, mixed>  $activity
     */
    protected function activityId(array $activity): string
    {
        return (string) ($activity['id'] ?? '');
    }

    /**
     * @param  array<string, mixed>  $activity
     */
    protected function timestamp(array $activity): CarbonImmutable
    {
        return CarbonImmutable::parse((string) ($activity['timestamp'] ?? 'now'), 'UTC');
    }

    public function sendMessage(Thread $thread, Card|Markdown|string $content): SentMessage
    {
        return $this->forThread($thread, function () use ($thread, $content): SentMessage {
            $result = $this->api('POST', $thread, $this->activitiesPath($thread), $this->activity($content));

            return new SentMessage($thread, (string) ($result['id'] ?? ''), $result);
        });
    }

    /** @see https://learn.microsoft.com/microsoftteams/platform/agents-in-teams/targeted-messages */
    public function sendEphemeralMessage(Thread $thread, Card|Markdown|string $content, User $to): SentMessage
    {
        if ($thread->isDirectMessage()) {
            return $this->sendMessage($thread, $content);
        }

        return $this->forThread($thread, function () use ($thread, $content, $to): SentMessage {
            $result = $this->api('POST', $thread, $this->activitiesPath($thread), [
                ...$this->activity($content),
                'recipient' => Arr::whereNotNull(['id' => $to->id(), 'name' => $to->name(), 'isTargeted' => true]),
            ], ['isTargetedActivity' => 'true']);

            return new SentMessage($thread, (string) ($result['id'] ?? ''), $result);
        });
    }

    public function editMessage(Thread $thread, string $messageId, Card|Markdown|string $content): SentMessage
    {
        return $this->forThread($thread, function () use ($thread, $messageId, $content): SentMessage {
            $result = $this->api('PUT', $thread, $this->activitiesPath($thread, $messageId), $this->activity($content));

            return new SentMessage($thread, $messageId, $result);
        });
    }

    public function deleteMessage(Thread $thread, string $messageId): void
    {
        $this->api('DELETE', $thread, $this->activitiesPath($thread, $messageId));
    }

    /** @see https://learn.microsoft.com/microsoftteams/platform/agents-in-teams/agent-reactions */
    public function addReaction(Thread $thread, string $messageId, Emoji|string $emoji): void
    {
        $this->api('PUT', $thread, $this->activitiesPath($thread, $messageId).'/reactions/'.$this->reactionType($emoji));
    }

    public function removeReaction(Thread $thread, string $messageId, Emoji|string $emoji): void
    {
        $this->api('DELETE', $thread, $this->activitiesPath($thread, $messageId).'/reactions/'.$this->reactionType($emoji));
    }

    public function updateStatus(Thread $thread, ThreadStatus|string|null $status = null): void
    {
        if ($status === ThreadStatus::Idle) {
            return;
        }

        $this->api('POST', $thread, $this->activitiesPath($thread), ['type' => 'typing']);
    }

    public function openDirectMessage(string $recipient): Thread
    {
        $tenant = $this->token('tenant_id');

        $result = $this->api('POST', $this->defaultServiceUrl(), 'conversations', [
            'members' => [['id' => $recipient]],
            'tenantId' => $tenant,
            'channelData' => ['tenant' => ['id' => $tenant]],
        ]);

        return new Thread($this->connection(), (string) ($result['id'] ?? ''), directMessage: true);
    }

    public function mention(User|string $user): Markdown
    {
        $id = $this->userId($user);
        $name = $user instanceof User ? $user->name() ?? $id : $id;

        return Markdown::make('<at id="'.e($id).'">'.e($name).'</at>');
    }

    /**
     * @return array<string, mixed>
     */
    protected function activity(Card|Markdown|string $content): array
    {
        if ($content instanceof Card) {
            return [
                'type' => 'message',
                'attachments' => [['contentType' => AdaptiveCardRenderer::CONTENT_TYPE, 'content' => AdaptiveCardRenderer::render($content)]],
            ];
        }

        $entities = [];

        $text = preg_replace_callback(static::MENTION, function (array $match) use (&$entities): string {
            $tag = '<at>'.$match[2].'</at>';

            $entities[] = [
                'type' => 'mention',
                'text' => $tag,
                'mentioned' => ['id' => html_entity_decode($match[1]), 'name' => html_entity_decode($match[2])],
            ];

            return $tag;
        }, (string) $content) ?? (string) $content;

        return [
            'type' => 'message',
            'text' => $text,
            'textFormat' => match (true) {
                $entities !== [] => 'markdown',
                $content instanceof Markdown => 'extendedmarkdown',
                default => 'plain',
            },
            ...($entities === [] ? [] : ['entities' => $entities]),
        ];
    }

    protected function activitiesPath(Thread $thread, ?string $activityId = null): string
    {
        $conversation = $thread->id() === null
            ? $thread->channel()->id()
            : $thread->channel()->id().';messageid='.$thread->id();

        return "conversations/{$conversation}/activities".($activityId === null ? '' : '/'.$activityId);
    }

    protected function reactionType(Emoji|string $emoji): string
    {
        $parsed = Emoji::parse($emoji);

        return $parsed instanceof Emoji ? static::REACTIONS[$parsed->value] : Emoji::shortcode($emoji);
    }

    protected function botId(): string
    {
        return '28:'.$this->token('app_id');
    }

    /**
     * @param  array<string, mixed>  $activity
     */
    protected function remember(Thread $thread, array $activity): void
    {
        $channel = $thread->channel()->id();
        $serviceUrl = $activity['serviceUrl'] ?? null;
        $serviceUrl = is_string($serviceUrl) && $serviceUrl !== '' ? $serviceUrl : null;
        $team = data_get($activity, 'channelData.team.id');

        $this->rememberContext($channel, [
            'service_url' => $serviceUrl,
            'team' => $team,
            'group' => data_get($activity, 'channelData.team.aadGroupId'),
            'direct' => $thread->isDirectMessage(),
        ]);

        if (is_string($team) && $serviceUrl !== null) {
            $this->rememberTeam($team, $serviceUrl);
        }

        $member = ['channel' => $channel, 'id' => data_get($activity, 'from.id')];

        foreach ([$member['id'], data_get($activity, 'from.aadObjectId')] as $id) {
            if (is_string($id) && $id !== '' && $this->cache()->get($this->cacheKey('member', $id)) !== $member) {
                $this->cache()->forever($this->cacheKey('member', $id), $member);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $values
     */
    protected function rememberContext(string $channel, array $values): void
    {
        $known = $this->context($channel);
        $context = array_replace($known, Arr::whereNotNull($values));

        if ($context !== $known) {
            $this->cache()->forever($this->cacheKey('context', $channel), $context);
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function context(string $channel): array
    {
        return (array) $this->cache()->get($this->cacheKey('context', $channel));
    }

    protected function serviceUrl(Thread $thread): string
    {
        return (string) ($this->context($thread->channel()->id())['service_url'] ?? $this->defaultServiceUrl());
    }

    protected function defaultServiceUrl(): string
    {
        return (string) ($this->config['service_url'] ?? '');
    }

    protected function accessToken(string $scope = self::SCOPE): string
    {
        $key = $this->cacheKey('access-token', $scope);
        $cached = $this->cache()->get($key);

        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $tenant = rawurlencode($this->token('tenant_id'));

        $response = Http::timeout(static::API_TIMEOUT)->asForm()->post("https://login.microsoftonline.com/{$tenant}/oauth2/v2.0/token", [
            'grant_type' => 'client_credentials',
            'client_id' => $this->token('app_id'),
            'client_secret' => $this->token('app_secret'),
            'scope' => $scope,
        ]);

        $token = (string) $response->json('access_token', '');

        if ($response->failed() || $token === '') {
            throw new DriverRequestException(sprintf(
                'Teams token request failed with status [%d] and error [%s].',
                $response->status(),
                (string) $response->json('error', 'unknown error'),
            ), $response);
        }

        $this->cache()->put($key, $token, max(1, (int) $response->json('expires_in', 0) - static::TOKEN_EXPIRY_MARGIN));

        return $token;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, string>  $query
     * @return array<string, mixed>
     */
    protected function api(string $method, Thread|string $target, string $path, array $payload = [], array $query = []): array
    {
        $url = Str::rtrim($target instanceof Thread ? $this->serviceUrl($target) : $target, '/').'/v3/'.$path;

        return $this->request($method, $url, static::SCOPE, $payload, $query);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, string>  $query
     * @return array<string, mixed>
     */
    protected function request(string $method, string $url, string $scope, array $payload = [], array $query = []): array
    {
        try {
            $response = Http::timeout(static::API_TIMEOUT)
                ->setHandler($this->handler())
                ->retry(2, $this->rateLimitWait(...), $this->waitsOutRateLimit(...))
                ->withToken($this->accessToken($scope))
                ->acceptJson()
                ->send($method, $url, array_filter(['json' => $payload, 'query' => $query]))
                ->throw();
        } catch (RequestException $requestException) {
            throw $this->requestFailed(sprintf(
                'Teams API call [%s %s] failed with status [%d] and error [%s].',
                $method,
                Str::after((string) parse_url($url, PHP_URL_PATH), '/v3/'),
                $requestException->response->status(),
                (string) ($requestException->response->json('error.message') ?? $requestException->response->json('error.code') ?? 'unknown error'),
            ), $requestException->response);
        }

        return (array) $response->json();
    }

    /** @see https://learn.microsoft.com/microsoftteams/platform/bots/build-conversational-capability#status-codes-from-agent-conversational-apis */
    protected function rateLimitDelay(ClientResponse $response): ?int
    {
        return $response->tooManyRequests()
            ? static::retryAfterHeader($response) ?? static::RATE_LIMIT_FALLBACK
            : null;
    }

    protected function cache(): Repository
    {
        return Cache::store(config('converse.cache.store'));
    }

    protected function cacheKey(string $name, string ...$parts): string
    {
        return 'converse:teams:'.hash('xxh128', implode('|', [$this->connection(), $this->token('app_id'), ...$parts])).':'.$name;
    }
}
