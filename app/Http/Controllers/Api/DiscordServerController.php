<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DiscordServer;
use App\Models\DiscordServerConfig;
use App\Services\Discord\DiscordEmbedRendererService;
use App\Services\Discord\DiscordRoutingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DiscordServerController extends Controller
{
    /**
     * Register a new Discord server.
     */
    public function register(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'discord_server_id' => 'required|string|unique:discord_servers',
            'discord_server_name' => 'required|string|max:255',
            'bot_joined_at' => 'nullable|date',
        ]);

        $server = DiscordServer::create([
            ...$validated,
            'owner_user_id' => $request->user()?->id,
            'is_active' => true,
            'bot_present' => true,
        ]);

        DiscordServerConfig::create([
            'discord_server_id' => $server->id,
            'notification_format' => 'detailed',
        ]);

        return response()->json([
            'message' => 'Server registered successfully',
            'server' => $server->load('config'),
        ], 201);
    }

    public function index(Request $request): JsonResponse
    {
        $servers = DiscordServer::where('owner_user_id', $request->user()->id)
            ->with(['config', 'gameSubscriptions', 'members'])
            ->get();

        return response()->json([
            'servers' => $servers,
            'count' => $servers->count(),
        ]);
    }

    public function show(DiscordServer $server, Request $request): JsonResponse
    {
        $this->authorize('view', $server);

        return response()->json([
            'server' => $server->load([
                'config',
                'gameSubscriptions.game',
                'members',
                'gameOverrides.game',
                'notificationHistory' => fn ($q) => $q->orderBy('created_at', 'desc')->limit(50),
            ]),
        ]);
    }

    public function updateConfig(DiscordServer $server, Request $request): JsonResponse
    {
        $this->authorize('update', $server);

        $validated = $request->validate([
            'notification_channel_id' => $server->channelValidationRules(),
            'notification_format' => 'sometimes|in:compact,detailed,custom',
            'custom_template' => 'nullable|string|max:2000',
            'include_game_description' => 'boolean',
            'include_thumbnail' => 'boolean',
            'include_ratings' => 'boolean',
            'ping_role_id' => 'nullable|string',
            'subscription_mode' => 'sometimes|in:subscribed,all',
            'approval_channel_id' => $server->channelValidationRules(),
            'is_update_approval_required' => 'sometimes|boolean',
            'is_stats_wait_required' => 'sometimes|boolean',
            'is_no_text_update_auto_dismissed' => 'sometimes|boolean',
            'update_cooldown_days' => 'sometimes|integer|min:0|max:365',
            'is_update_crosspost_enabled' => 'sometimes|boolean',
            'has_catalog_buttons' => 'sometimes|boolean',
            'edit_request_channel_id' => $server->channelValidationRules(),
            'add_request_channel_id' => $server->channelValidationRules(),
            'moderator_role_id' => 'nullable|string',
            ...DiscordRoutingService::routingValidationRules($server),
            ...DiscordEmbedRendererService::validationRules('new_game_embed'),
            ...DiscordEmbedRendererService::validationRules('update_embed'),
        ]);

        $config = $server->config ?? DiscordServerConfig::create([
            'discord_server_id' => $server->id,
        ]);

        $config->update($validated);

        return response()->json([
            'message' => 'Configuration updated successfully',
            'config' => $config->fresh(),
        ]);
    }

    /**
     * Unlink a Discord server.
     */
    public function destroy(DiscordServer $server, Request $request): JsonResponse
    {
        $this->authorize('delete', $server);

        $server->delete();

        return response()->json([
            'message' => 'Server unlinked successfully',
        ]);
    }

    public function stats(DiscordServer $server, Request $request): JsonResponse
    {
        $this->authorize('view', $server);

        return response()->json([
            'subscription_count' => $server->getSubscriptionCount(),
            'tag_subscription_count' => $server->getTagSubscriptionCount(),
            'member_count' => $server->members()->count(),
            'notification_stats' => $server->getNotificationStats(),
            'is_configured' => $server->isConfigured(),
        ]);
    }
}
