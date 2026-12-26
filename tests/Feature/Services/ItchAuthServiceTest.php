<?php

declare(strict_types=1);

use App\Models\ChangeLog;
use App\Models\ItchSession;
use App\Services\Discord\DiscordAdminNotifier;
use App\Services\ItchAuthService;
use App\Services\ItchHttpClientFactory;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

function itchAuthService(array $responses, array &$history = []): ItchAuthService
{
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($history));
    $factory = Mockery::mock(ItchHttpClientFactory::class);
    $factory->shouldReceive('createCookieJar')->andReturnUsing(fn () => new CookieJar);
    $factory->shouldReceive('createClient')->andReturnUsing(fn ($jar) => new Client(['handler' => $stack, 'cookies' => $jar]));

    return new ItchAuthService($factory, app(DiscordAdminNotifier::class));
}

function saveItchSession(string $cookie): void
{
    ItchSession::create(['cookies' => CookieJar::fromArray(['itchio' => $cookie], '.itch.io')->toArray()]);
}

function savedItchCookie(): ?string
{
    return collect(ItchSession::sole()->cookies)->firstWhere('Name', 'itchio')['Value'] ?? null;
}

function signedOutResponse(): Response
{
    return new Response(302, ['Location' => 'https://itch.io/login?return_to=https%3A%2F%2Fitch.io%2Fdashboard']);
}

describe('ItchAuthService session', function () {
    beforeEach(function () {
        Cache::flush();
        $this->notifier = $this->mock(DiscordAdminNotifier::class);
    });

    test('sends the saved cookies and keeps the ones itch rotates', function () {
        saveItchSession('saved');
        $history = [];
        $client = itchAuthService([
            new Response(200, ['Set-Cookie' => 'itchio=rotated; Path=/; Domain=.itch.io; HttpOnly; Secure']),
            new Response(200),
        ], $history)->getClient();
        $client->get('https://api.itch.io/games/1');

        expect($history[0]['request']->getHeaderLine('Cookie'))->toBe('itchio=saved')
            ->and($history[1]['request']->getHeaderLine('Cookie'))->toBe('itchio=rotated')
            ->and(savedItchCookie())->toBe('rotated');
    });

    test('an expired session sends one alert even when callers roll back', function () {
        saveItchSession('old');
        $this->notifier->shouldReceive('send')->once()->withArgs(fn ($message) => str_contains($message, 'itch:session'))->andReturnTrue();
        $auth = itchAuthService([signedOutResponse(), signedOutResponse()]);

        foreach ([1, 2] as $run) {
            expect(fn () => DB::transaction(fn () => $auth->getClient()))->toThrow(RuntimeException::class, 'has expired');
        }
        expect(savedItchCookie())->toBe('old');
    });

    test('an alert Discord did not accept is sent again on the next run', function () {
        saveItchSession('old');
        $this->notifier->shouldReceive('send')->twice()->andReturn(false, true);
        $auth = itchAuthService([signedOutResponse(), signedOutResponse(), signedOutResponse()]);

        foreach ([1, 2, 3] as $run) {
            expect(fn () => $auth->getClient())->toThrow(RuntimeException::class, 'has expired');
        }
    });

    test('a later expiry alerts again after a new session was saved', function () {
        saveItchSession('old');
        $this->notifier->shouldReceive('send')->twice()->andReturnTrue();
        $auth = itchAuthService([signedOutResponse(), new Response(200), signedOutResponse()]);

        expect(fn () => $auth->getClient())->toThrow(RuntimeException::class, 'has expired');
        $auth->replaceSession('new');
        expect(fn () => $auth->getClient())->toThrow(RuntimeException::class, 'has expired');
    });

    test('an unclear dashboard response neither alerts nor changes the session', function (Response $response) {
        saveItchSession('saved');
        $this->notifier->shouldNotReceive('send');

        expect(fn () => itchAuthService([$response])->getClient())->toThrow(RuntimeException::class, 'Could not check the itch.io session');
        expect(savedItchCookie())->toBe('saved');
    })->with([
        'challenge' => [new Response(403)],
        'rate limit' => [new Response(429)],
        'outage' => [new Response(503)],
        'other redirect' => [new Response(302, ['Location' => 'https://itch.io/maintenance'])],
    ]);

    test('a missing session fails without calling itch', function () {
        $history = [];

        expect(fn () => itchAuthService([], $history)->getClient())->toThrow(RuntimeException::class, 'No itch.io session is saved');
        expect($history)->toBe([]);
    });

    test('a rejected cookie leaves the saved session in place', function () {
        saveItchSession('saved');

        expect(fn () => itchAuthService([signedOutResponse()])->replaceSession('wrong'))->toThrow(RuntimeException::class, 'did not accept');
        expect(savedItchCookie())->toBe('saved');
    });

    test('a saved cookie is encrypted and stays out of the audit log', function () {
        config(['audit.enabled' => true, 'audit.async' => false]);
        $auth = itchAuthService([new Response(200), new Response(200)]);
        $auth->replaceSession('first-secret');
        $auth->replaceSession('second-secret');

        expect(savedItchCookie())->toBe('second-secret')
            ->and(DB::table('itch_sessions')->value('cookies'))->not->toContain('second-secret')
            ->and(ChangeLog::where('entity_type', ItchSession::class)->exists())->toBeFalse();
    });
});

