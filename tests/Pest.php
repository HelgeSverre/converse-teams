<?php

declare(strict_types=1);

use HelgeSverre\ConverseTeams\Tests\TestCase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

pest()->extend(TestCase::class)->in('Feature');

const TEAMS_APP_ID = 'c9e8c047-2a74-40a2-b28a-b162d5f5327c';
const TEAMS_TENANT_ID = '72f988bf-86f1-41af-91ab-2d7cd011db47';
const TEAMS_SERVICE_URL = 'https://smba.trafficmanager.net/amer/';

/**
 * @return array<string, mixed>
 */
function payload(string $name): array
{
    return json_decode((string) file_get_contents(__DIR__."/Fixtures/{$name}.json"), true, flags: JSON_THROW_ON_ERROR);
}

/**
 * @return array{private: OpenSSLAsymmetricKey, jwk: array<string, mixed>}
 */
function signingKey(string $id = 'key-1', array $endorsements = ['msteams']): array
{
    $private = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    $certificate = openssl_csr_sign(openssl_csr_new(['commonName' => 'converse-teams'], $private), null, $private, 1);
    openssl_x509_export($certificate, $pem);

    return [
        'private' => $private,
        'jwk' => [
            'kty' => 'RSA',
            'use' => 'sig',
            'kid' => $id,
            'x5c' => [preg_replace('/-----[A-Z ]+-----|\s+/', '', $pem)],
            'endorsements' => $endorsements,
        ],
    ];
}

/**
 * @param  array<int, array<string, mixed>>  $keys
 */
function fakeSigningKeys(array $keys): void
{
    Http::fake([
        'login.botframework.com/v1/.well-known/openidconfiguration' => Http::response(['issuer' => 'https://api.botframework.com', 'jwks_uri' => 'https://login.botframework.com/v1/.well-known/keys']),
        'login.botframework.com/v1/.well-known/keys' => Http::response(['keys' => $keys]),
    ]);
}

/**
 * @param  array<string, mixed>  $claims
 * @param  array<string, mixed>  $header
 */
function jwt(OpenSSLAsymmetricKey $key, array $claims = [], array $header = []): string
{
    $encode = fn (string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');

    $unsigned = $encode((string) json_encode($header + ['typ' => 'JWT', 'alg' => 'RS256', 'kid' => 'key-1']))
        .'.'.$encode((string) json_encode($claims + [
            'iss' => 'https://api.botframework.com',
            'aud' => TEAMS_APP_ID,
            'serviceurl' => TEAMS_SERVICE_URL,
            'nbf' => time() - 60,
            'exp' => time() + 600,
        ]));

    openssl_sign($unsigned, $signature, $key, OPENSSL_ALGO_SHA256);

    return $unsigned.'.'.$encode($signature);
}

/**
 * @param  array<string, mixed>  $activity
 */
function activityRequest(array $activity, ?string $token = null): Request
{
    $request = Request::create('/converse/demo/teams', 'POST', content: (string) json_encode($activity));
    $request->headers->set('Content-Type', 'application/json');

    if ($token !== null) {
        $request->headers->set('Authorization', 'Bearer '.$token);
    }

    return $request;
}

function fakeConnector(array $responses = []): void
{
    Http::fake($responses + [
        'login.microsoftonline.com/*' => Http::response(['token_type' => 'Bearer', 'expires_in' => 3600, 'access_token' => 'connector-token']),
        'smba.trafficmanager.net/*' => Http::response(['id' => '1700000000001']),
    ]);
}

/**
 * @param  array<string, mixed>  $routes
 */
function fakeRoutes(array $routes): void
{
    uksort($routes, fn (string $a, string $b): int => strlen($b) <=> strlen($a));

    Http::fake(function (Illuminate\Http\Client\Request $request) use ($routes) {
        if (str_contains($request->url(), 'login.microsoftonline.com')) {
            return Http::response(['token_type' => 'Bearer', 'expires_in' => 3600, 'access_token' => str_contains((string) $request->body(), 'graph.microsoft.com') ? 'graph-token' : 'connector-token']);
        }

        foreach ($routes as $fragment => $response) {
            if (str_contains(urldecode($request->url()), $fragment)) {
                return is_array($response) ? Http::response($response) : $response;
            }
        }

        return Http::response(['error' => ['code' => 'NotFound']], 404);
    });
}
