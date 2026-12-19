<?php

declare(strict_types=1);

use App\Jobs\RebuildDiscordCatalogJob;
use App\Models\DiscordNotificationHistory;
use App\Models\Game;
use App\Models\GameVersion;
use App\Models\SocialAccount;
use App\Models\User;
use App\Services\Discord\DiscordCatalogMessageSyncService;
use App\Services\Discord\DiscordCatalogRebuilder;
use App\Services\MultiServerNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\DiscordCatalogScenario;

uses(RefreshDatabase::class);

describe('Discord catalog sync', function () {
    test('catalog sync moves messages across channels and deletes them when hidden on all-mode servers', function () {
        $token = DiscordCatalogScenario::botToken();
        $server = DiscordCatalogScenario::server();

        Game::unsetEventDispatcher();
        $game = Game::factory()->create([
            'name' => 'Moving VN',
            'slug' => 'moving-vn',
            'status' => 'In development',
            'is_visible' => true,
        ]);

        $sync = app(DiscordCatalogMessageSyncService::class);
        $sync->trackMessage($server->id, $game->id, 'ch-wip', 'wip-msg-1', 'old-hash');

        $game->update(['status' => 'Completed']);
        $queued = $sync->queueForGame($game);
        expect($queued)->toBe(2);

        $deleteJob = DiscordNotificationHistory::where('delivery_mode', 'delete')->firstOrFail();
        $sendJob = DiscordNotificationHistory::where('delivery_mode', 'send')->firstOrFail();
        expect($deleteJob->channel_id)->toBe('ch-wip')
            ->and($deleteJob->message_id)->toBe('wip-msg-1')
            ->and($sendJob->channel_id)->toBe('ch-finished')
            ->and($sendJob->payload['components'][0]['components'])->toHaveCount(4);

        $poll = $this->withToken($token)->getJson('/api/bot/servers/pending-notifications');
        $poll->assertOk()->assertJsonCount(2, 'notifications');
        $batchKey = $poll->json('batch_key');

        $this->withToken($token)->postJson("/api/bot/servers/notifications/{$deleteJob->id}/delivered", [
            'batch_key' => $batchKey,
        ])->assertOk();
        $this->withToken($token)->postJson("/api/bot/servers/notifications/{$sendJob->id}/delivered", [
            'batch_key' => $batchKey,
            'message_id' => 'fin-msg-2',
        ])->assertOk();

        expect(DB::table('discord_catalog_messages')->where('game_id', $game->id)->pluck('discord_message_id', 'discord_channel_id')->all())
            ->toBe(['ch-finished' => 'fin-msg-2']);

        $game->update(['is_visible' => false]);
        expect($sync->queueForGame($game))->toBe(1);
        $hideDelete = DiscordNotificationHistory::where('delivery_mode', 'delete')->where('channel_id', 'ch-finished')->firstOrFail();
        expect($hideDelete->message_id)->toBe('fin-msg-2');
    });

    test('re-shown game returns to catalog after hide and delete removes its catalog message row', function () {
        $token = DiscordCatalogScenario::botToken();
        $server = DiscordCatalogScenario::server();

        Game::unsetEventDispatcher();
        $game = Game::factory()->create([
            'name' => 'Reshown VN',
            'slug' => 'reshown-vn',
            'status' => 'In development',
            'is_visible' => true,
        ]);
        $v1 = GameVersion::factory()->latest()->create(['game_id' => $game->id, 'version' => '1.0']);

        $notifications = app(MultiServerNotificationService::class);
        $sync = app(DiscordCatalogMessageSyncService::class);

        $notifications->queueNewGame($game);
        $poll1 = $this->withToken($token)->getJson('/api/bot/servers/pending-notifications')->assertOk();
        $initialId = $poll1->json('notifications.0.id');
        $this->withToken($token)->postJson("/api/bot/servers/notifications/{$initialId}/delivered", [
            'batch_key' => $poll1->json('batch_key'),
            'message_id' => 'cat-msg-1',
        ])->assertOk();

        $game->update(['is_visible' => false]);
        expect($sync->queueForGame($game))->toBe(1);
        $poll2 = $this->withToken($token)->getJson('/api/bot/servers/pending-notifications')->assertOk();
        $deleteId = $poll2->json('notifications.0.id');
        $this->withToken($token)->postJson("/api/bot/servers/notifications/{$deleteId}/delivered", [
            'batch_key' => $poll2->json('batch_key'),
        ])->assertOk();

        expect(DB::table('discord_catalog_messages')->where('game_id', $game->id)->exists())->toBeFalse();

        $game->update(['is_visible' => true]);
        $notifications->queueNewGame($game->fresh());

        $poll3 = $this->withToken($token)->getJson('/api/bot/servers/pending-notifications')->assertOk();
        $poll3->assertJsonCount(1, 'notifications')
            ->assertJsonPath('notifications.0.notification_type', 'new_game')
            ->assertJsonPath('notifications.0.delivery_mode', 'send')
            ->assertJsonPath('notifications.0.channel_id', 'ch-wip');
        expect($poll3->json('notifications.0.id'))->not->toBe($initialId);
    });

    test('catalog rebuild dispatches background job and retrying does not duplicate already-sent catalog messages', function () {
        $token = DiscordCatalogScenario::botToken();
        $admin = User::factory()->createQuietly(['is_admin' => true]);
        SocialAccount::factory()->discord()->for($admin)->create();
        $server = DiscordCatalogScenario::server();
        $server->update(['owner_user_id' => $admin->id]);

        Queue::fake();

        $this->actingAs($admin)->postJson(route('browser-api.discord.servers.rebuild-catalog', ['server' => $server->id]))
            ->assertStatus(202)
            ->assertJsonPath('queued', true);

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson("/api/bot/servers/{$server->discord_server_id}/catalog/rebuild", ['channel_id' => 'ch-wip'])
            ->assertStatus(202)
            ->assertJsonPath('queued', true);

        Queue::assertPushed(RebuildDiscordCatalogJob::class, 2);

        Game::unsetEventDispatcher();
        $alreadySentGame = Game::factory()->create(['name' => 'Already Sent VN', 'slug' => 'already-sent-vn', 'status' => 'In development', 'is_visible' => true]);
        $pendingGame = Game::factory()->create(['name' => 'Not Sent Yet VN', 'slug' => 'not-sent-yet-vn', 'status' => 'In development', 'is_visible' => true]);

        $sync = app(DiscordCatalogMessageSyncService::class);
        $firstRun = app(DiscordCatalogRebuilder::class)->rebuild($server);
        expect($firstRun['games_queued'])->toBe(2);

        $firstJob = DiscordNotificationHistory::where('game_id', $alreadySentGame->id)->firstOrFail();
        $sync->trackMessage($server->id, $alreadySentGame->id, 'ch-wip', 'sent-msg-1', $firstJob->payload_hash);
        $firstJob->update(['delivery_status' => 'sent', 'message_id' => 'sent-msg-1', 'sent_at' => now()]);

        $retryRun = app(DiscordCatalogRebuilder::class)->rebuild($server);
        expect($retryRun['games_queued'])->toBe(0)
            ->and(DiscordNotificationHistory::where('game_id', $alreadySentGame->id)->count())->toBe(1)
            ->and(DiscordNotificationHistory::where('game_id', $pendingGame->id)->count())->toBe(1);
    });

    test('re-showing a game while its hide delete is already processing queues a compensating send when the delete lands', function () {
        $token = DiscordCatalogScenario::botToken();
        $server = DiscordCatalogScenario::server();

        Game::unsetEventDispatcher();
        $game = Game::factory()->create([
            'name' => 'Mid-Flight Reshown VN',
            'slug' => 'mid-flight-reshown-vn',
            'status' => 'In development',
            'is_visible' => true,
        ]);

        $sync = app(DiscordCatalogMessageSyncService::class);
        $sync->trackMessage($server->id, $game->id, 'ch-wip', 'live-msg-1', 'old-hash');

        $game->update(['is_visible' => false]);
        expect($sync->queueForGame($game))->toBe(1);

        $poll1 = $this->withToken($token)->getJson('/api/bot/servers/pending-notifications')->assertOk();
        $deleteId = $poll1->json('notifications.0.id');
        $batchKey = $poll1->json('batch_key');

        $game->update(['is_visible' => true]);
        app(MultiServerNotificationService::class)->queueNewGame($game->fresh());

        $this->withToken($token)->postJson("/api/bot/servers/notifications/{$deleteId}/delivered", [
            'batch_key' => $batchKey,
        ])->assertOk();

        $poll2 = $this->withToken($token)->getJson('/api/bot/servers/pending-notifications')->assertOk();
        $poll2->assertJsonCount(1, 'notifications')
            ->assertJsonPath('notifications.0.notification_type', 'new_game')
            ->assertJsonPath('notifications.0.delivery_mode', 'send')
            ->assertJsonPath('notifications.0.channel_id', 'ch-wip');
    });
});
