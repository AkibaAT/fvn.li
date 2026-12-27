<?php

declare(strict_types=1);

use App\Models\Game;
use App\Models\GameVersion;
use App\Models\ProcessedEvent;
use App\Services\GameDataSyncService;
use App\Services\ItchGameMetadataRefresher;
use App\Services\ItchHttpClientService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

function stubItchRefreshClient(): void
{
    $itchClient = Mockery::mock(ItchHttpClientService::class);
    $itchClient->shouldReceive('setMaxRetries')->andReturnSelf();
    $itchClient->shouldReceive('setBaseCooldown')->andReturnSelf();
    $itchClient->shouldReceive('executeWithRetry')
        ->andReturnUsing(function (callable $callback, string $operationName, ?callable $onSuccess = null) {
            $result = $callback();
            if ($onSuccess !== null) {
                $onSuccess($operationName);
            }

            return $result;
        });
    app()->instance(ItchHttpClientService::class, $itchClient);
}

test('metadata refresher parses itch.io Updated timestamp and ignores missing or malformed rows', function () {
    $game = Game::factory()->create([
        'platform' => 'itch_io',
        'is_visible' => true,
        'itch_page_updated_at' => null,
    ]);

    $refresher = app(ItchGameMetadataRefresher::class);

    $htmlWithUpdated = <<<'HTML'
        <html><body>
            <div class="game_info_panel_widget">
                <table>
                    <tr><td>Status</td><td><a href="#">In development</a></td></tr>
                    <tr><td>Updated</td><td><abbr title="21 December 2026 @ 20:51 UTC"><span class="icon icon-stopwatch"></span> 6 days ago</abbr></td></tr>
                </table>
            </div>
        </body></html>
    HTML;

    $refresher->refresh($game, $htmlWithUpdated);

    expect($game->itch_page_updated_at?->toDateTimeString())->toBe('2026-12-21 20:51:00');

    $htmlWithMalformed = <<<'HTML'
        <html><body>
            <div class="game_info_panel_widget">
                <table>
                    <tr><td>Updated</td><td><abbr title="not a valid date">soon</abbr></td></tr>
                </table>
            </div>
        </body></html>
    HTML;

    $refresher->refresh($game, $htmlWithMalformed);

    expect($game->itch_page_updated_at?->toDateTimeString())->toBe('2026-12-21 20:51:00');

    $freshGame = Game::factory()->create([
        'platform' => 'itch_io',
        'is_visible' => true,
        'itch_page_updated_at' => null,
    ]);
    $refresher->refresh($freshGame, '<html><body><div class="game_info_panel_widget"><table><tr><td>Status</td><td><a href="#">Released</a></td></tr></table></div></body></html>');

    expect($freshGame->itch_page_updated_at)->toBeNull();
});

test('games refresh auto-triggers version refresh and flags feedless when feed was active after upload', function () {
    Sleep::fake();
    Log::spy();
    Carbon::setTestNow(Carbon::parse('2026-12-27 20:00:00', 'UTC'));

    try {
        $game = Game::factory()->create([
            'platform' => 'itch_io',
            'is_visible' => true,
            'is_feedless' => false,
            'itch_page_updated_at' => Carbon::parse('2026-11-01 00:00:00', 'UTC'),
            'status' => 'In development',
        ]);

        GameVersion::factory()->for($game)->create([
            'version' => '1.0',
            'is_latest' => true,
            'published_at' => Carbon::parse('2026-11-01 00:00:00', 'UTC'),
        ]);

        $feedEvent = ProcessedEvent::create([
            'event_id' => 999999,
            'game_id' => 123456,
        ]);
        $feedEvent->timestamps = false;
        $feedEvent->created_at = Carbon::parse('2026-12-21 23:00:00', 'UTC');
        $feedEvent->updated_at = Carbon::parse('2026-12-21 23:00:00', 'UTC');
        $feedEvent->save();

        stubItchRefreshClient();

        $syncService = Mockery::mock(GameDataSyncService::class);
        $syncService->shouldReceive('setProgressReporter')->once()->andReturnSelf();
        $syncService->shouldReceive('refreshMetadata')
            ->once()
            ->andReturnUsing(function (Game $g): void {
                $g->itch_page_updated_at = Carbon::parse('2026-12-21 20:51:00', 'UTC');
            });
        $syncService->shouldReceive('refreshVersion')
            ->once()
            ->andReturnUsing(function (Game $g): void {
                GameVersion::factory()->for($g)->create([
                    'version' => '2.0',
                    'is_latest' => true,
                    'published_at' => Carbon::parse('2026-12-21 20:00:00', 'UTC'),
                ]);
            });
        $syncService->shouldReceive('clearHttpCache')->once();
        app()->instance(GameDataSyncService::class, $syncService);

        $this->artisan("games:refresh --game-id={$game->id} --update-metadata")
            ->expectsOutputToContain('Auto-enabling version refresh (itch.io page updated at 2026-12-21 20:51:00 UTC)')
            ->assertExitCode(0);

        $game->refresh();
        expect($game->is_feedless)->toBeTrue()
            ->and($game->itch_page_updated_at?->toDateTimeString())->toBe('2026-12-21 20:51:00')
            ->and($game->latestVersion?->version)->toBe('2.0');

        Log::shouldHaveReceived('info')
            ->with('Auto-flagged game as feedless after detecting missed update during metadata refresh', Mockery::on(
                fn (array $context): bool => $context['game_id'] === $game->id && $context['version'] === '2.0'
            ))
            ->once();
    } finally {
        Carbon::setTestNow();
    }
});

