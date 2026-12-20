<?php

declare(strict_types=1);

use App\Models\ClickStat;
use App\Models\ClickStatDailySummary;
use App\Models\Game;
use App\Models\User;
use App\Services\BotDetectionService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function makeClickRow(Game $game, array $attributes = []): ClickStat
{
    return ClickStat::create(array_merge([
        'game_id' => $game->id,
        'user_id' => null,
        'type' => ClickStat::TYPE_PAGE_VIEW,
        'link_id' => null,
        'session_id' => 'sess-' . uniqid(),
        'ip_address' => '203.0.113.0',
        'user_agent' => 'Test Browser',
        'clicked_at' => now(),
        'bot_reason' => null,
    ], $attributes));
}

it('dry-runs bot pruning and human rollup without modifying rows', function () {
    $game = Game::factory()->create();

    makeClickRow($game, [
        'bot_reason' => BotDetectionService::REASON_CRAWLER_UA,
        'clicked_at' => now()->subDays(45),
    ]);
    makeClickRow($game, [
        'clicked_at' => now()->subDays(100),
    ]);

    $this->artisan('analytics:prune-click-stats', ['--dry-run' => true])
        ->expectsOutput('DRY RUN MODE - No data will be modified')
        ->assertExitCode(0);

    expect(ClickStat::count())->toBe(2)
        ->and(ClickStatDailySummary::count())->toBe(0);
});

it('prunes expired bot rows while keeping recent bot rows and human rows', function () {
    $game = Game::factory()->create();

    $oldBot = makeClickRow($game, [
        'bot_reason' => BotDetectionService::REASON_CRAWLER_UA,
        'clicked_at' => now()->subDays(40),
    ]);
    $recentBot = makeClickRow($game, [
        'bot_reason' => BotDetectionService::REASON_SESSION_CHURN,
        'clicked_at' => now()->subDays(5),
    ]);
    $oldHuman = makeClickRow($game, [
        'clicked_at' => now()->subDays(40),
    ]);

    $this->artisan('analytics:prune-click-stats', [
        '--bots-only' => true,
        '--bot-days' => 30,
    ])->assertExitCode(0);

    expect(ClickStat::whereKey($oldBot->id)->exists())->toBeFalse()
        ->and(ClickStat::whereKey($recentBot->id)->exists())->toBeTrue()
        ->and(ClickStat::whereKey($oldHuman->id)->exists())->toBeTrue();
});

