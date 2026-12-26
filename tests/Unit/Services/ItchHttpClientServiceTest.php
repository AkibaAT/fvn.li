<?php

declare(strict_types=1);

use App\Services\ItchHttpClientFactory;
use App\Services\ItchHttpClientService;
use App\Services\ItchUrlSafetyValidator;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;

function itchClientServiceForResponses(array $responses, int $maxRetries = 0, int $baseCooldown = 0): ItchHttpClientService
{
    $client = new Client(['handler' => HandlerStack::create(new MockHandler($responses))]);

    $factory = Mockery::mock(ItchHttpClientFactory::class);
    $factory->shouldReceive('createClient')->andReturn($client);

    $urlSafetyValidator = Mockery::mock(ItchUrlSafetyValidator::class);
    $urlSafetyValidator->shouldReceive('validate')->byDefault();

    return new ItchHttpClientService($factory, $urlSafetyValidator, $maxRetries, $baseCooldown);
}

it('sends anonymous GET POST PUT and DELETE requests without throwing on 4xx responses', function () {
    $service = itchClientServiceForResponses([
        new Response(200, [], '{"ok":true}'),
        new Response(201, [], '{"created":true}'),
        new Response(204, [], ''),
        new Response(404, [], 'Not found'),
    ]);

    expect($service->get('https://api.itch.io/test', [], true)->getStatusCode())->toBe(200)
        ->and($service->post('https://api.itch.io/test', ['json' => ['a' => 1]], true)->getStatusCode())->toBe(201)
        ->and($service->put('https://api.itch.io/test', ['json' => ['a' => 2]], true)->getStatusCode())->toBe(204)
        ->and($service->delete('https://api.itch.io/test', [], true)->getStatusCode())->toBe(404);
});

it('retries server errors and returns the eventual response', function () {
    $service = itchClientServiceForResponses([
        new Response(500, [], 'Server error'),
        new Response(502, [], 'Bad gateway'),
        new Response(200, [], 'Recovered'),
    ], maxRetries: 2, baseCooldown: 0);

    $response = $service->get('https://api.itch.io/test', [], true);

    expect($response->getStatusCode())->toBe(200)
        ->and($response->getBody()->getContents())->toBe('Recovered');
});

it('returns the final server error response after retries are exhausted', function () {
    $service = itchClientServiceForResponses([
        new Response(500, [], 'Server error'),
    ], maxRetries: 0, baseCooldown: 0);

    $response = $service->get('https://api.itch.io/test', [], true);

    expect($response->getStatusCode())->toBe(500);
});

it('throws immediately for exhausted 429 responses without sleeping', function () {
    $service = itchClientServiceForResponses([
        new Response(429, ['Retry-After' => '60'], 'Too many requests'),
    ], maxRetries: 0, baseCooldown: 0);

    expect(fn () => $service->get('https://api.itch.io/test', [], true))
        ->toThrow(Exception::class, '429 Too Many Requests');
});

it('caps remote retry after cooldown values', function () {
    $service = itchClientServiceForResponses([], maxRetries: 1, baseCooldown: 0);
    $method = new ReflectionMethod($service, 'calculateRateLimitCooldown');
    $method->setAccessible(true);

    expect($method->invoke($service, new Response(429, ['Retry-After' => '3600']), 1))->toBe(300)
        ->and($method->invoke($service, new Response(429, []), 1))->toBe(30);
});

it('throws network exceptions that are not retryable rate limits', function () {
    $service = itchClientServiceForResponses([
        new RequestException('Network error', new Request('GET', 'https://api.itch.io/test')),
    ]);

    expect(fn () => $service->get('https://api.itch.io/test', [], true))
        ->toThrow(RequestException::class, 'Network error');
});

it('fails on a Cloudflare challenge instead of returning its page', function () {
    $service = itchClientServiceForResponses([
        new Response(403, ['cf-mitigated' => 'challenge'], '<title>Just a moment...</title>'),
    ], maxRetries: 2);

    expect(fn () => $service->get('https://creator.itch.io/game', [], true))
        ->toThrow(RuntimeException::class, 'Cloudflare challenged the request to https://creator.itch.io/game');
});

it('validates every redirect target', function () {
    $client = new Client(['handler' => HandlerStack::create(new MockHandler([
        new Response(301, ['Location' => 'https://renamed.itch.io/game']),
        new Response(200, [], 'Renamed game'),
        new Response(302, ['Location' => 'https://redis/']),
        new Response(200, [], 'Internal page'),
    ]))]);
    $factory = Mockery::mock(ItchHttpClientFactory::class);
    $factory->shouldReceive('createClient')->andReturn($client);
    $validator = Mockery::mock(ItchUrlSafetyValidator::class);
    $validator->shouldReceive('validate')->with('https://creator.itch.io/game')->twice();
    $validator->shouldReceive('validate')->with('https://renamed.itch.io/game')->once();
    $validator->shouldReceive('validate')->with('https://redis/')->once()->andThrow(new InvalidArgumentException('Untrusted itch.io host: redis'));
    $service = new ItchHttpClientService($factory, $validator);

    expect((string) $service->get('https://creator.itch.io/game', [], true)->getBody())->toBe('Renamed game')
        ->and(fn () => $service->get('https://creator.itch.io/game', [], true))
        ->toThrow(InvalidArgumentException::class, 'Untrusted itch.io host: redis');
});

it('rejects unsafe URLs before fetching them', function (string $url) {
    $factory = Mockery::mock(ItchHttpClientFactory::class);
    $factory->shouldReceive('createClient')->andReturn(new Client);

    $urlSafetyValidator = Mockery::mock(ItchUrlSafetyValidator::class);
    $urlSafetyValidator->shouldReceive('validate')
        ->with($url)
        ->once()
        ->andThrow(new InvalidArgumentException('Unsafe itch URL'));

    $service = new ItchHttpClientService($factory, $urlSafetyValidator);

    expect(fn () => $service->get($url, [], true))
        ->toThrow(InvalidArgumentException::class, 'Unsafe itch URL');
})->with([
    'localhost' => ['http://127.0.0.1:7777/internal-admin'],
    'docker service name' => ['http://redis:6379/'],
    'external non-itch host' => ['https://evil.example/page'],
]);

it('executes callbacks with success and error hooks', function () {
    $service = itchClientServiceForResponses([]);
    $success = [];
    $errors = [];

    expect($service->executeWithRetry(
        fn () => 'done',
        'sample operation',
        function (string $operation) use (&$success) {
            $success[] = $operation;
        }
    ))->toBe('done')
        ->and($success)->toBe(['sample operation']);

    try {
        $service->executeWithRetry(
            fn () => throw new RuntimeException('failed'),
            'failing operation',
            null,
            function (string $operation, string $message) use (&$errors) {
                $errors[] = [$operation, $message];
            }
        );

        $this->fail('Expected the failing operation to throw.');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('failed');
    }

    expect($errors)->toBe([['failing operation', 'failed']]);
});

it('resolves with string retry configuration from environment-backed config', function () {
    config([
        'services.itch.max_retries' => '7',
        'services.itch.retry_cooldown' => '45',
    ]);
    app()->forgetInstance(ItchHttpClientService::class);

    $service = app(ItchHttpClientService::class);
    $reflection = new ReflectionClass($service);

    expect($service)->toBeInstanceOf(ItchHttpClientService::class)
        ->and($reflection->getProperty('maxRetries')->getValue($service))->toBe(7)
        ->and($reflection->getProperty('baseCooldown')->getValue($service))->toBe(45);
});
