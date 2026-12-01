<?php

declare(strict_types=1);

namespace HelgeSverre\ConverseTeams\Concerns;

use Illuminate\Support\Str;
use Laravel\Converse\Channel;
use Laravel\Converse\Exceptions\DriverRequestException;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

/** @see https://learn.microsoft.com/microsoftteams/platform/bots/how-to/get-teams-context */
trait ResolvesUsersAndChannels
{
    protected const string GENERAL_CHANNEL = 'General';

    public function getUser(string $id): ?User
    {
        $member = $this->cache()->get($this->cacheKey('member', $id));
        $channel = data_get($member, 'channel');

        if (! is_string($channel)) {
            return null;
        }

        try {
            $found = $this->api('GET', new Thread($this->connection(), $channel), "conversations/{$channel}/members/{$id}");
        } catch (DriverRequestException $driverRequestException) {
            if ($driverRequestException->response()->notFound()) {
                return null;
            }

            throw $driverRequestException;
        }

        return new User(
            id: (string) ($found['id'] ?? $id),
            name: isset($found['name']) ? (string) $found['name'] : null,
            username: $found['userPrincipalName'] ?? $found['email'] ?? null,
        );
    }

    public function getChannel(string $id): Channel
    {
        $context = $this->context($id);
        $team = $context['team'] ?? null;

        if (! is_string($team)) {
            return new Channel($id, isDirectMessage: $context['direct'] ?? null);
        }

        $found = collect($this->teamChannels($team, $this->serviceUrl(new Thread($this->connection(), $id))))
            ->first(fn (array $channel): bool => ($channel['id'] ?? null) === $id);

        return new Channel($id, $found === null ? null : $this->channelName($found), false);
    }

    public function findChannel(string $name): ?Channel
    {
        $teamName = Str::contains($name, '/') ? Str::trim(Str::before($name, '/')) : null;
        $channelName = Str::lower(Str::ltrim(Str::trim(Str::after($name, '/')), '#'));

        foreach ($this->teams() as $team => $serviceUrl) {
            if ($teamName !== null && Str::lower((string) ($this->api('GET', $serviceUrl, "teams/{$team}")['name'] ?? '')) !== Str::lower($teamName)) {
                continue;
            }

            foreach ($this->teamChannels($team, $serviceUrl) as $channel) {
                if (Str::lower($this->channelName($channel)) === $channelName && ($channel['id'] ?? '') !== '') {
                    $this->rememberContext((string) $channel['id'], ['service_url' => $serviceUrl, 'team' => $team, 'direct' => false]);

                    return new Channel((string) $channel['id'], $this->channelName($channel), false);
                }
            }
        }

        return null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function teamChannels(string $team, string $serviceUrl): array
    {
        return array_values(array_filter((array) ($this->api('GET', $serviceUrl, "teams/{$team}/conversations")['conversations'] ?? []), is_array(...)));
    }

    /**
     * @param  array<string, mixed>  $channel
     */
    protected function channelName(array $channel): string
    {
        return (string) ($channel['name'] ?? static::GENERAL_CHANNEL);
    }

    protected function rememberTeam(string $team, string $serviceUrl): void
    {
        $teams = $this->teams();

        if (($teams[$team] ?? null) !== $serviceUrl) {
            $this->cache()->forever($this->cacheKey('teams'), [...$teams, $team => $serviceUrl]);
        }
    }

    /**
     * @return array<string, string>
     */
    protected function teams(): array
    {
        return (array) $this->cache()->get($this->cacheKey('teams'));
    }
}