test('games refresh does not flag feedless when no processed feed event exists after upload', function () {
    Sleep::fake();
    Carbon::setTestNow(Carbon::parse('2026-12-27 20:00:00', 'UTC'));

    try {
        $game = Game::factory()->create([
            'platform' => 'itch_io',
            'is_visible' => true,
            'is_feedless' => false,
            'itch_page_updated_at' => Carbon::parse('2026-11-01 00:00:00', 'UTC'),
            'status' => 'In development',
        ]);

        GameVersion::factory()->for($game)->create([
            'version' => '1.0',
            'is_latest' => true,
            'published_at' => Carbon::parse('2026-11-01 00:00:00', 'UTC'),
        ]);

        $oldEvent = ProcessedEvent::create([
            'event_id' => 111111,
            'game_id' => 123456,
        ]);
        $oldEvent->timestamps = false;
        $oldEvent->created_at = Carbon::parse('2026-12-19 10:00:00', 'UTC');
        $oldEvent->updated_at = Carbon::parse('2026-12-19 10:00:00', 'UTC');
        $oldEvent->save();

        stubItchRefreshClient();

        $syncService = Mockery::mock(GameDataSyncService::class);
        $syncService->shouldReceive('setProgressReporter')->once()->andReturnSelf();
        $syncService->shouldReceive('refreshMetadata')
            ->once()
            ->andReturnUsing(function (Game $g): void {
                $g->itch_page_updated_at = Carbon::parse('2026-12-21 20:51:00', 'UTC');
            });
        $syncService->shouldReceive('refreshVersion')
            ->once()
            ->andReturnUsing(function (Game $g): void {
                GameVersion::factory()->for($g)->create([
                    'version' => '2.0',
                    'is_latest' => true,
                    'published_at' => Carbon::parse('2026-12-21 20:00:00', 'UTC'),
                ]);
            });
        $syncService->shouldReceive('clearHttpCache')->once();
        app()->instance(GameDataSyncService::class, $syncService);

        $this->artisan("games:refresh --game-id={$game->id} --update-metadata")->assertExitCode(0);

        $game->refresh();
        expect($game->is_feedless)->toBeFalse()
            ->and($game->itch_page_updated_at?->toDateTimeString())->toBe('2026-12-21 20:51:00')
            ->and($game->latestVersion?->version)->toBe('2.0');
    } finally {
        Carbon::setTestNow();
    }
});

test('games refresh skips version check on repeat run after description-only page update', function () {
    Sleep::fake();
    Carbon::setTestNow(Carbon::parse('2026-12-27 20:00:00', 'UTC'));

    try {
        $game = Game::factory()->create([
            'platform' => 'itch_io',
            'is_visible' => true,
            'is_feedless' => false,
            'itch_page_updated_at' => Carbon::parse('2026-11-01 00:00:00', 'UTC'),
            'status' => 'In development',
        ]);

        GameVersion::factory()->for($game)->create([
            'version' => '1.0',
            'is_latest' => true,
            'published_at' => Carbon::parse('2026-11-01 00:00:00', 'UTC'),
        ]);

        $feedEvent = ProcessedEvent::create([
            'event_id' => 222222,
            'game_id' => 123456,
        ]);
        $feedEvent->timestamps = false;
        $feedEvent->created_at = Carbon::parse('2026-12-25 00:00:00', 'UTC');
        $feedEvent->updated_at = Carbon::parse('2026-12-25 00:00:00', 'UTC');
        $feedEvent->save();

        stubItchRefreshClient();

        $syncService = Mockery::mock(GameDataSyncService::class);
        $syncService->shouldReceive('setProgressReporter')->twice()->andReturnSelf();
        $syncService->shouldReceive('refreshMetadata')
            ->twice()
            ->andReturnUsing(function (Game $g): void {
                $g->itch_page_updated_at = Carbon::parse('2026-12-20 12:00:00', 'UTC');
            });
        // Description-only change: no new version created, only called once
        $syncService->shouldReceive('refreshVersion')->once();
        $syncService->shouldReceive('clearHttpCache')->twice();
        app()->instance(GameDataSyncService::class, $syncService);

        $this->artisan("games:refresh --game-id={$game->id} --update-metadata")->assertExitCode(0);

        $game->refresh();
        expect($game->is_feedless)->toBeFalse()
            ->and($game->itch_page_updated_at?->toDateTimeString())->toBe('2026-12-20 12:00:00');

        // Second run with unchanged Updated timestamp must not call refreshVersion again
        $this->artisan("games:refresh --game-id={$game->id} --update-metadata")->assertExitCode(0);
    } finally {
        Carbon::setTestNow();
    }
});

