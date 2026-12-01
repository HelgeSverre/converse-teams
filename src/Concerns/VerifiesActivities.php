<?php

declare(strict_types=1);

namespace HelgeSverre\ConverseTeams\Concerns;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/** @see https://learn.microsoft.com/azure/bot-service/rest-api/bot-framework-rest-connector-authentication */
trait VerifiesActivities
{
    protected const string ISSUER = 'https://api.botframework.com';

    protected const string OPENID_METADATA_URL = 'https://login.botframework.com/v1/.well-known/openidconfiguration';

    protected const int CLOCK_SKEW = 300;

    protected const int SIGNING_KEYS_TTL = 86400;

    protected const int SIGNING_KEYS_REFRESH_INTERVAL = 300;

    public function verify(Request $request): bool
    {
        $appId = $this->token('app_id');
        $segments = explode('.', (string) $request->bearerToken());

        if ($appId === '' || count($segments) !== 3) {
            return false;
        }

        $header = $this->decodeSegment($segments[0]);
        $claims = $this->decodeSegment($segments[1]);
        $activity = $request->json()->all();

        if (($header['alg'] ?? null) !== 'RS256' || ! is_string($header['kid'] ?? null)) {
            return false;
        }

        $key = $this->signingKey($header['kid']);

        return $key !== null
            && $this->hasValidSignature($segments, $key)
            && ($claims['iss'] ?? null) === static::ISSUER
            && ($claims['aud'] ?? null) === $appId
            && $this->isWithinValidityPeriod($claims)
            && $this->matchesServiceUrl($claims, $activity)
            && in_array($activity['channelId'] ?? null, (array) ($key['endorsements'] ?? []), true)
            && $this->matchesTenant($activity);
    }

    /**
     * @param  array<int, string>  $segments
     * @param  array<string, mixed>  $key
     */
    protected function hasValidSignature(array $segments, array $key): bool
    {
        $certificate = $key['x5c'][0] ?? null;

        if (! is_string($certificate)) {
            return false;
        }

        $publicKey = openssl_pkey_get_public("-----BEGIN CERTIFICATE-----\n".chunk_split($certificate, 64, "\n")."-----END CERTIFICATE-----\n");

        return $publicKey !== false
            && openssl_verify($segments[0].'.'.$segments[1], $this->decodeBase64Url($segments[2]), $publicKey, OPENSSL_ALGO_SHA256) === 1;
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    protected function isWithinValidityPeriod(array $claims): bool
    {
        $now = now()->getTimestamp();

        return is_numeric($claims['exp'] ?? null)
            && $now <= (int) $claims['exp'] + static::CLOCK_SKEW
            && $now >= (int) ($claims['nbf'] ?? 0) - static::CLOCK_SKEW;
    }

    /**
     * @param  array<string, mixed>  $claims
     * @param  array<string, mixed>  $activity
     */
    protected function matchesServiceUrl(array $claims, array $activity): bool
    {
        $serviceUrl = $activity['serviceUrl'] ?? null;
        $claim = $claims['serviceurl'] ?? null;

        return is_string($serviceUrl)
            && is_string($claim)
            && Str::startsWith(Str::lower($serviceUrl), 'https://')
            && $this->normalizeServiceUrl($claim) === $this->normalizeServiceUrl($serviceUrl);
    }

    /**
     * @param  array<string, mixed>  $activity
     */
    protected function matchesTenant(array $activity): bool
    {
        $tenant = $this->token('tenant_id');

        return $tenant === ''
            || Str::lower((string) (data_get($activity, 'channelData.tenant.id') ?? data_get($activity, 'conversation.tenantId'))) === Str::lower($tenant);
    }

    protected function normalizeServiceUrl(string $url): string
    {
        return Str::lower(Str::rtrim($url, '/'));
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function signingKey(string $id): ?array
    {
        $find = fn (array $keys): ?array => array_find($keys, fn (mixed $key): bool => is_array($key) && ($key['kid'] ?? null) === $id);

        $cached = $this->cache()->get($this->cacheKey('signing-keys'));

        if (is_array($cached) && ($key = $find($cached)) !== null) {
            return $key;
        }

        if ($cached !== null && ! $this->cache()->add($this->cacheKey('signing-keys-refreshed'), true, static::SIGNING_KEYS_REFRESH_INTERVAL)) {
            return null;
        }

        $keys = $this->fetchSigningKeys();

        if ($keys !== []) {
            $this->cache()->put($this->cacheKey('signing-keys'), $keys, static::SIGNING_KEYS_TTL);
        }

        return $find($keys);
    }

    /**
     * @return array<int, mixed>
     */
    protected function fetchSigningKeys(): array
    {
        try {
            $metadata = Http::timeout(static::API_TIMEOUT)->get(static::OPENID_METADATA_URL)->throw();

            return array_values((array) Http::timeout(static::API_TIMEOUT)->get((string) $metadata->json('jwks_uri'))->throw()->json('keys', []));
        } catch (Throwable $throwable) {
            report($throwable);

            return [];
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function decodeSegment(string $segment): array
    {
        $decoded = json_decode($this->decodeBase64Url($segment), true);

        return is_array($decoded) ? $decoded : [];
    }

    protected function decodeBase64Url(string $value): string
    {
        return (string) base64_decode(strtr($value, '-_', '+/'), true);
    }
}