it('rolls up old human rows into daily summaries and merges seamlessly with recent raw stats', function () {
    $user = User::factory()->create();
    $user->socialAccounts()->create([
        'provider_name' => 'itchio',
        'provider_id' => '999',
        'provider_data' => [
            'username' => 'creator',
            'url' => 'https://creator.itch.io',
        ],
    ]);

    $game = Game::factory()->create([
        'name' => 'Rollup VN',
        'platform' => 'itch_io',
        'is_visible' => true,
        'url' => ['itch_io' => 'https://creator.itch.io/rollup-vn'],
        'additional_links' => [
            ['id' => 'patreon', 'name' => 'Patreon', 'url' => 'https://patreon.com/creator'],
        ],
    ]);

    $oldDay = now()->subDays(100)->startOfDay();
    $recentDay = now()->subDays(5)->startOfDay();

    // Old day: 2 page views from same visitor (1 unique) + 1 page view from another visitor (1 unique)
    makeClickRow($game, [
        'type' => ClickStat::TYPE_PAGE_VIEW,
        'ip_address' => '198.51.100.0',
        'user_agent' => 'Visitor A',
        'clicked_at' => $oldDay->copy()->addHours(2),
    ]);
    makeClickRow($game, [
        'type' => ClickStat::TYPE_PAGE_VIEW,
        'ip_address' => '198.51.100.0',
        'user_agent' => 'Visitor A',
        'clicked_at' => $oldDay->copy()->addHours(4),
    ]);
    makeClickRow($game, [
        'type' => ClickStat::TYPE_PAGE_VIEW,
        'ip_address' => '203.0.113.0',
        'user_agent' => 'Visitor B',
        'clicked_at' => $oldDay->copy()->addHours(6),
    ]);
    // Old day: 1 external project click + 2 custom link clicks from 1 visitor
    makeClickRow($game, [
        'type' => ClickStat::TYPE_EXTERNAL_PROJECT,
        'ip_address' => '198.51.100.0',
        'user_agent' => 'Visitor A',
        'clicked_at' => $oldDay->copy()->addHours(7),
    ]);
    makeClickRow($game, [
        'type' => ClickStat::TYPE_CUSTOM_LINK,
        'link_id' => 'patreon',
        'ip_address' => '198.51.100.0',
        'user_agent' => 'Visitor A',
        'clicked_at' => $oldDay->copy()->addHours(8),
    ]);
    makeClickRow($game, [
        'type' => ClickStat::TYPE_CUSTOM_LINK,
        'link_id' => 'patreon',
        'ip_address' => '198.51.100.0',
        'user_agent' => 'Visitor A',
        'clicked_at' => $oldDay->copy()->addHours(9),
    ]);
    // Old day bot row should NOT enter daily summaries
    makeClickRow($game, [
        'type' => ClickStat::TYPE_PAGE_VIEW,
        'bot_reason' => BotDetectionService::REASON_CRAWLER_UA,
        'clicked_at' => $oldDay->copy()->addHours(10),
    ]);

    // Recent day (within retention): 1 page view + 1 custom link click
    makeClickRow($game, [
        'type' => ClickStat::TYPE_PAGE_VIEW,
        'ip_address' => '192.0.2.0',
        'user_agent' => 'Visitor C',
        'clicked_at' => $recentDay->copy()->addHours(3),
    ]);
    makeClickRow($game, [
        'type' => ClickStat::TYPE_CUSTOM_LINK,
        'link_id' => 'patreon',
        'ip_address' => '192.0.2.0',
        'user_agent' => 'Visitor C',
        'clicked_at' => $recentDay->copy()->addHours(4),
    ]);

    // Run rollup + bot prune twice to verify idempotency
    $this->artisan('analytics:prune-click-stats', ['--bot-days' => 30, '--raw-days' => 90])
        ->assertExitCode(0);
    $this->artisan('analytics:prune-click-stats', ['--bot-days' => 30, '--raw-days' => 90])
        ->assertExitCode(0);

    // Only the 2 recent raw rows remain; old bot row is deleted; 3 summary rows created
    expect(ClickStat::count())->toBe(2)
        ->and(ClickStatDailySummary::count())->toBe(3);

    // All-time game stats combine rolled-up + recent raw rows
    $allTime = ClickStat::getGameStats($game->id);
    expect($allTime['page_views_total'])->toBe(4)
        ->and($allTime['page_views_unique'])->toBe(3)
        ->and($allTime['external_project_total'])->toBe(1)
        ->and($allTime['external_project_unique'])->toBe(1)
        ->and($allTime['custom_links']['patreon']['total_clicks'])->toBe(3)
        ->and($allTime['custom_links']['patreon']['unique_clicks'])->toBe(2);

    // 30-day window only reflects recent rows
    $last30 = ClickStat::getGameStats($game->id, now()->subDays(30));
    expect($last30['page_views_total'])->toBe(1)
        ->and($last30['external_project_total'])->toBe(0)
        ->and($last30['custom_links']['patreon']['total_clicks'])->toBe(1);

    // Daily stats across 120 days include both the rolled-up day and recent day
    $daily = collect(ClickStat::getDailyStats($game->id, 120));
    $oldDayStats = $daily->firstWhere('date', $oldDay->format('Y-m-d'));
    $recentDayStats = $daily->firstWhere('date', $recentDay->format('Y-m-d'));

    expect($oldDayStats['page_views_total'])->toBe(3)
        ->and($oldDayStats['page_views_unique'])->toBe(2)
        ->and($oldDayStats['external_project_total'])->toBe(1)
        ->and($oldDayStats['custom_links_total'])->toBe(2)
        ->and($oldDayStats['custom_links_unique'])->toBe(1)
        ->and($oldDayStats['custom_links_breakdown']['patreon'])->toBe(['total' => 2, 'unique' => 1])
        ->and($recentDayStats['page_views_total'])->toBe(1)
        ->and($recentDayStats['custom_links_total'])->toBe(1);

    // Link stats across 120 days include both rolled-up and recent custom link clicks
    $linkStats = collect(ClickStat::getLinkStats($game->id, 120))->firstWhere('link_id', 'patreon');
    expect($linkStats['total_clicks'])->toBe(3)
        ->and($linkStats['unique_clicks'])->toBe(2)
        ->and($linkStats['daily_clicks'][$oldDay->format('Y-m-d')])->toBe(2)
        ->and($linkStats['daily_clicks'][$recentDay->format('Y-m-d')])->toBe(1);

    // GDPR owner export combines rolled-up + recent raw rows
    $export = ClickStat::exportUserOwnedGameStats($user->id);
    $exportedGame = collect($export['games_tracked'])->firstWhere('game_name', 'Rollup VN');
    expect($export['total_entries'])->toBe(8)
        ->and($exportedGame['total_clicks'])->toBe(8)
        ->and($exportedGame['page_views'])->toBe(4)
        ->and($exportedGame['external_project_clicks'])->toBe(1)
        ->and($exportedGame['custom_link_clicks'])->toBe(3)
        ->and($exportedGame['first_tracked'])->not->toBeNull()
        ->and($exportedGame['last_tracked'])->not->toBeNull();
});
