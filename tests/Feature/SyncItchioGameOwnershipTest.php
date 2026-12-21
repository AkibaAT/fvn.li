<?php

use App\Jobs\SyncItchioGameOwnership;
use App\Models\SocialAccount;
use App\Models\User;
use App\Services\ItchioGameOwnershipSyncService;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;

function itchioAccountWithGames(): SocialAccount
{
    return SocialAccount::create([
        'user_id' => User::factory()->create()->id,
        'provider_name' => 'itchio',
        'provider_id' => 'itchio-1',
        'token' => 'secret-token',
        'itchio_game_ids' => [1],
    ]);
}

function itchioSyncService(Response $response): ItchioGameOwnershipSyncService
{
    return new ItchioGameOwnershipSyncService(new Client(['handler' => HandlerStack::create(new MockHandler([$response]))]));
}

test('the job stores the games returned by itch.io', function () {
    $account = itchioAccountWithGames();

    (new SyncItchioGameOwnership($account))->handle(itchioSyncService(new Response(200, [], '{"games":[{"id":42},{"id":43}]}')));

    expect($account->fresh()->itchio_game_ids)->toBe([42, 43]);
});

test('a failed request keeps the stored games and hides the token', function () {
    $account = itchioAccountWithGames();

    try {
        (new SyncItchioGameOwnership($account))->handle(itchioSyncService(new Response(502)));
        $this->fail('The job must fail so the queue retries it.');
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('itch.io games request failed.')
            ->and((string) $exception)->not->toContain('secret-token')
            ->and($account->fresh()->itchio_game_ids)->toBe([1]);
    }
});

test('the queued payload omits the access token', function () {
    expect(serialize(new SyncItchioGameOwnership(itchioAccountWithGames())))->not->toContain('secret-token');
});
