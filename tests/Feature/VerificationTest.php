<?php

declare(strict_types=1);

use HelgeSverre\ConverseTeams\TeamsDriver;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\Facades\Converse;

beforeEach(function (): void {
    $this->driver = Converse::connection('teams');
    $this->key = signingKey();

    fakeSigningKeys([$this->key['jwk']]);
});

it('accepts an activity signed by a Bot Connector key', function (): void {
    expect($this->driver->verify(activityRequest(payload('personal-message'), jwt($this->key['private']))))->toBeTrue();
});

it('compares the service URL claim without case or a trailing slash', function (): void {
    $token = jwt($this->key['private'], ['serviceurl' => 'HTTPS://smba.trafficmanager.net/amer']);

    expect($this->driver->verify(activityRequest(payload('personal-message'), $token)))->toBeTrue();
});

it('rejects requests without a well-formed bearer token', function (?string $token): void {
    expect($this->driver->verify(activityRequest(payload('personal-message'), $token)))->toBeFalse();
})->with([null, 'not-a-jwt', 'a.b.c']);

it('rejects tokens whose claims do not match', function (array $claims): void {
    expect($this->driver->verify(activityRequest(payload('personal-message'), jwt($this->key['private'], $claims))))->toBeFalse();
})->with([
    'issuer' => [['iss' => 'https://evil.example']],
    'audience' => [['aud' => 'another-app']],
    'expired' => [['exp' => time() - 600]],
    'missing expiry' => [['exp' => null]],
    'not yet valid' => [['nbf' => time() + 600]],
    'service url' => [['serviceurl' => 'https://evil.example/']],
    'missing service url' => [['serviceurl' => null]],
]);

it('allows five minutes of clock skew', function (): void {
    $token = jwt($this->key['private'], ['exp' => time() - 200, 'nbf' => time() + 200]);

    expect($this->driver->verify(activityRequest(payload('personal-message'), $token)))->toBeTrue();
});

it('rejects a service URL that is not HTTPS', function (): void {
    $activity = ['serviceUrl' => 'http://smba.trafficmanager.net/amer/'] + payload('personal-message');
    $token = jwt($this->key['private'], ['serviceurl' => 'http://smba.trafficmanager.net/amer/']);

    expect($this->driver->verify(activityRequest($activity, $token)))->toBeFalse();
});

it('rejects tokens signed with another key or algorithm', function (): void {
    $other = signingKey();

    expect($this->driver->verify(activityRequest(payload('personal-message'), jwt($other['private']))))->toBeFalse()
        ->and($this->driver->verify(activityRequest(payload('personal-message'), jwt($this->key['private'], header: ['alg' => 'none']))))->toBeFalse()
        ->and($this->driver->verify(activityRequest(payload('personal-message'), jwt($this->key['private'], header: ['kid' => null]))))->toBeFalse();
});

it('rejects keys that are not endorsed for the activity channel', function (): void {
    $key = signingKey(endorsements: ['webchat']);
    fakeSigningKeys([$key['jwk']]);
    cache()->flush();

    expect($this->driver->verify(activityRequest(payload('personal-message'), jwt($key['private']))))->toBeFalse();
});

it('rejects keys without a usable certificate', function (array $jwk): void {
    Http::swap(new Factory);
    fakeSigningKeys([$jwk + $this->key['jwk']]);

    expect($this->driver->verify(activityRequest(payload('personal-message'), jwt($this->key['private']))))->toBeFalse();
})->with([
    'missing' => [['x5c' => []]],
    'malformed' => [['x5c' => ['not-a-certificate']]],
]);

it('rejects activities from another tenant', function (): void {
    $activity = payload('personal-message');
    $activity['channelData']['tenant']['id'] = '11111111-1111-1111-1111-111111111111';

    expect($this->driver->verify(activityRequest($activity, jwt($this->key['private']))))->toBeFalse();
});

it('reads the tenant from the conversation when channel data has none', function (): void {
    $activity = payload('message-update');
    unset($activity['channelData']['tenant']);

    expect($this->driver->verify(activityRequest($activity, jwt($this->key['private']))))->toBeTrue();
});

it('accepts any tenant when none is configured', function (): void {
    $activity = payload('personal-message');
    $activity['channelData']['tenant']['id'] = '11111111-1111-1111-1111-111111111111';

    $driver = new TeamsDriver(['name' => 'teams', 'driver' => 'teams', 'app_id' => TEAMS_APP_ID]);

    expect($driver->verify(activityRequest($activity, jwt($this->key['private']))))->toBeTrue();
});

it('rejects everything when no app id is configured', function (): void {
    $driver = new TeamsDriver(['name' => 'teams', 'driver' => 'teams']);

    expect($driver->verify(activityRequest(payload('personal-message'), jwt($this->key['private'], ['aud' => '']))))->toBeFalse();
});

it('caches signing keys and refetches once for an unknown key id', function (): void {
    $request = activityRequest(payload('personal-message'), jwt($this->key['private']));

    $this->driver->verify($request);
    $this->driver->verify($request);

    Http::assertSentCount(2);

    $rotated = signingKey('key-2');
    Http::swap(new Factory);
    fakeSigningKeys([$this->key['jwk'], $rotated['jwk']]);

    $next = activityRequest(payload('personal-message'), jwt($rotated['private'], header: ['kid' => 'key-2']));
    $unknown = activityRequest(payload('personal-message'), jwt($rotated['private'], header: ['kid' => 'key-3']));

    expect($this->driver->verify($next))->toBeTrue()
        ->and($this->driver->verify($unknown))->toBeFalse();

    Http::assertSentCount(2);
});

it('rejects activities when the signing keys cannot be fetched', function (): void {
    Http::swap(new Factory);
    Http::fake(['login.botframework.com/*' => Http::response(status: 500)]);

    expect($this->driver->verify(activityRequest(payload('personal-message'), jwt($this->key['private']))))->toBeFalse();
});
