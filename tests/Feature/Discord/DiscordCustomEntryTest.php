<?php

declare(strict_types=1);

use App\Models\DiscordNotificationHistory;
use App\Models\DiscordServerCustomEntry;
use App\Models\Game;
use App\Models\SocialAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\DiscordCatalogScenario;

uses(RefreshDatabase::class);

describe('Discord custom entries', function () {
    test('dashboard browser-api manages custom entries', function () {
        $admin = User::factory()->createQuietly(['is_admin' => true]);
        SocialAccount::factory()->discord()->for($admin)->create();
        $server = DiscordCatalogScenario::server();
        $server->update(['owner_user_id' => $admin->id]);

        Game::unsetEventDispatcher();
        Game::factory()->create([
            'name' => 'Dashboard Rebuild VN',
            'slug' => 'dashboard-rebuild-vn',
            'status' => 'In development',
            'is_visible' => true,
        ]);

        $createResp = $this->actingAs($admin)->postJson(route('browser-api.discord.servers.custom-entries.store', ['server' => $server->id]), [
            'name' => 'Kemo Coliseum',
            'url' => 'https://www.patreon.com/kemocoliseum',
            'author_name' => 'KemoDev',
            'status' => 'In development',
            'has_android_support' => true,
            'content_type' => 'visual_novel',
            'channel_id' => 'ch-wip',
            'abbreviations' => ['KC'],
            'discord_tags' => ['RPG'],
        ]);
        $createResp->assertCreated()->assertJsonPath('entry.slug', 'kemo-coliseum');
        $entryId = $createResp->json('entry.id');
        expect(DiscordNotificationHistory::where('custom_entry_id', $entryId)->where('notification_type', 'new_game')->count())->toBe(1);

        $this->actingAs($admin)->getJson(route('browser-api.discord.servers.custom-entries', ['server' => $server->id]))
            ->assertOk()
            ->assertJsonCount(1, 'custom_entries');

        $this->actingAs($admin)->postJson(route('browser-api.discord.servers.custom-entries.announce', ['server' => $server->id, 'entry' => $entryId]), [
            'channel_id' => 'ch-news',
            'title' => 'Kemo Coliseum : Build 0.9',
            'description' => 'New chapter live on Patreon!',
        ])->assertCreated()->assertJsonPath('notification.channel_id', 'ch-news');

        $this->actingAs($admin)->postJson(route('browser-api.discord.servers.rebuild-catalog', ['server' => $server->id]))
            ->assertStatus(202)
            ->assertJsonPath('queued', true);

        expect(DiscordNotificationHistory::where('discord_server_id', $server->id)
            ->where('notification_type', 'new_game')
            ->whereNotNull('game_id')
            ->where('delivery_status', 'pending')
            ->count())->toBe(1)
            ->and(DiscordNotificationHistory::where('discord_server_id', $server->id)
                ->where('notification_type', 'new_game')
                ->where('custom_entry_id', $entryId)
                ->where('delivery_status', 'pending')
                ->count())->toBe(1);

        $this->actingAs($admin)->putJson(route('browser-api.discord.servers.custom-entries.update', ['server' => $server->id, 'entry' => $entryId]), [
            'status' => 'Completed',
            'channel_id' => 'ch-finished',
        ])->assertOk()->assertJsonPath('entry.channel_id', 'ch-finished');

        $this->actingAs($admin)->deleteJson(route('browser-api.discord.servers.custom-entries.delete', ['server' => $server->id, 'entry' => $entryId]))
            ->assertOk();
        expect(DiscordServerCustomEntry::find($entryId))->toBeNull();
    });

    test('deleting a custom entry before the bot polls cancels pending sends and announcements', function () {
        $token = DiscordCatalogScenario::botToken();
        $admin = User::factory()->createQuietly(['is_admin' => true]);
        SocialAccount::factory()->discord()->for($admin)->create();
        $server = DiscordCatalogScenario::server();
        $server->update(['owner_user_id' => $admin->id]);

        $createResp = $this->actingAs($admin)->postJson(route('browser-api.discord.servers.custom-entries.store', ['server' => $server->id]), [
            'name' => 'Ephemeral Custom VN',
            'url' => 'https://patreon.com/ephemeral-vn',
            'status' => 'In development',
            'channel_id' => 'ch-wip',
        ])->assertCreated();
        $entryId = $createResp->json('entry.id');

        $this->actingAs($admin)->postJson(route('browser-api.discord.servers.custom-entries.announce', ['server' => $server->id, 'entry' => $entryId]), [
            'channel_id' => 'ch-news',
            'title' => 'Ephemeral Release',
        ])->assertCreated();

        $this->actingAs($admin)->deleteJson(route('browser-api.discord.servers.custom-entries.delete', ['server' => $server->id, 'entry' => $entryId]))
            ->assertOk();

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/bot/servers/pending-notifications')
            ->assertOk()
            ->assertJsonCount(0, 'notifications');

        expect(DiscordNotificationHistory::where('discord_server_id', $server->id)->where('delivery_status', 'failed')->where('error_message', 'custom_entry_deleted')->count())->toBe(2);
    });

    test('processing custom entry send deleted or moved mid-flight queues a compensating delete on delivery', function () {
        $token = DiscordCatalogScenario::botToken();
        $admin = User::factory()->createQuietly(['is_admin' => true]);
        SocialAccount::factory()->discord()->for($admin)->create();
        $server = DiscordCatalogScenario::server();
        $server->update(['owner_user_id' => $admin->id]);

        $createResp = $this->actingAs($admin)->postJson(route('browser-api.discord.servers.custom-entries.store', ['server' => $server->id]), [
            'name' => 'Mid-Flight Deleted VN',
            'url' => 'https://patreon.com/mid-flight-deleted',
            'status' => 'In development',
            'channel_id' => 'ch-wip',
        ])->assertCreated();
        $deletedEntryId = $createResp->json('entry.id');

        $this->app['auth']->forgetGuards();
        $poll1 = $this->withToken($token)->getJson('/api/bot/servers/pending-notifications')->assertOk();
        $poll1->assertJsonCount(1, 'notifications');
        $sendId1 = $poll1->json('notifications.0.id');
        $batchKey1 = $poll1->json('batch_key');

        $this->app['auth']->forgetGuards();
        $this->actingAs($admin)->deleteJson(route('browser-api.discord.servers.custom-entries.delete', ['server' => $server->id, 'entry' => $deletedEntryId]))
            ->assertOk();

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson("/api/bot/servers/notifications/{$sendId1}/delivered", [
            'batch_key' => $batchKey1,
            'message_id' => 'orphan-msg-999',
        ])->assertOk();

        $compensatingDelete = DiscordNotificationHistory::where('discord_server_id', $server->id)
            ->where('delivery_mode', 'delete')
            ->where('message_id', 'orphan-msg-999')
            ->where('channel_id', 'ch-wip')
            ->where('delivery_status', 'pending')
            ->first();
        expect($compensatingDelete)->not->toBeNull();

        $compensatingDelete->update(['delivery_status' => 'sent', 'sent_at' => now()]);

        $this->app['auth']->forgetGuards();
        $createResp2 = $this->actingAs($admin)->postJson(route('browser-api.discord.servers.custom-entries.store', ['server' => $server->id]), [
            'name' => 'Mid-Flight Moved VN',
            'url' => 'https://patreon.com/mid-flight-moved',
            'status' => 'In development',
            'channel_id' => 'ch-wip',
        ])->assertCreated();
        $movedEntryId = $createResp2->json('entry.id');

        $this->app['auth']->forgetGuards();
        $poll2 = $this->withToken($token)->getJson('/api/bot/servers/pending-notifications')->assertOk();
        $sendId2 = $poll2->json('notifications.0.id');
        $batchKey2 = $poll2->json('batch_key');

        $this->app['auth']->forgetGuards();
        $this->actingAs($admin)->putJson(route('browser-api.discord.servers.custom-entries.update', ['server' => $server->id, 'entry' => $movedEntryId]), [
            'channel_id' => 'ch-finished',
        ])->assertOk();

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson("/api/bot/servers/notifications/{$sendId2}/delivered", [
            'batch_key' => $batchKey2,
            'message_id' => 'stale-wip-msg-888',
        ])->assertOk();

        $movedEntry = DiscordServerCustomEntry::findOrFail($movedEntryId);
        expect($movedEntry->channel_id)->toBe('ch-finished')
            ->and($movedEntry->discord_message_id)->toBeNull();

        $moveDelete = DiscordNotificationHistory::where('discord_server_id', $server->id)
            ->where('delivery_mode', 'delete')
            ->where('channel_id', 'ch-wip')
            ->where('message_id', 'stale-wip-msg-888')
            ->where('delivery_status', 'pending')
            ->first();
        expect($moveDelete)->not->toBeNull();
    });
});
