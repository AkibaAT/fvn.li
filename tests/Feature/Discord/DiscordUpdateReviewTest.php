<?php

declare(strict_types=1);

use App\Models\DiscordNotificationHistory;
use App\Models\Game;
use App\Models\GameVersion;
use App\Models\VersionLanguageStats;
use App\Services\Discord\DiscordUpdateReviewService;
use App\Services\MultiServerNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\DiscordCatalogScenario;

uses(RefreshDatabase::class);

describe('Discord update review', function () {
    test('staff-approved update flow publishes after stats arrive and a moderator approves', function () {
        $token = DiscordCatalogScenario::botToken();
        $server = DiscordCatalogScenario::server();

        Game::unsetEventDispatcher();
        $game = Game::factory()->create([
            'name' => 'Paid Steam WIP VN',
            'slug' => 'paid-steam-wip-vn',
            'platform' => 'steam',
            'itch_id' => null,
            'steam_app_id' => 555111,
            'url' => ['steam' => 'https://store.steampowered.com/app/555111/Paid_Steam_WIP_VN/'],
            'status' => 'In development',
            'is_paid' => true,
            'is_visible' => true,
        ]);

        $v1 = GameVersion::factory()->create([
            'game_id' => $game->id,
            'version' => '0.1',
            'published_at' => now()->subDays(10),
            'is_latest' => false,
            'stats_completed_at' => now()->subDays(10),
        ]);
        VersionLanguageStats::create([
            'game_version_id' => $v1->id,
            'iso_code' => 'eng',
            'words' => 10000,
            'blocks' => 500,
        ]);

        DB::table('discord_server_games')->insert([
            'discord_server_id' => $server->id,
            'game_id' => $game->id,
            'last_announced_at' => now()->subDays(10),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $v2 = GameVersion::factory()->latest()->create([
            'game_id' => $game->id,
            'version' => '0.2',
            'devlog' => 'https://store.steampowered.com/news/app/555111/view/1',
            'published_at' => now()->subMinutes(5),
            'stats_completed_at' => null,
            'stats_skipped' => false,
        ]);

        $service = app(MultiServerNotificationService::class);

        $service->queueGameUpdate($game, $v2);
        expect(DiscordNotificationHistory::count())->toBe(0);

        VersionLanguageStats::create([
            'game_version_id' => $v2->id,
            'iso_code' => 'eng',
            'words' => 12500,
            'blocks' => 580,
        ]);
        $v2->forceFill(['stats_completed_at' => now()])->saveQuietly();

        $this->artisan('notifications:queue-game-updates', ['--days' => 1])->assertSuccessful();

        $notification = DiscordNotificationHistory::firstOrFail();
        expect($notification->channel_id)->toBe('ch-news')
            ->and($notification->approval_channel_id)->toBe('ch-review')
            ->and($notification->delivery_status)->toBe('pending')
            ->and($notification->is_crosspost)->toBeTrue()
            ->and($notification->payload['embeds'][0]['fields'][1]['value'])->toContain('+2,500 words (+80 dialogue blocks)')
            ->and($notification->payload['embeds'][0]['description'])->toContain('under 28-day cooldown')
            ->and($notification->payload['components'][0]['components'][0]['custom_id'])->toBe("news_approve:{$notification->id}");

        $poll1 = $this->withToken($token)->getJson('/api/bot/servers/pending-notifications');
        $poll1->assertOk()
            ->assertJsonCount(1, 'notifications')
            ->assertJsonPath('notifications.0.channel_id', 'ch-review')
            ->assertJsonPath('notifications.0.is_approval_review', true)
            ->assertJsonPath('notifications.0.is_crosspost', false);

        $this->withToken($token)->postJson("/api/bot/servers/notifications/{$notification->id}/delivered", [
            'batch_key' => $poll1->json('batch_key'),
            'message_id' => 'review-msg-100',
        ])->assertOk();

        $notification->refresh();
        expect($notification->delivery_status)->toBe('awaiting_approval')
            ->and($notification->approval_message_id)->toBe('review-msg-100');

        $this->withToken($token)->postJson("/api/bot/servers/{$server->discord_server_id}/notifications/{$notification->id}/approve", [
            'reviewer_discord_id' => '123456789012345678',
            'title' => 'Paid Steam WIP VN: Chapter 2 Release',
        ])->assertOk()->assertJsonPath('notification.delivery_status', 'pending');

        $poll2 = $this->withToken($token)->getJson('/api/bot/servers/pending-notifications');
        $poll2->assertOk()
            ->assertJsonCount(1, 'notifications')
            ->assertJsonPath('notifications.0.channel_id', 'ch-news')
            ->assertJsonPath('notifications.0.is_approval_review', false)
            ->assertJsonPath('notifications.0.is_crosspost', true)
            ->assertJsonPath('notifications.0.payload.embeds.0.title', 'Paid Steam WIP VN: Chapter 2 Release');

        $this->withToken($token)->postJson("/api/bot/servers/notifications/{$notification->id}/delivered", [
            'batch_key' => $poll2->json('batch_key'),
            'message_id' => 'news-msg-200',
        ])->assertOk();

        $notification->refresh();
        expect($notification->delivery_status)->toBe('sent')
            ->and($notification->message_id)->toBe('news-msg-200')
            ->and($notification->reviewed_by_discord_id)->toBe('123456789012345678');
    });

    test('is_no_text_update_auto_dismissed automatically dismisses zero-word builds', function () {
        $server = DiscordCatalogScenario::server(['is_no_text_update_auto_dismissed' => true]);

        Game::unsetEventDispatcher();
        $game = Game::factory()->create([
            'name' => 'Zero Word Update VN',
            'slug' => 'zero-word-update-vn',
            'status' => 'In development',
            'is_visible' => true,
        ]);
        $v1 = GameVersion::factory()->create(['game_id' => $game->id, 'version' => '1.0', 'published_at' => now()->subDays(40), 'is_latest' => false, 'stats_completed_at' => now()->subDays(40)]);
        $v2 = GameVersion::factory()->latest()->create(['game_id' => $game->id, 'version' => '1.0.1', 'published_at' => now(), 'stats_completed_at' => now()]);

        VersionLanguageStats::create(['game_version_id' => $v1->id, 'iso_code' => 'eng', 'words' => 5000, 'blocks' => 200]);
        VersionLanguageStats::create(['game_version_id' => $v2->id, 'iso_code' => 'eng', 'words' => 5000, 'blocks' => 200]);

        app(MultiServerNotificationService::class)->queueGameUpdate($game, $v2);

        $history = DiscordNotificationHistory::firstOrFail();
        expect($history->delivery_status)->toBe('dismissed')
            ->and($history->error_message)->toBe('auto_dismissed_no_text_change');
    });

    test('late stats completion queues an in-place edit on awaiting_approval review cards', function () {
        $token = DiscordCatalogScenario::botToken();
        $server = DiscordCatalogScenario::server();

        Game::unsetEventDispatcher();
        $game = Game::factory()->create([
            'name' => 'Late Stats VN',
            'slug' => 'late-stats-vn',
            'status' => 'In development',
            'is_visible' => true,
        ]);

        $v1 = GameVersion::factory()->create([
            'game_id' => $game->id,
            'version' => '0.1',
            'published_at' => now()->subDays(45),
            'is_latest' => false,
            'stats_completed_at' => now()->subDays(45),
        ]);
        VersionLanguageStats::create([
            'game_version_id' => $v1->id,
            'iso_code' => 'eng',
            'words' => 10000,
            'blocks' => 500,
        ]);

        $v2 = GameVersion::factory()->latest()->create([
            'game_id' => $game->id,
            'version' => '0.2',
            'published_at' => now()->subHours(2),
            'stats_completed_at' => null,
            'stats_skipped' => false,
        ]);

        app(MultiServerNotificationService::class)->queueGameUpdate($game, $v2);

        $poll1 = $this->withToken($token)->getJson('/api/bot/servers/pending-notifications');
        $poll1->assertOk()->assertJsonCount(1, 'notifications');
        $notifId = $poll1->json('notifications.0.id');

        $this->withToken($token)->postJson("/api/bot/servers/notifications/{$notifId}/delivered", [
            'batch_key' => $poll1->json('batch_key'),
            'message_id' => 'review-msg-late-1',
        ])->assertOk();

        VersionLanguageStats::create([
            'game_version_id' => $v2->id,
            'iso_code' => 'eng',
            'words' => 13500,
            'blocks' => 680,
        ]);
        $v2->forceFill(['stats_completed_at' => now()])->saveQuietly();

        $updatedCount = app(DiscordUpdateReviewService::class)->refreshCardsForVersion($v2);
        expect($updatedCount)->toBe(1);

        $poll2 = $this->withToken($token)->getJson('/api/bot/servers/pending-notifications');
        $poll2->assertOk()
            ->assertJsonCount(1, 'notifications')
            ->assertJsonPath('notifications.0.channel_id', 'ch-review')
            ->assertJsonPath('notifications.0.delivery_mode', 'edit')
            ->assertJsonPath('notifications.0.message_id', 'review-msg-late-1')
            ->assertJsonPath('notifications.0.is_approval_review', true);

        $fields = collect($poll2->json('notifications.0.payload.embeds.0.fields'));
        expect((string) $fields->firstWhere('name', 'Text Content Diff')['value'])->toContain('+3,500 words');

        $this->withToken($token)->postJson("/api/bot/servers/notifications/{$notifId}/delivered", [
            'batch_key' => $poll2->json('batch_key'),
            'message_id' => 'review-msg-late-1',
        ])->assertOk();

        $notif = DiscordNotificationHistory::findOrFail($notifId);
        expect($notif->delivery_status)->toBe('awaiting_approval')
            ->and($notif->delivery_mode)->toBe('send')
            ->and($notif->approval_message_id)->toBe('review-msg-late-1');
    });

    test('new game initial version is not duplicated as an update announcement on all-mode servers while v2 is announced', function () {
        $server = DiscordCatalogScenario::server([
            'is_update_approval_required' => false,
            'update_cooldown_days' => 0,
        ]);

        Game::unsetEventDispatcher();
        $game = Game::factory()->create([
            'name' => 'Brand New VN',
            'slug' => 'brand-new-vn',
            'status' => 'In development',
            'is_visible' => true,
        ]);
        $v1 = GameVersion::factory()->latest()->create([
            'game_id' => $game->id,
            'version' => '0.1',
            'published_at' => now()->subMinutes(10),
        ]);

        $service = app(MultiServerNotificationService::class);

        $service->queueNewGame($game);
        expect(DiscordNotificationHistory::where('notification_type', 'new_game')->count())->toBe(1);

        $this->artisan('notifications:queue-game-updates', ['--days' => 1])->assertSuccessful();
        expect(DiscordNotificationHistory::where('notification_type', 'update')->count())->toBe(0);

        $v1->forceFill(['is_latest' => false])->saveQuietly();
        $v2 = GameVersion::factory()->latest()->create([
            'game_id' => $game->id,
            'version' => '0.2',
            'published_at' => now(),
        ]);

        $service->queueGameUpdate($game->fresh(), $v2);
        expect(DiscordNotificationHistory::where('notification_type', 'update')->where('game_version_id', $v2->id)->count())->toBe(1);
    });

    test('failed late-stats edit leaves review card awaiting_approval and still approvable', function () {
        $token = DiscordCatalogScenario::botToken();
        $server = DiscordCatalogScenario::server();

        Game::unsetEventDispatcher();
        $game = Game::factory()->create([
            'name' => 'Edit Failure VN',
            'slug' => 'edit-failure-vn',
            'status' => 'In development',
            'is_visible' => true,
        ]);
        $v1 = GameVersion::factory()->create(['game_id' => $game->id, 'version' => '0.1', 'published_at' => now()->subDays(40), 'is_latest' => false, 'stats_completed_at' => now()->subDays(40)]);
        VersionLanguageStats::create(['game_version_id' => $v1->id, 'iso_code' => 'eng', 'words' => 1000, 'blocks' => 50]);

        $v2 = GameVersion::factory()->latest()->create([
            'game_id' => $game->id,
            'version' => '0.2',
            'published_at' => now()->subHours(2),
            'stats_completed_at' => null,
        ]);

        $service = app(MultiServerNotificationService::class);
        $service->queueGameUpdate($game, $v2);

        $poll1 = $this->withToken($token)->getJson('/api/bot/servers/pending-notifications')->assertOk();
        $notifId = $poll1->json('notifications.0.id');
        $this->withToken($token)->postJson("/api/bot/servers/notifications/{$notifId}/delivered", [
            'batch_key' => $poll1->json('batch_key'),
            'message_id' => 'review-msg-fail-1',
        ])->assertOk();

        VersionLanguageStats::create(['game_version_id' => $v2->id, 'iso_code' => 'eng', 'words' => 2500, 'blocks' => 120]);
        $v2->forceFill(['stats_completed_at' => now()])->saveQuietly();
        expect(app(DiscordUpdateReviewService::class)->refreshCardsForVersion($v2))->toBe(1);

        $poll2 = $this->withToken($token)->getJson('/api/bot/servers/pending-notifications')->assertOk();
        $this->withToken($token)->postJson("/api/bot/servers/notifications/{$notifId}/failed", [
            'batch_key' => $poll2->json('batch_key'),
            'retryable' => false,
            'error_message' => 'Discord 500 on edit',
        ])->assertOk();

        $notif = DiscordNotificationHistory::findOrFail($notifId);
        expect($notif->delivery_status)->toBe('awaiting_approval')
            ->and($notif->delivery_mode)->toBe('send')
            ->and($notif->attempts)->toBe(0);

        $this->withToken($token)->postJson("/api/bot/servers/{$server->discord_server_id}/notifications/{$notifId}/approve", [
            'reviewer_discord_id' => '123456789012345678',
        ])->assertOk()->assertJsonPath('notification.delivery_status', 'pending');

        $this->withToken($token)->getJson('/api/bot/servers/pending-notifications')
            ->assertOk()
            ->assertJsonCount(1, 'notifications')
            ->assertJsonPath('notifications.0.channel_id', 'ch-news')
            ->assertJsonPath('notifications.0.is_approval_review', false);
    });
});
