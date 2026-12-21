<?php

use App\Services\ItchIoProvider;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Laravel\Socialite\Two\InvalidStateException;

function itchProvider(Session $session, array $query = [], array $responses = [], array &$history = []): ItchIoProvider
{
    $request = Request::create('/auth/itchio/callback', 'GET', $query);
    $request->setLaravelSession($session);
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($history));

    return (new ItchIoProvider($request, 'client-id', 'client-secret', 'https://fvn.example/auth/itchio/callback'))
        ->setHttpClient(new Client(['handler' => $stack]));
}

function itchAuthorizationQuery(Session $session): array
{
    parse_str((string) parse_url(itchProvider($session)->redirect()->getTargetUrl(), PHP_URL_QUERY), $query);

    return $query;
}

function itchJson(array $data): GuzzleResponse
{
    return new GuzzleResponse(200, [], json_encode($data, JSON_THROW_ON_ERROR));
}

test('itch io login exchanges a code bound to the client and PKCE verifier', function () {
    $session = app('session.store');
    $authorization = itchAuthorizationQuery($session);

    expect($authorization)->toMatchArray([
        'client_id' => 'client-id',
        'redirect_uri' => 'https://fvn.example/auth/itchio/callback',
        'response_type' => 'code',
        'scope' => 'profile:me profile:games',
        'code_challenge_method' => 'S256',
    ]);

    $history = [];
    $user = itchProvider($session, ['code' => 'code-123', 'state' => $authorization['state']], [
        itchJson(['access_token' => 'access-token', 'token_type' => 'bearer', 'scope' => 'profile:me profile:games']),
        itchJson(['user' => [
            'id' => 123,
            'username' => 'itch-dev',
            'display_name' => 'Itch Dev',
            'cover_url' => 'https://img.example/avatar.png',
        ]]),
    ], $history)->user();

    [$exchange, $profile] = array_column($history, 'request');
    parse_str((string) $exchange->getBody(), $fields);
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $fields['code_verifier'], true)), '+/', '-_'), '=');

    expect($exchange->getMethod())->toBe('POST')
        ->and((string) $exchange->getUri())->toBe('https://api.itch.io/oauth/token')
        ->and($challenge)->toBe($authorization['code_challenge'])
        ->and(collect($fields)->except('code_verifier')->all())->toEqual([
            'grant_type' => 'authorization_code',
            'client_id' => 'client-id',
            'code' => 'code-123',
            'redirect_uri' => 'https://fvn.example/auth/itchio/callback',
        ])
        ->and((string) $profile->getUri())->toBe('https://api.itch.io/profile')
        ->and($profile->getHeaderLine('Authorization'))->toBe('Bearer access-token')
        ->and($user->token)->toBe('access-token')
        ->and($user->getId())->toBe(123)
        ->and($user->getNickname())->toBe('itch-dev')
        ->and($user->getName())->toBe('Itch Dev')
        ->and($user->getEmail())->toBeNull()
        ->and($user->getAvatar())->toBe('https://img.example/avatar.png');
});

test('itch io login rejects a mismatched state before contacting itch io', function () {
    $session = app('session.store');
    itchAuthorizationQuery($session);
    $history = [];

    expect(fn () => itchProvider($session, ['code' => 'code-123', 'state' => 'attacker-state'], [], $history)->user())
        ->toThrow(InvalidStateException::class)
        ->and($history)->toBeEmpty();
});

test('itch io login rejects unusable profile responses', function (array $profile, string $message) {
    $session = app('session.store');
    $state = itchAuthorizationQuery($session)['state'];

    expect(fn () => itchProvider($session, ['code' => 'code-123', 'state' => $state], [
        itchJson(['access_token' => 'access-token']),
        itchJson($profile),
    ])->user())->toThrow(Exception::class, $message);
})->with([
    'api errors' => [['errors' => ['bad token', 'expired']], 'itch.io API error: bad token, expired'],
    'missing user' => [[], 'itch.io returned an invalid profile response.'],
]);