describe('ItchAuthService game ID extraction', function () {
    test('extracts game ID from game page', function () {
        $mockHandler = new MockHandler([
            new Response(200, [], '<html><meta name="itch:path" content="games/12345"></html>'),
        ]);

        $handlerStack = HandlerStack::create($mockHandler);
        $client = new Client(['handler' => $handlerStack]);

        $factory = $this->createMock(ItchHttpClientFactory::class);
        $factory->method('createCookieJar')->willReturn(new CookieJar);
        $factory->method('createClient')->willReturn($client);

        $service = new ItchAuthService($factory, app(DiscordAdminNotifier::class));

        expect($service->getGameId('https://example.itch.io/game'))->toBe(12345);
    });

    test('throws exception when game ID cannot be found', function () {
        $mockHandler = new MockHandler([
            new Response(200, [], '<html>No game ID here</html>'),
        ]);

        $handlerStack = HandlerStack::create($mockHandler);
        $client = new Client(['handler' => $handlerStack]);

        $factory = $this->createMock(ItchHttpClientFactory::class);
        $factory->method('createCookieJar')->willReturn(new CookieJar);
        $factory->method('createClient')->willReturn($client);

        $service = new ItchAuthService($factory, app(DiscordAdminNotifier::class));

        expect(fn () => $service->getGameId('https://example.itch.io/game'))
            ->toThrow(RuntimeException::class, 'Could not find game ID');
    });
});

describe('ItchAuthService CSRF token extraction', function () {
    test('extracts CSRF token from meta content attribute', function () {
        $mockHandler = new MockHandler([
            new Response(200, [], '<html><meta name="csrf_token" content="test-csrf-123"></html>'),
        ]);

        $handlerStack = HandlerStack::create($mockHandler);
        $client = new Client(['handler' => $handlerStack]);

        $factory = $this->createMock(ItchHttpClientFactory::class);
        $factory->method('createCookieJar')->willReturn(new CookieJar);
        $factory->method('createClient')->willReturn($client);

        $service = new ItchAuthService($factory, app(DiscordAdminNotifier::class));

        expect($service->getCsrfToken())->toBe('test-csrf-123');
    });

    test('falls back to CSRF token meta value attribute', function () {
        $mockHandler = new MockHandler([
            new Response(200, [], '<html><meta name="csrf_token" value="fallback-csrf-123"></html>'),
        ]);

        $handlerStack = HandlerStack::create($mockHandler);
        $client = new Client(['handler' => $handlerStack]);

        $factory = $this->createMock(ItchHttpClientFactory::class);
        $factory->method('createCookieJar')->willReturn(new CookieJar);
        $factory->method('createClient')->willReturn($client);

        $service = new ItchAuthService($factory, app(DiscordAdminNotifier::class));

        expect($service->getCsrfToken())->toBe('fallback-csrf-123');
    });

    test('returns null when CSRF token not found', function () {
        $mockHandler = new MockHandler([
            new Response(200, [], '<html>No CSRF token here</html>'),
        ]);

        $handlerStack = HandlerStack::create($mockHandler);
        $client = new Client(['handler' => $handlerStack]);

        $factory = $this->createMock(ItchHttpClientFactory::class);
        $factory->method('createCookieJar')->willReturn(new CookieJar);
        $factory->method('createClient')->willReturn($client);

        $service = new ItchAuthService($factory, app(DiscordAdminNotifier::class));

        expect($service->getCsrfToken())->toBeNull();
    });
});