test('games refresh defers page-update version checks within the 2 hour grace window', function () {
    Sleep::fake();
    Carbon::setTestNow(Carbon::parse('2026-12-27 20:00:00', 'UTC'));

    try {
        $game = Game::factory()->create([
            'platform' => 'itch_io',
            'is_visible' => true,
            'is_feedless' => false,
            'itch_page_updated_at' => Carbon::parse('2026-11-01 00:00:00', 'UTC'),
            'status' => 'In development',
        ]);

        GameVersion::factory()->for($game)->create([
            'version' => '1.0',
            'is_latest' => true,
            'published_at' => Carbon::parse('2026-11-01 00:00:00', 'UTC'),
        ]);

        stubItchRefreshClient();

        $syncService = Mockery::mock(GameDataSyncService::class);
        $syncService->shouldReceive('setProgressReporter')->once()->andReturnSelf();
        $syncService->shouldReceive('refreshMetadata')
            ->once()
            ->andReturnUsing(function (Game $g): void {
                $g->itch_page_updated_at = Carbon::parse('2026-12-27 19:00:00', 'UTC');
            });
        $syncService->shouldNotReceive('refreshVersion');
        $syncService->shouldReceive('clearHttpCache')->once();
        app()->instance(GameDataSyncService::class, $syncService);

        $this->artisan("games:refresh --game-id={$game->id} --update-metadata")->assertExitCode(0);

        $game->refresh();
        expect($game->itch_page_updated_at?->toDateTimeString())->toBe('2026-11-01 00:00:00')
            ->and($game->is_feedless)->toBeFalse();
    } finally {
        Carbon::setTestNow();
    }
});

test('games refresh preserves previous itch_page_updated_at when auto-triggered version refresh fails', function () {
    Sleep::fake();
    Carbon::setTestNow(Carbon::parse('2026-12-27 20:00:00', 'UTC'));

    try {
        $game = Game::factory()->create([
            'platform' => 'itch_io',
            'is_visible' => true,
            'is_feedless' => false,
            'itch_page_updated_at' => Carbon::parse('2026-11-01 00:00:00', 'UTC'),
            'status' => 'In development',
        ]);

        GameVersion::factory()->for($game)->create([
            'version' => '1.0',
            'is_latest' => true,
            'published_at' => Carbon::parse('2026-11-01 00:00:00', 'UTC'),
        ]);

        stubItchRefreshClient();

        $syncService = Mockery::mock(GameDataSyncService::class);
        $syncService->shouldReceive('setProgressReporter')->once()->andReturnSelf();
        $syncService->shouldReceive('refreshMetadata')
            ->once()
            ->andReturnUsing(function (Game $g): void {
                $g->itch_page_updated_at = Carbon::parse('2026-12-21 20:51:00', 'UTC');
            });
        $syncService->shouldReceive('refreshVersion')
            ->once()
            ->andThrow(new RuntimeException('uploads api failed'));
        $syncService->shouldReceive('clearHttpCache')->once();
        app()->instance(GameDataSyncService::class, $syncService);

        $this->artisan("games:refresh --game-id={$game->id} --update-metadata")->assertExitCode(1);

        $game->refresh();
        expect($game->itch_page_updated_at?->toDateTimeString())->toBe('2026-11-01 00:00:00')
            ->and($game->error)->toBe('uploads api failed')
            ->and($game->is_feedless)->toBeFalse();
    } finally {
        Carbon::setTestNow();
    }
});
