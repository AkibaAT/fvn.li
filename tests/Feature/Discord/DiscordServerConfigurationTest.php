<?php

declare(strict_types=1);

use App\Models\DiscordNotificationHistory;
use App\Models\DiscordServer;
use App\Models\Game;
use App\Models\GameVersion;
use App\Models\SocialAccount;
use App\Models\User;
use App\Services\Discord\DiscordRoutingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Support\DiscordCatalogScenario;

uses(RefreshDatabase::class);

describe('Discord server configuration', function () {
    test('discord:configure-fvn-server writes the FVN server configuration', function () {
        Game::unsetEventDispatcher();
        $server = DiscordServer::factory()->create([
            'discord_server_id' => '111222333444555666',
            'is_active' => true,
            'bot_present' => true,
            'available_channels' => [
                ['id' => 'c-wip', 'name' => 'vn-wip', 'type' => 0, 'nsfw' => true],
                ['id' => 'c-fin', 'name' => 'vn-finished', 'type' => 0, 'nsfw' => true],
                ['id' => 'c-und', 'name' => 'vn-undetermined', 'type' => 0, 'nsfw' => true],
                ['id' => 'c-adj', 'name' => 'adjacent-games', 'type' => 0, 'nsfw' => true],
                ['id' => 'c-oth', 'name' => 'other-novels', 'type' => 0, 'nsfw' => true],
                ['id' => 'c-news', 'name' => 'vn-news', 'type' => 5, 'nsfw' => true],
                ['id' => 'c-rev', 'name' => 'news-request', 'type' => 0, 'nsfw' => true],
                ['id' => 'c-edit', 'name' => 'entry-edit-request', 'type' => 0, 'nsfw' => true],
                ['id' => 'c-add', 'name' => 'entry-add-request', 'type' => 0, 'nsfw' => true],
            ],
        ]);

        $wipGame = Game::factory()->create(['name' => 'WIP VN', 'slug' => 'wip-vn', 'status' => 'In development', 'is_visible' => true]);
        $completedGame = Game::factory()->create(['name' => 'Done VN', 'slug' => 'done-vn', 'status' => 'Completed', 'is_visible' => true]);

        $this->artisan('discord:configure-fvn-server', [
            '--server' => $server->discord_server_id,
            '--wip-channel' => 'c-wip',
            '--finished-channel' => 'c-fin',
            '--undetermined-channel' => 'c-und',
            '--adjacent-channel' => 'c-adj',
            '--other-channel' => 'c-oth',
            '--news-channel' => 'c-news',
            '--approval-channel' => 'c-rev',
            '--edit-request-channel' => 'c-edit',
            '--add-request-channel' => 'c-add',
            '--moderator-role' => 'mod-role-99',
            '--cooldown' => 28,
            '--rebuild' => true,
        ])->assertSuccessful();

        $freshServer = $server->fresh('config');
        $config = $freshServer->config;
        expect($config->subscription_mode)->toBe('all')
            ->and($config->is_update_approval_required)->toBeTrue()
            ->and($config->approval_channel_id)->toBe('c-rev')
            ->and($config->update_cooldown_days)->toBe(28)
            ->and($config->is_update_crosspost_enabled)->toBeTrue()
            ->and($config->has_catalog_buttons)->toBeTrue()
            ->and($config->moderator_role_id)->toBe('mod-role-99')
            ->and($config->routing_rules)->toHaveCount(9)
            ->and($freshServer->isConfigured())->toBeTrue()
            ->and(DiscordNotificationHistory::where('discord_server_id', $server->id)->where('channel_id', 'c-wip')->count())->toBe(1);

        $routing = app(DiscordRoutingService::class);
        $wipUpdateRoute = $routing->evaluateRoutes($freshServer, $wipGame, 'update');
        $doneUpdateRoute = $routing->evaluateRoutes($freshServer, $completedGame, 'update');
        expect($wipUpdateRoute->shouldSkip)->toBeFalse()
            ->and(array_keys($wipUpdateRoute->targetChannels))->toBe(['c-news'])
            ->and($doneUpdateRoute->shouldSkip)->toBeTrue();
    });

    test('sendTest works on routing-rules-only servers without a default notification_channel_id', function () {
        $admin = User::factory()->createQuietly(['is_admin' => true]);
        SocialAccount::factory()->discord()->for($admin)->create();
        $server = DiscordCatalogScenario::server([
            'notification_channel_id' => null,
        ]);
        $server->update(['owner_user_id' => $admin->id]);

        expect($server->fresh('config')->isConfigured())->toBeTrue()
            ->and($server->fresh('config')->resolveNotificationChannelId())->toBe('ch-news');

        Sanctum::actingAs($admin, ['discord-admin']);
        $this->postJson("/api/discord-servers/{$server->id}/test-notification")
            ->assertCreated()
            ->assertJsonPath('notification.channel_id', 'ch-news');

        Game::unsetEventDispatcher();
        $game = Game::factory()->create([
            'name' => 'Routed Test VN',
            'slug' => 'routed-test-vn',
            'status' => 'In development',
            'is_visible' => true,
            'is_nsfw' => false,
            'thumb_url' => 'https://example.com/thumb.webp',
        ]);
        GameVersion::factory()->latest()->create(['game_id' => $game->id, 'version' => '1.0']);

        $this->actingAs($admin)->postJson(route('browser-api.discord.servers.test-notification', ['server' => $server->id]))
            ->assertOk()
            ->assertJsonPath('notification.channel_id', 'ch-news');

        $server->config->update([
            'notification_channel_id' => null,
            'routing_rules' => [[
                'id' => 'only-ignore',
                'name' => 'Only Ignore',
                'enabled' => true,
                'priority' => 1,
                'conditions' => [['field' => 'tags', 'operator' => 'contains', 'value' => 'ai']],
                'action' => ['type' => 'ignore'],
            ]],
        ]);
        expect($server->fresh('config')->isConfigured())->toBeFalse();
        $this->postJson("/api/discord-servers/{$server->id}/test-notification")
            ->assertBadRequest();
    });
});
