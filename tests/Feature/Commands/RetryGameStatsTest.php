<?php

use App\Models\Game;
use App\Models\GameVersion;
use App\Services\GameDataSyncService;
use App\Services\ItchAuthService;
use GuzzleHttp\Client;

it('retries only due eligible current versions and remembers a failed retry', function () {
    $this->mock(ItchAuthService::class)->shouldReceive('getClient')->once()->andReturn(new Client);
    $eligible = ['platform' => 'itch_io', 'is_visible' => true, 'is_paid' => false,
        'is_stats_extraction_disabled' => false, 'game_engine' => 'unknown'];
    $game = Game::factory()->create($eligible);
    $version = GameVersion::factory()->for($game)->create(['is_latest' => true, 'version' => '1.2']);
    foreach ([['is_paid' => true], ['is_stats_extraction_disabled' => true], ['game_engine' => 'Unity'], ['is_visible' => false]] as $override) {
        GameVersion::factory()->for(Game::factory()->create(array_merge($eligible, $override)))
            ->create(['is_latest' => true, 'version' => '1.2']);
    }
    foreach ([['stats_skipped' => true], ['stats_attempts' => 5], ['stats_retry_at' => now()->addDay()]] as $state) {
        GameVersion::factory()->for(Game::factory()->create($eligible))
            ->create(array_merge(['is_latest' => true, 'version' => '1.2'], $state));
    }
    $sync = Mockery::mock(GameDataSyncService::class);
    $sync->shouldReceive('refreshVersion')->once()
        ->withArgs(fn (Game $candidate) => $candidate->is($game))
        ->andThrow(new RuntimeException('Uploads temporarily unavailable'));
    app()->instance(GameDataSyncService::class, $sync);

    $this->artisan('games:retry-stats')->assertSuccessful();
    expect($version->refresh()->stats_attempts)->toBe(1)
        ->and($version->stats_error)->toBe('Uploads temporarily unavailable')
        ->and($version->stats_retry_at)->not->toBeNull();
    $this->artisan('games:retry-stats')->assertSuccessful();
});

it('does not count an expired itch session as a failed attempt', function () {
    $game = Game::factory()->create(['platform' => 'itch_io', 'is_visible' => true, 'is_paid' => false,
        'is_stats_extraction_disabled' => false, 'game_engine' => 'unknown']);
    $version = GameVersion::factory()->for($game)->create(['is_latest' => true, 'version' => '1.2']);
    $this->mock(ItchAuthService::class)->shouldReceive('getClient')->once()->andThrow(new RuntimeException('expired'));

    $this->artisan('games:retry-stats')->expectsOutput('expired')->assertFailed();

    expect($version->refresh()->stats_attempts)->toBe(0);
});
