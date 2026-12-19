<?php

declare(strict_types=1);

use App\Models\AdditionRequest;
use App\Models\DiscordNotificationHistory;
use App\Models\DiscordServer;
use App\Models\DiscordServerCustomEntry;
use App\Models\DiscordServerDeniedUrl;
use App\Models\Game;
use App\Models\User;
use App\Services\Discord\DiscordRoutingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\DiscordCatalogScenario;

uses(RefreshDatabase::class);

describe('Discord bot catalog API', function () {
    test('bot catalog endpoints cover the interactive command flow', function () {
        $token = DiscordCatalogScenario::botToken();
        $server = DiscordCatalogScenario::server();

        Game::unsetEventDispatcher();
        $game = Game::factory()->create([
            'name' => 'Echoes of Stardust',
            'slug' => 'echoes-of-stardust',
            'status' => 'In development',
            'is_visible' => true,
        ]);
        $aiGame = Game::factory()->create([
            'name' => 'AI Generated Novel',
            'slug' => 'ai-generated-novel',
            'status' => 'In development',
            'is_visible' => true,
        ]);

        DB::table('discord_server_games')->insert([
            [
                'discord_server_id' => $server->id,
                'game_id' => $game->id,
                'abbreviations' => json_encode(['EoS']),
                'discord_tags' => json_encode(['Sci-Fi']),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'discord_server_id' => $server->id,
                'game_id' => $aiGame->id,
                'abbreviations' => json_encode([]),
                'discord_tags' => json_encode(['AI']),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        expect(app(DiscordRoutingService::class)->evaluateRoutes($server, $aiGame, 'update')->shouldSkip)->toBeTrue();

        $custom = DiscordServerCustomEntry::create([
            'discord_server_id' => $server->id,
            'slug' => 'kemo-coliseum',
            'name' => 'Kemo Coliseum',
            'url' => 'https://www.patreon.com/kemocoliseum',
            'normalized_url' => 'patreon.com/kemocoliseum',
            'status' => 'In development',
            'has_android_support' => true,
            'content_type' => 'visual_novel',
            'channel_id' => 'ch-wip',
            'abbreviations' => ['KC'],
            'discord_tags' => ['RPG'],
        ]);

        $this->withToken($token)->getJson("/api/bot/servers/{$server->discord_server_id}/config")
            ->assertOk()
            ->assertJsonPath('config.moderator_role_id', 'role-mod-1')
            ->assertJsonPath('config.subscription_mode', 'all');

        $this->withToken($token)->postJson("/api/bot/servers/{$server->discord_server_id}/search", ['query' => 'EoS'])
            ->assertOk()
            ->assertJsonPath('results.0.target_type', 'game')
            ->assertJsonPath('results.0.id', $game->id);

        $this->withToken($token)->postJson("/api/bot/servers/{$server->discord_server_id}/search", ['query' => 'KC'])
            ->assertOk()
            ->assertJsonPath('results.0.target_type', 'custom')
            ->assertJsonPath('results.0.id', $custom->id);

        for ($i = 0; $i < 10; $i++) {
            $rand = $this->withToken($token)->getJson("/api/bot/servers/{$server->discord_server_id}/random?category=wip");
            $rand->assertOk();
            expect($rand->json('result.slug'))->not->toBe('ai-generated-novel');
        }

        $userId = '428648063905562664';
        $this->withToken($token)->postJson("/api/bot/servers/{$server->discord_server_id}/catalog/game/{$game->id}/vote", [
            'discord_user_id' => $userId,
            'rating' => 'like',
        ])->assertOk()->assertJsonPath('likes', 1)->assertJsonPath('dislikes', 0);

        $this->withToken($token)->postJson("/api/bot/servers/{$server->discord_server_id}/catalog/custom/{$custom->id}/vote", [
            'discord_user_id' => $userId,
            'rating' => 'dislike',
        ])->assertOk()->assertJsonPath('likes', 0)->assertJsonPath('dislikes', 1);

        $this->withToken($token)->getJson("/api/bot/servers/{$server->discord_server_id}/users/{$userId}/votes")
            ->assertOk()
            ->assertJsonCount(1, 'likes')
            ->assertJsonCount(1, 'dislikes')
            ->assertJsonPath('likes.0.id', $game->id)
            ->assertJsonPath('dislikes.0.id', $custom->id);

        $this->withToken($token)->postJson("/api/bot/servers/{$server->discord_server_id}/catalog/game/{$game->id}/vote", [
            'discord_user_id' => $userId,
            'rating' => 'clear',
        ])->assertOk()->assertJsonPath('likes', 0);

        $this->withToken($token)->patchJson("/api/bot/servers/{$server->discord_server_id}/catalog/game/{$game->id}", [
            'abbreviations' => ['EoS', 'Stardust'],
            'discord_tags' => ['Sci-Fi', 'Romance'],
        ])->assertOk()->assertJsonPath('route_changed', false);

        $this->withToken($token)->getJson("/api/bot/servers/{$server->discord_server_id}/catalog/game/{$game->id}")
            ->assertOk()
            ->assertJsonPath('abbreviations', ['EoS', 'Stardust'])
            ->assertJsonPath('discord_tags', ['Sci-Fi', 'Romance']);

        $addResp = $this->withToken($token)->postJson("/api/bot/servers/{$server->discord_server_id}/addition-requests", [
            'url' => 'https://newdev.itch.io/brand-new-vn',
            'note' => 'Great demo!',
            'requester_discord_id' => $userId,
        ]);
        $addResp->assertCreated()->assertJsonPath('status', 'created');
        $requestId = $addResp->json('request_id');

        $this->withToken($token)->postJson("/api/bot/servers/{$server->discord_server_id}/addition-requests", [
            'url' => 'https://newdev.itch.io/brand-new-vn/',
            'requester_discord_id' => $userId,
        ])->assertStatus(409)->assertJsonPath('status', 'already_requested');

        $this->withToken($token)->postJson("/api/bot/servers/{$server->discord_server_id}/addition-requests/{$requestId}/deny", [
            'reason' => 'Not a furry VN',
            'denied_by_discord_id' => '111111111111111111',
            'requester_discord_id' => $userId,
        ])->assertOk();

        expect(DiscordServerDeniedUrl::where('discord_server_id', $server->id)->count())->toBe(1);
        expect(AdditionRequest::find($requestId)->status)->toBe(AdditionRequest::STATUS_REJECTED);

        $this->withToken($token)->postJson("/api/bot/servers/{$server->discord_server_id}/addition-requests", [
            'url' => 'https://newdev.itch.io/brand-new-vn',
            'requester_discord_id' => $userId,
        ])->assertStatus(409)->assertJsonPath('status', 'denied');

        $this->withToken($token)->postJson("/api/bot/servers/{$server->discord_server_id}/catalog/rebuild")
            ->assertStatus(202)
            ->assertJsonPath('queued', true);

        expect(DiscordNotificationHistory::where('discord_server_id', $server->id)
            ->where('notification_type', 'new_game')
            ->where('game_id', $game->id)
            ->where('delivery_status', 'pending')
            ->count())->toBe(1)
            ->and(DiscordNotificationHistory::where('discord_server_id', $server->id)
                ->where('notification_type', 'new_game')
                ->where('custom_entry_id', $custom->id)
                ->where('delivery_status', 'pending')
                ->count())->toBe(1);

        $this->withToken($token)->getJson("/api/bot/servers/{$server->discord_server_id}/denied-urls/check?url=" . urlencode('https://newdev.itch.io/brand-new-vn/'))
            ->assertOk()
            ->assertJsonPath('denied', true)
            ->assertJsonPath('reason', 'Not a furry VN');

        $this->withToken($token)->getJson("/api/bot/servers/{$server->discord_server_id}/denied-urls/check?url=" . urlencode('https://allowed.itch.io/ok-vn'))
            ->assertOk()
            ->assertJsonPath('denied', false);
    });

    test('denyAdditionRequest is scoped to the originating server and preserves requests with other site requesters', function () {
        $token = DiscordCatalogScenario::botToken();
        $serverA = DiscordCatalogScenario::server();
        $serverB = DiscordServer::factory()->create([
            'discord_server_id' => '777666555444333222',
            'is_active' => true,
            'bot_present' => true,
        ]);

        $siteRequest = AdditionRequest::create([
            'game_url' => 'https://sitecreator.itch.io/web-vn',
            'normalized_url' => 'sitecreator.itch.io/web-vn',
            'platform' => 'itch_io',
            'status' => AdditionRequest::STATUS_PENDING,
        ]);

        $this->withToken($token)->postJson("/api/bot/servers/{$serverA->discord_server_id}/addition-requests/{$siteRequest->id}/deny", [
            'reason' => 'Server A does not want it',
            'denied_by_discord_id' => '111111111111111111',
        ])->assertNotFound();

        expect($siteRequest->fresh()->status)->toBe(AdditionRequest::STATUS_PENDING)
            ->and(DiscordServerDeniedUrl::where('discord_server_id', $serverA->id)->count())->toBe(0);

        $addResp = $this->withToken($token)->postJson("/api/bot/servers/{$serverA->discord_server_id}/addition-requests", [
            'url' => 'https://servera.itch.io/shared-vn',
            'requester_discord_id' => '222222222222222222',
        ])->assertCreated();
        $serverARequest = AdditionRequest::findOrFail($addResp->json('request_id'));
        expect($serverARequest->discord_server_id)->toBe($serverA->id);

        $this->withToken($token)->postJson("/api/bot/servers/{$serverB->discord_server_id}/addition-requests/{$serverARequest->id}/deny", [
            'reason' => 'Server B hijacking denial',
            'denied_by_discord_id' => '333333333333333333',
        ])->assertNotFound();
        expect($serverARequest->fresh()->status)->toBe(AdditionRequest::STATUS_PENDING);

        $otherSiteUser = User::factory()->createQuietly();
        $serverARequest->addUser($otherSiteUser);

        $this->withToken($token)->postJson("/api/bot/servers/{$serverA->discord_server_id}/addition-requests/{$serverARequest->id}/deny", [
            'reason' => 'Not suitable for Server A',
            'denied_by_discord_id' => '111111111111111111',
            'requester_discord_id' => '222222222222222222',
        ])->assertOk();

        expect($serverARequest->fresh()->status)->toBe(AdditionRequest::STATUS_PENDING)
            ->and(DiscordServerDeniedUrl::where('discord_server_id', $serverA->id)->where('normalized_url', 'servera.itch.io/shared-vn')->exists())->toBeTrue();
    });

    test('bot search and random exclude hidden visual novels even with discord_server_games rows while keeping server bot-only entries', function () {
        $token = DiscordCatalogScenario::botToken();
        $server = DiscordCatalogScenario::server();

        Game::unsetEventDispatcher();
        $hiddenVn = Game::factory()->create([
            'name' => 'Taken Down Visual Novel',
            'slug' => 'taken-down-visual-novel',
            'content_type' => 'visual_novel',
            'status' => 'In development',
            'is_visible' => false,
        ]);
        $hiddenAdjacent = Game::factory()->create([
            'name' => 'Bot Only Adjacent Game',
            'slug' => 'bot-only-adjacent-game',
            'content_type' => 'adjacent',
            'status' => 'In development',
            'is_visible' => false,
        ]);

        DB::table('discord_server_games')->insert([
            [
                'discord_server_id' => $server->id,
                'game_id' => $hiddenVn->id,
                'last_announced_at' => now()->subDay(),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'discord_server_id' => $server->id,
                'game_id' => $hiddenAdjacent->id,
                'last_announced_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $this->withToken($token)->postJson("/api/bot/servers/{$server->discord_server_id}/search", ['query' => 'Taken Down'])
            ->assertOk()
            ->assertJsonPath('matches', 0);

        $this->withToken($token)->getJson("/api/bot/servers/{$server->discord_server_id}/random?category=wip")
            ->assertNotFound();

        $this->withToken($token)->postJson("/api/bot/servers/{$server->discord_server_id}/search", ['query' => 'Bot Only Adjacent'])
            ->assertOk()
            ->assertJsonPath('matches', 1)
            ->assertJsonPath('results.0.id', $hiddenAdjacent->id);

        $this->withToken($token)->getJson("/api/bot/servers/{$server->discord_server_id}/random?category=adjacent")
            ->assertOk()
            ->assertJsonPath('result.id', $hiddenAdjacent->id);
    });

    test('bot updateCatalogItem moves a custom entry message when channel_id changes', function () {
        $token = DiscordCatalogScenario::botToken();
        $server = DiscordCatalogScenario::server();

        $entry = DiscordServerCustomEntry::create([
            'discord_server_id' => $server->id,
            'slug' => 'movable-custom-vn',
            'name' => 'Movable Custom VN',
            'url' => 'https://patreon.com/movable',
            'normalized_url' => 'patreon.com/movable',
            'status' => 'In development',
            'channel_id' => 'ch-wip',
            'discord_message_id' => 'old-custom-msg-1',
            'discord_payload_hash' => str_repeat('a', 64),
        ]);

        $resp = $this->withToken($token)->patchJson("/api/bot/servers/{$server->discord_server_id}/catalog/custom/{$entry->id}", [
            'status' => 'Completed',
            'channel_id' => 'ch-finished',
        ])->assertOk();

        $resp->assertJsonPath('route_changed', true);

        $entry->refresh();
        expect($entry->channel_id)->toBe('ch-finished')
            ->and($entry->discord_message_id)->toBeNull()
            ->and($entry->discord_payload_hash)->toBeNull();

        $deleteJob = DiscordNotificationHistory::where('custom_entry_id', $entry->id)->where('delivery_mode', 'delete')->firstOrFail();
        $sendJob = DiscordNotificationHistory::where('custom_entry_id', $entry->id)->where('delivery_mode', 'send')->firstOrFail();
        expect($deleteJob->channel_id)->toBe('ch-wip')
            ->and($deleteJob->message_id)->toBe('old-custom-msg-1')
            ->and($sendJob->channel_id)->toBe('ch-finished')
            ->and($sendJob->message_id)->toBeNull();
    });
});
