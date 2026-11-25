<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DiscordNotificationHistory;
use App\Models\DiscordServer;
use App\Models\DiscordServerConfig;
use App\Models\DiscordServerCustomEntry;
use App\Models\Game;
use App\Models\SocialAccount;
use App\Services\Discord\DiscordCatalogMessageSyncService;
use App\Services\Discord\DiscordRoutingService;
use App\Services\MultiServerNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class DiscordBotServerController extends Controller
{
    public function __construct(
        private readonly DiscordRoutingService $routingService,
        private readonly DiscordCatalogMessageSyncService $catalogMessageSync,
    ) {}

    public function pendingNotifications(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'limit' => 'sometimes|integer|min:1|max:100',
            'guild_ids' => 'sometimes|array|max:100',
            'guild_ids.*' => 'required|string',
        ]);
        $limit = $validated['limit'] ?? 50;
        $guildIds = $validated['guild_ids'] ?? null;

        return DB::transaction(function () use ($limit, $guildIds) {
            $notifications = DiscordNotificationHistory::query()
                ->claimable()
                ->whereHas('discordServer', fn ($q) => $q->where('bot_present', true)
                    ->when($guildIds !== null, fn ($q) => $q->whereIn('discord_server_id', $guildIds)))
                ->where(fn ($q) => $q->where('notification_type', 'test')
                    ->orWhereHas('discordServer', fn ($q) => $q->where('is_active', true)))
                ->with(['discordServer.config', 'game.latestVersion', 'gameVersion', 'customEntry'])
                ->limit($limit)
                ->lockForUpdate()
                ->get();

            $notifications = $notifications->filter(function (DiscordNotificationHistory $notification): bool {
                $isApprovalDelivery = $this->isPendingApprovalCard($notification);
                $destinationChannel = $isApprovalDelivery
                    ? (string) $notification->approval_channel_id
                    : $notification->channel_id;

                if ($notification->delivery_mode === 'delete') {
                    $enabled = ! empty($notification->message_id)
                        && in_array($destinationChannel, $notification->discordServer->channelIds(), true);
                    if (! $enabled) {
                        $notification->update(['delivery_status' => 'failed', 'batch_key' => null, 'error_message' => 'delete_target_invalid']);
                    }

                    return $enabled;
                }

                $game = $notification->game;
                $enabled = in_array($destinationChannel, $notification->discordServer->channelIds(), true);

                if ($enabled && $notification->game_id) {
                    $enabled = $game !== null && ($game->is_visible || $game->isBotOnlyContent());
                } elseif ($enabled && $notification->game_id === null && $notification->notification_type === 'new_game') {
                    $entry = $notification->customEntry;
                    $enabled = $entry !== null && $entry->channel_id === $notification->channel_id;
                } elseif ($enabled && $notification->game_id === null && $notification->notification_type === 'update') {
                    $enabled = $notification->customEntry !== null;
                }

                if (
                    $enabled
                    && $game
                    && ! $isApprovalDelivery
                    && in_array($notification->notification_type, ['new_game', 'update'], true)
                ) {
                    $routing = $this->routingService->evaluateRoutes($notification->discordServer, $game, $notification->notification_type, $notification->gameVersion);
                    $enabled = ! $routing->shouldSkip && isset($routing->targetChannels[$notification->channel_id]);
                }

                if (! $enabled) {
                    $gameAvailable = ! $notification->game_id || ($game !== null && ($game->is_visible || $game->isBotOnlyContent()));
                    if ($notification->isPendingApprovalEdit() && $gameAvailable) {
                        $notification->update([
                            'delivery_status' => 'awaiting_approval',
                            'delivery_mode' => 'send',
                            'batch_key' => null,
                            'retry_at' => null,
                            'attempts' => 0,
                            'error_message' => 'approval_edit_skipped',
                        ]);
                    } else {
                        $notification->update(['delivery_status' => 'failed', 'batch_key' => null, 'error_message' => 'notification_no_longer_enabled']);
                    }
                }

                return $enabled;
            })->values();

            $batchKey = bin2hex(random_bytes(16));
            DiscordNotificationHistory::whereIn('id', $notifications->pluck('id'))
                ->update([
                    'delivery_status' => 'processing',
                    'batch_key' => $batchKey,
                    'updated_at' => now(),
                ]);

            $payload = $notifications->map(function (DiscordNotificationHistory $notification): array {
                $isApprovalDelivery = $this->isPendingApprovalCard($notification);

                return [
                    'id' => $notification->id,
                    'discord_server_id' => $notification->discordServer->discord_server_id,
                    'channel_id' => $isApprovalDelivery ? $notification->approval_channel_id : $notification->channel_id,
                    'payload' => $notification->payload,
                    'game_name' => $notification->game?->name ?? $notification->customEntry?->name,
                    'notification_type' => $notification->notification_type,
                    'delivery_mode' => $notification->delivery_mode,
                    'message_id' => $isApprovalDelivery && $notification->delivery_mode === 'edit'
                        ? $notification->approval_message_id
                        : $notification->message_id,
                    'is_crosspost' => ! $isApprovalDelivery && (bool) $notification->is_crosspost,
                    'is_approval_review' => $isApprovalDelivery,
                ];
            });

            return response()->json([
                'notifications' => $payload,
                'batch_key' => $batchKey,
                'count' => $payload->count(),
            ]);
        });
    }

    public function markDelivered(DiscordNotificationHistory $notification, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'message_id' => 'nullable|string',
            'batch_key' => 'required|string',
        ]);

        return DB::transaction(function () use ($notification, $validated) {
            $notification = DiscordNotificationHistory::whereKey($notification->id)->lockForUpdate()->firstOrFail();
            if ($notification->delivery_status === 'sent' && ! empty($validated['message_id']) && $notification->message_id === $validated['message_id']) {
                return response()->json(['message' => 'Already delivered']);
            }
            if ($notification->delivery_status === 'awaiting_approval' && ! empty($validated['message_id']) && $notification->approval_message_id === $validated['message_id']) {
                return response()->json(['message' => 'Approval card already delivered']);
            }
            if ($notification->delivery_status !== 'processing' || $notification->batch_key !== $validated['batch_key']) {
                return response()->json(['message' => 'Batch key mismatch', 'notification_status' => $notification->delivery_status], 409);
            }

            if ($this->isPendingApprovalCard($notification)) {
                $notification->update([
                    'delivery_status' => 'awaiting_approval',
                    'delivery_mode' => 'send',
                    'approval_message_id' => $validated['message_id'] ?? $notification->approval_message_id,
                    'error_message' => null,
                    'attempts' => 0,
                    'batch_key' => null,
                    'retry_at' => null,
                ]);

                return response()->json(['message' => 'Approval card delivered']);
            }

            $notification->update([
                'delivery_status' => 'sent',
                'sent_at' => now(),
                'error_message' => null,
                'batch_key' => null,
                'retry_at' => null,
                'message_id' => $validated['message_id'] ?? $notification->message_id,
            ]);
            if ($notification->delivery_mode === 'delete') {
                $this->catalogMessageSync->untrackMessage(
                    $notification->discord_server_id,
                    $notification->game_id,
                    $notification->custom_entry_id,
                    $notification->channel_id,
                );

                if ($notification->game_id) {
                    $server = DiscordServer::with('config')->find($notification->discord_server_id);
                    $game = Game::with(['tags', 'sourceLanguage', 'latestVersion'])->find($notification->game_id);
                    if (
                        $server
                        && $server->is_active
                        && $server->bot_present
                        && $server->config?->subscription_mode === 'all'
                        && $game
                        && ($game->is_visible || $game->isBotOnlyContent())
                    ) {
                        $routing = $this->routingService->evaluateRoutes($server, $game, 'new_game', $game->latestVersion);
                        if (! $routing->shouldSkip && isset($routing->targetChannels[$notification->channel_id])) {
                            app(MultiServerNotificationService::class)->queueServerNotification(
                                $server,
                                $game,
                                'new_game',
                                "New game: {$game->name}",
                                $game->latestVersion,
                            );
                        }
                    }
                }
            } elseif ($notification->notification_type === 'new_game' && $notification->game_id) {
                $this->catalogMessageSync->trackMessage(
                    $notification->discord_server_id,
                    $notification->game_id,
                    $notification->channel_id,
                    $notification->message_id,
                    $notification->payload_hash,
                );
            } elseif ($notification->notification_type === 'new_game' && $notification->game_id === null) {
                $entry = $notification->custom_entry_id
                    ? DiscordServerCustomEntry::query()
                        ->where('discord_server_id', $notification->discord_server_id)
                        ->find($notification->custom_entry_id)
                    : null;

                if (! $entry || $entry->channel_id !== $notification->channel_id) {
                    if (! empty($notification->message_id)) {
                        $this->catalogMessageSync->queueOrphanDelete(
                            $notification->discord_server_id,
                            $notification->channel_id,
                            $notification->message_id,
                        );
                    }
                } else {
                    $this->catalogMessageSync->trackCustomEntryMessage(
                        $notification->discord_server_id,
                        $entry->id,
                        $notification->channel_id,
                        $notification->message_id,
                        $notification->payload_hash,
                    );
                }
            } elseif ($notification->notification_type === 'update' && $notification->game_id) {
                DB::table('discord_server_games')->upsert(
                    [[
                        'discord_server_id' => $notification->discord_server_id,
                        'game_id' => $notification->game_id,
                        'last_announced_at' => now(),
                        'discord_updated_at' => now(),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]],
                    ['discord_server_id', 'game_id'],
                    ['last_announced_at', 'discord_updated_at', 'updated_at'],
                );
            } elseif ($notification->notification_type === 'update' && $notification->custom_entry_id) {
                DiscordServerCustomEntry::query()
                    ->where('discord_server_id', $notification->discord_server_id)
                    ->whereKey($notification->custom_entry_id)
                    ->update(['last_announced_at' => now()]);
            }

            return response()->json(['message' => 'Marked as delivered']);
        });
    }

    public function markFailed(DiscordNotificationHistory $notification, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'error_message' => 'nullable|string|max:1000',
            'batch_key' => 'required|string',
            'retryable' => 'boolean|nullable',
        ]);

        return DB::transaction(function () use ($notification, $validated) {
            $notification = DiscordNotificationHistory::whereKey($notification->id)->lockForUpdate()->firstOrFail();
            if ($notification->delivery_status !== 'processing' || $notification->batch_key !== $validated['batch_key']) {
                return response()->json(['message' => 'Batch key mismatch', 'notification_status' => $notification->delivery_status], 409);
            }
            $attempts = $notification->attempts + 1;
            $retry = ($validated['retryable'] ?? false) && $attempts < DiscordNotificationHistory::MAX_ATTEMPTS;

            if (! $retry && $notification->isPendingApprovalEdit()) {
                $notification->update([
                    'delivery_status' => 'awaiting_approval',
                    'delivery_mode' => 'send',
                    'error_message' => $validated['error_message'] ?? 'Unknown error',
                    'attempts' => 0,
                    'retry_at' => null,
                    'batch_key' => null,
                ]);

                return response()->json(['message' => 'Approval edit failed; review card remains awaiting approval']);
            }

            $notification->update([
                'delivery_status' => $retry ? 'pending' : 'failed',
                'error_message' => $validated['error_message'] ?? 'Unknown error',
                'attempts' => $attempts,
                'retry_at' => $retry ? now()->addMinutes(DiscordNotificationHistory::BACKOFF_MINUTES[$attempts - 1]) : null,
                'batch_key' => null,
                'sent_at' => null,
            ]);

            return response()->json(['message' => 'Marked as failed']);
        });
    }

    public function syncChannels(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'discord_server_id' => 'required|string',
            'channels' => 'required|array',
            'channels.*.id' => 'required|string',
            'channels.*.name' => 'required|string',
            'channels.*.type' => 'nullable|integer',
            'channels.*.nsfw' => 'nullable|boolean',
        ]);

        $server = DiscordServer::where('discord_server_id', $validated['discord_server_id'])->first();

        if (! $server) {
            return response()->json(['error' => 'Server not found'], 404);
        }

        $server->update([
            'available_channels' => $validated['channels'],
            'channels_synced_at' => now(),
        ]);

        return response()->json([
            'message' => 'Channels synced successfully',
            'count' => count($validated['channels']),
        ]);
    }

    public function botJoined(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'discord_server_id' => 'required|string',
            'discord_server_name' => 'required|string|max:255',
            'owner_discord_id' => 'nullable|string',
            'channels' => 'nullable|array',
        ]);

        $server = DiscordServer::updateOrCreate(
            ['discord_server_id' => $validated['discord_server_id']],
            [
                'discord_server_name' => $validated['discord_server_name'],
                'bot_present' => true,
                'bot_joined_at' => now(),
                'available_channels' => $validated['channels'] ?? null,
                'channels_synced_at' => ! empty($validated['channels']) ? now() : null,
            ],
        );

        if (empty($server->owner_user_id) && ! empty($validated['owner_discord_id'])) {
            $ownerUserId = SocialAccount::where('provider_name', 'discord')
                ->where('provider_id', $validated['owner_discord_id'])
                ->value('user_id');

            if ($ownerUserId) {
                $server->update(['owner_user_id' => $ownerUserId]);
            }
        }

        if (! $server->config) {
            DiscordServerConfig::create([
                'discord_server_id' => $server->id,
                'notification_format' => 'detailed',
            ]);
        }

        Log::info('Discord bot joined server', [
            'server_id' => $server->id,
            'discord_server_id' => $validated['discord_server_id'],
            'name' => $validated['discord_server_name'],
        ]);

        return response()->json([
            'message' => 'Server registration updated',
            'server' => $server->load('config'),
        ]);
    }

    public function reconcileGuilds(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'guilds' => 'present|array',
            'guilds.*.discord_server_id' => 'required|string',
            'guilds.*.discord_server_name' => 'required|string|max:255',
            'guilds.*.owner_discord_id' => 'nullable|string',
            'guilds.*.channels' => 'nullable|array',
        ]);

        if ($validated['guilds'] === []) {
            Log::info('Discord bot guild reconciliation received an empty snapshot; leaving current guild state unchanged');

            return response()->json(['message' => 'Empty guild snapshot ignored', 'count' => 0]);
        }

        return DB::transaction(function () use ($validated) {
            $activeGuildIds = collect($validated['guilds'])
                ->pluck('discord_server_id')
                ->all();

            DiscordServer::where('bot_present', true)
                ->when($activeGuildIds !== [], fn ($query) => $query->whereNotIn('discord_server_id', $activeGuildIds))
                ->update(['bot_present' => false]);

            foreach ($validated['guilds'] as $guild) {
                $server = DiscordServer::updateOrCreate(
                    ['discord_server_id' => $guild['discord_server_id']],
                    [
                        'discord_server_name' => $guild['discord_server_name'],
                        'bot_present' => true,
                        'bot_joined_at' => now(),
                        'available_channels' => $guild['channels'] ?? null,
                        'channels_synced_at' => ! empty($guild['channels']) ? now() : null,
                    ],
                );

                if (empty($server->owner_user_id) && ! empty($guild['owner_discord_id'])) {
                    $ownerUserId = SocialAccount::where('provider_name', 'discord')
                        ->where('provider_id', $guild['owner_discord_id'])
                        ->value('user_id');

                    if ($ownerUserId) {
                        $server->update(['owner_user_id' => $ownerUserId]);
                    }
                }

                DiscordServerConfig::firstOrCreate(
                    ['discord_server_id' => $server->id],
                    ['notification_format' => 'detailed'],
                );
            }

            Log::info('Discord bot guild state reconciled', [
                'active_guild_count' => count($activeGuildIds),
            ]);

            return response()->json([
                'message' => 'Guild state reconciled',
                'count' => count($activeGuildIds),
            ]);
        });
    }

    public function botLeft(Request $request, string $server): JsonResponse
    {
        $discordServer = DiscordServer::where('discord_server_id', $server)->first();

        if ($discordServer) {
            $discordServer->update(['bot_present' => false]);

            Log::info('Discord bot left server', [
                'server_id' => $discordServer->id,
                'discord_server_id' => $server,
            ]);
        }

        return response()->json(['message' => 'Server marked as inactive']);
    }

    private function isPendingApprovalCard(DiscordNotificationHistory $notification): bool
    {
        return ! empty($notification->approval_channel_id)
            && $notification->reviewed_at === null
            && (empty($notification->approval_message_id) || $notification->delivery_mode === 'edit');
    }
}
