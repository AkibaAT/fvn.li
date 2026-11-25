<?php

declare(strict_types=1);

namespace App\Services\Discord;

use App\Models\DiscordNotificationHistory;
use App\Models\DiscordServer;
use App\Models\DiscordServerCustomEntry;
use App\Models\Game;
use Illuminate\Support\Facades\DB;

class DiscordCatalogMessageSyncService
{
    public function __construct(
        private readonly DiscordRoutingService $routingService = new DiscordRoutingService,
        private readonly DiscordEmbedRendererService $embedRenderer = new DiscordEmbedRendererService,
    ) {}

    public function trackMessage(int $serverId, int $gameId, string $channelId, ?string $messageId, ?string $hash = null): void
    {
        $identity = ['discord_server_id' => $serverId, 'game_id' => $gameId];
        $values = ['discord_message_id' => $messageId, 'discord_payload_hash' => $hash, 'updated_at' => now()];
        DB::table('discord_catalog_messages')->upsert(
            [$identity + ['discord_channel_id' => $channelId, 'created_at' => now()] + $values],
            ['discord_server_id', 'game_id', 'discord_channel_id'], array_keys($values),
        );

        // Keep the legacy API's primary destination without replacing it with each additional channel.
        DB::table('discord_server_games')->insertOrIgnore($identity + ['created_at' => now(), 'updated_at' => now()]);
        DB::table('discord_server_games')->where($identity)
            ->where(fn ($query) => $query->whereNull('discord_channel_id')->orWhere('discord_channel_id', $channelId))
            ->update($values + ['discord_channel_id' => $channelId, 'discord_updated_at' => now()]);
    }

    public function trackCustomEntryMessage(int $serverId, int $customEntryId, string $channelId, ?string $messageId, ?string $hash = null): void
    {
        DiscordServerCustomEntry::query()
            ->where('discord_server_id', $serverId)
            ->whereKey($customEntryId)
            ->update([
                'channel_id' => $channelId,
                'discord_message_id' => $messageId,
                'discord_payload_hash' => $hash,
            ]);
    }

    public function untrackMessage(int $serverId, ?int $gameId, ?int $customEntryId, string $channelId): void
    {
        if ($gameId !== null) {
            DB::table('discord_catalog_messages')
                ->where('discord_server_id', $serverId)
                ->where('game_id', $gameId)
                ->where('discord_channel_id', $channelId)
                ->delete();

            DB::table('discord_server_games')
                ->where('discord_server_id', $serverId)
                ->where('game_id', $gameId)
                ->where('discord_channel_id', $channelId)
                ->update([
                    'discord_channel_id' => null,
                    'discord_message_id' => null,
                    'discord_payload_hash' => null,
                    'updated_at' => now(),
                ]);
        }

        if ($customEntryId !== null) {
            DiscordServerCustomEntry::query()
                ->where('discord_server_id', $serverId)
                ->whereKey($customEntryId)
                ->where('channel_id', $channelId)
                ->update([
                    'discord_message_id' => null,
                    'discord_payload_hash' => null,
                ]);
        }
    }

