<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\DiscordServer;
use App\Models\DiscordServerConfig;
use App\Models\User;

class DiscordCatalogScenario
{
    public static function botToken(): string
    {
        $user = User::factory()->createQuietly();

        return $user->createToken('discord-bot', ['discord-bot'])->plainTextToken;
    }

    public static function server(array $configOverrides = []): DiscordServer
    {
        $server = DiscordServer::factory()->create([
            'discord_server_id' => '999888777666555444',
            'discord_server_name' => 'FVN Test Server',
            'is_active' => true,
            'bot_present' => true,
            'available_channels' => [
                ['id' => 'ch-wip', 'name' => 'vn-wip', 'type' => 0, 'nsfw' => true],
                ['id' => 'ch-finished', 'name' => 'vn-finished', 'type' => 0, 'nsfw' => true],
                ['id' => 'ch-news', 'name' => 'vn-news', 'type' => 5, 'nsfw' => true],
                ['id' => 'ch-review', 'name' => 'news-request', 'type' => 0, 'nsfw' => true],
                ['id' => 'ch-edit-req', 'name' => 'entry-edit-request', 'type' => 0, 'nsfw' => true],
                ['id' => 'ch-add-req', 'name' => 'entry-add-request', 'type' => 0, 'nsfw' => true],
            ],
        ]);

        DiscordServerConfig::create(array_merge([
            'discord_server_id' => $server->id,
            'notification_channel_id' => 'ch-wip',
            'notification_format' => 'detailed',
            'subscription_mode' => 'all',
            'approval_channel_id' => 'ch-review',
            'is_update_approval_required' => true,
            'is_stats_wait_required' => true,
            'is_no_text_update_auto_dismissed' => false,
            'update_cooldown_days' => 28,
            'is_update_crosspost_enabled' => true,
            'has_catalog_buttons' => true,
            'edit_request_channel_id' => 'ch-edit-req',
            'add_request_channel_id' => 'ch-add-req',
            'moderator_role_id' => 'role-mod-1',
            'routing_rules' => [
                [
                    'id' => 'ignore-ai',
                    'name' => 'Ignore AI',
                    'enabled' => true,
                    'priority' => 1,
                    'conditions' => [
                        ['field' => 'tags', 'operator' => 'contains', 'value' => 'ai'],
                    ],
                    'action' => ['type' => 'ignore'],
                ],
                [
                    'id' => 'route-updates',
                    'name' => 'WIP updates to news',
                    'enabled' => true,
                    'priority' => 10,
                    'conditions' => [
                        ['field' => 'notification_type', 'operator' => 'equals', 'value' => 'update'],
                        ['field' => 'status', 'operator' => 'equals', 'value' => 'In development'],
                    ],
                    'action' => ['type' => 'route', 'channel_id' => 'ch-news'],
                ],
                [
                    'id' => 'route-wip-catalog',
                    'name' => 'WIP catalog',
                    'enabled' => true,
                    'priority' => 20,
                    'conditions' => [
                        ['field' => 'notification_type', 'operator' => 'equals', 'value' => 'new_game'],
                        ['field' => 'status', 'operator' => 'equals', 'value' => 'In development'],
                    ],
                    'action' => ['type' => 'route', 'channel_id' => 'ch-wip'],
                ],
                [
                    'id' => 'route-finished-catalog',
                    'name' => 'Finished catalog',
                    'enabled' => true,
                    'priority' => 21,
                    'conditions' => [
                        ['field' => 'notification_type', 'operator' => 'equals', 'value' => 'new_game'],
                        ['field' => 'status', 'operator' => 'equals', 'value' => 'Completed'],
                    ],
                    'action' => ['type' => 'route', 'channel_id' => 'ch-finished'],
                ],
            ],
        ], $configOverrides));

        return $server->fresh('config');
    }
}