    public function queueForGame(Game|int $game): int
    {
        $game = $game instanceof Game ? $game : Game::find($game);
        if (! $game) {
            return 0;
        }

        $game->loadMissing(['tags', 'sourceLanguage', 'latestVersion']);
        $metadataRows = DB::table('discord_catalog_messages')
            ->where('game_id', $game->id)
            ->whereNotNull('discord_channel_id')
            ->get();

        if (! $game->is_visible && ! $game->isBotOnlyContent()) {
            DiscordNotificationHistory::where('game_id', $game->id)
                ->whereIn('delivery_mode', ['send', 'edit'])
                ->whereIn('delivery_status', ['pending', 'processing'])
                ->update(['delivery_status' => 'failed', 'batch_key' => null, 'error_message' => 'game_hidden']);

            $deletedQueued = 0;
            foreach ($metadataRows as $metadata) {
                if (! $metadata->discord_message_id) {
                    continue;
                }
                $server = DiscordServer::with('config')
                    ->whereKey($metadata->discord_server_id)
                    ->where('is_active', true)
                    ->where('bot_present', true)
                    ->first();
                if ($server?->config?->subscription_mode === 'all') {
                    $deletedQueued += $this->queueDelete($server, $game->id, null, $metadata->discord_channel_id, $metadata->discord_message_id);
                }
            }

            return $deletedQueued;
        }

        $queued = 0;

        foreach ($metadataRows as $metadata) {
            $server = DiscordServer::with(['config', 'gameOverrides'])
                ->whereKey($metadata->discord_server_id)
                ->where('is_active', true)
                ->where('bot_present', true)
                ->first();
            if (! $server) {
                continue;
            }

            $override = $server->gameOverrides->firstWhere('game_id', $game->id);
            $routing = $this->routingService->evaluateRoutes($server, $game, 'new_game', $game->latestVersion);
            $manageLifecycle = $server->config?->subscription_mode === 'all';
            if ($routing->shouldSkip || ! isset($routing->targetChannels[$metadata->discord_channel_id])) {
                DiscordNotificationHistory::where('discord_server_id', $server->id)
                    ->where('game_id', $game->id)
                    ->where('channel_id', $metadata->discord_channel_id)
                    ->where('notification_type', 'new_game')
                    ->whereIn('delivery_mode', ['send', 'edit'])
                    ->whereIn('delivery_status', ['pending', 'processing'])
                    ->update(['delivery_status' => 'failed', 'batch_key' => null, 'error_message' => 'catalog_route_changed']);

                if ($manageLifecycle) {
                    if ($metadata->discord_message_id) {
                        $queued += $this->queueDelete($server, $game->id, null, $metadata->discord_channel_id, $metadata->discord_message_id);
                    }

                    if (! $routing->shouldSkip) {
                        foreach ($routing->targetChannels as $newChannelId => $target) {
                            $alreadyInNewChannel = DB::table('discord_catalog_messages')
                                ->where('discord_server_id', $server->id)
                                ->where('game_id', $game->id)
                                ->where('discord_channel_id', $newChannelId)
                                ->exists();
                            if ($alreadyInNewChannel) {
                                continue;
                            }

                            $template = $target['embed_override'] ?? $override?->new_game_embed;
                            $payload = $this->embedRenderer->renderPayload($server, $game, 'new_game', $game->latestVersion, $template);
                            $hash = hash('sha256', json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

                            $queued += $this->queueCatalogWrite($server->id, $game->id, null, $game->latestVersion?->id, $newChannelId, 'send', null, $payload, $hash);
                        }
                    }
                }

                continue;
            }

            DiscordNotificationHistory::query()
                ->where('discord_server_id', $server->id)
                ->where('game_id', $game->id)
                ->where('channel_id', $metadata->discord_channel_id)
                ->where('notification_type', 'new_game')
                ->where('delivery_mode', 'delete')
                ->where('delivery_status', 'pending')
                ->update([
                    'delivery_status' => 'failed',
                    'batch_key' => null,
                    'retry_at' => null,
                    'error_message' => 'game_reshown',
                ]);
            $template = $routing->targetChannels[$metadata->discord_channel_id]['embed_override'] ?? $override?->new_game_embed;
            $payload = $this->embedRenderer->renderPayload($server, $game, 'new_game', $game->latestVersion, $template);
            $hash = hash('sha256', json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            if ($metadata->discord_message_id && $metadata->discord_payload_hash === $hash) {
                continue;
            }

            $deliveryMode = $metadata->discord_message_id ? 'edit' : 'send';
            $queued += $this->queueCatalogWrite(
                $server->id,
                $game->id,
                null,
                $game->latestVersion?->id,
                $metadata->discord_channel_id,
                $deliveryMode,
                $metadata->discord_message_id,
                $payload,
                $hash,
            );
        }

        return $queued;
    }

    public function queueForCustomEntry(DiscordServerCustomEntry $entry): int
    {
        if (! $entry->channel_id) {
            return 0;
        }

        $server = DiscordServer::with('config')
            ->whereKey($entry->discord_server_id)
            ->where('is_active', true)
            ->where('bot_present', true)
            ->first();
        if (! $server || ! in_array($entry->channel_id, $server->channelIds(), true)) {
            return 0;
        }

        $payload = app(DiscordEmbedRendererService::class)->renderCustomEntryPayload($server, $entry, 'new_game');
        $hash = hash('sha256', json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        if ($entry->discord_message_id && $entry->discord_payload_hash === $hash) {
            return 0;
        }

        return $this->queueCatalogWrite(
            $server->id,
            null,
            $entry->id,
            null,
            $entry->channel_id,
            $entry->discord_message_id ? 'edit' : 'send',
            $entry->discord_message_id,
            $payload,
            $hash,
        );
    }

    public function cancelPendingForCustomEntry(
        int $serverId,
        int $customEntryId,
        ?string $channelId = null,
        string $reason = 'custom_entry_deleted',
        bool $onlyCatalogWrites = false,
    ): int {
        return DiscordNotificationHistory::query()
            ->where('discord_server_id', $serverId)
            ->where('custom_entry_id', $customEntryId)
            ->when($channelId !== null, fn ($q) => $q->where('channel_id', $channelId))
            ->when($onlyCatalogWrites, fn ($q) => $q->where('notification_type', 'new_game'))
            ->whereIn('delivery_mode', ['send', 'edit'])
            ->where('delivery_status', 'pending')
            ->update([
                'delivery_status' => 'failed',
                'batch_key' => null,
                'retry_at' => null,
                'error_message' => $reason,
            ]);
    }

    public function queueOrphanDelete(int $serverId, string $channelId, string $messageId): int
    {
        $server = DiscordServer::query()
            ->whereKey($serverId)
            ->where('is_active', true)
            ->where('bot_present', true)
            ->first();

        if (! $server || ! in_array($channelId, $server->channelIds(), true)) {
            return 0;
        }

        return $this->queueDelete($server, null, null, $channelId, $messageId);
    }

    public function queueDeleteForCustomEntry(DiscordServer $server, DiscordServerCustomEntry $entry, ?string $channelId = null): int
    {
        $targetChannel = $channelId ?? $entry->channel_id;
        if (! $targetChannel || ! $entry->discord_message_id) {
            return 0;
        }

        if (! $server->is_active || ! $server->bot_present || ! in_array($targetChannel, $server->channelIds(), true)) {
            return 0;
        }

        return $this->queueDelete($server, null, $entry->id, $targetChannel, $entry->discord_message_id);
    }

    public function queueAll(): int
    {
        $queued = 0;
        DB::table('discord_catalog_messages')
            ->whereNotNull('discord_channel_id')
            ->distinct()
            ->orderBy('game_id')
            ->pluck('game_id')
            ->each(function (int $gameId) use (&$queued): void {
                $queued += $this->queueForGame($gameId);
            });

        return $queued;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function queueCatalogWrite(
        int $serverId,
        ?int $gameId,
        ?int $customEntryId,
        ?int $gameVersionId,
        string $channelId,
        string $deliveryMode,
        ?string $messageId,
        array $payload,
        string $hash,
    ): int {
        $inFlightQuery = DiscordNotificationHistory::query()
            ->where('discord_server_id', $serverId)
            ->where('game_id', $gameId)
            ->where('custom_entry_id', $customEntryId)
            ->where('channel_id', $channelId)
            ->where('notification_type', 'new_game')
            ->where('delivery_mode', $deliveryMode)
            ->whereIn('delivery_status', ['pending', 'processing']);

        if ($deliveryMode === 'send') {
            $existingSend = $inFlightQuery->first();
            if ($existingSend) {
                if ($existingSend->delivery_status === 'pending' && $existingSend->payload_hash !== $hash) {
                    $existingSend->update([
                        'game_version_id' => $gameVersionId,
                        'payload' => $payload,
                        'payload_hash' => $hash,
                    ]);
                }

                return 0;
            }
        } elseif ($inFlightQuery->where('payload_hash', $hash)->exists()) {
            return 0;
        }

        DiscordNotificationHistory::create([
            'discord_server_id' => $serverId,
            'game_id' => $gameId,
            'custom_entry_id' => $customEntryId,
            'game_version_id' => $gameVersionId,
            'notification_type' => 'new_game',
            'delivery_mode' => $deliveryMode,
            'message_id' => $messageId,
            'channel_id' => $channelId,
            'delivery_status' => 'pending',
            'payload' => $payload,
            'payload_hash' => $hash,
        ]);

        return 1;
    }

    private function queueDelete(
        DiscordServer $server,
        ?int $gameId,
        ?int $customEntryId,
        string $channelId,
        string $messageId,
    ): int {
        $alreadyQueued = DiscordNotificationHistory::query()
            ->where('discord_server_id', $server->id)
            ->where('channel_id', $channelId)
            ->where('message_id', $messageId)
            ->where('delivery_mode', 'delete')
            ->whereIn('delivery_status', ['pending', 'processing'])
            ->exists();

        if ($alreadyQueued) {
            return 0;
        }

        DiscordNotificationHistory::create([
            'discord_server_id' => $server->id,
            'game_id' => $gameId,
            'custom_entry_id' => $customEntryId,
            'notification_type' => 'new_game',
            'delivery_mode' => 'delete',
            'message_id' => $messageId,
            'channel_id' => $channelId,
            'delivery_status' => 'pending',
            'payload' => null,
        ]);

        return 1;
    }
}
