<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\DiscordNotificationHistory;
use App\Models\DiscordServer;
use App\Models\Game;
use App\Models\GameVersion;
use App\Services\Discord\DiscordEmbedRendererService;
use App\Services\Discord\DiscordRoutingService;
use App\Services\Discord\DiscordUpdateReviewService;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Handles notifications for multiple Discord servers with per-server preferences.
 */
class MultiServerNotificationService
{
    public function __construct(
        private readonly DiscordRoutingService $routingService = new DiscordRoutingService,
        private readonly DiscordEmbedRendererService $embedRenderer = new DiscordEmbedRendererService,
    ) {}

    /**
     * Queue game update notifications for all subscribed and all-catalog servers.
     */
    public function queueGameUpdate(Game $game, GameVersion $version): void
    {
        $directServers = $game->discordServers()
            ->where('discord_servers.is_active', true)
            ->where('discord_servers.bot_present', true)
            ->wherePivot('is_active', true)
            ->with('config')
            ->get();

        $allModeServers = DiscordServer::query()
            ->where('is_active', true)
            ->where('bot_present', true)
            ->whereHas('config', fn ($query) => $query->where('subscription_mode', 'all'))
            ->with('config')
            ->get();

        $servers = $directServers->merge($allModeServers)->unique('id')->values();

        foreach ($servers as $server) {
            try {
                if ($this->wasAnnouncedAsNewGame($server, $game, $version)) {
                    Log::info('Skipping update notification for initial version already announced as new game', [
                        'server_id' => $server->id,
                        'game_id' => $game->id,
                        'game_version_id' => $version->id,
                    ]);

                    continue;
                }

                $this->queueServerNotification(
                    $server,
                    $game,
                    'update',
                    "Game updated: {$game->name}",
                    $version,
                );
            } catch (Exception $exception) {
                Log::error('Error queuing game update notification for server', [
                    'game_id' => $game->id,
                    'server_id' => $server->id,
                    'exception' => $exception,
                ]);
            }
        }

        $this->queueTagBasedNotifications($game, 'update', $version);

        Log::info('Queued game update notifications', [
            'game_id' => $game->id,
            'servers_count' => $servers->count(),
        ]);
    }

    /**
     * Queue new-game catalog notifications for all-mode servers.
     */
    public function queueNewGame(Game $game): void
    {
        $game->loadMissing(['tags', 'sourceLanguage', 'latestVersion']);

        $servers = DiscordServer::query()
            ->where('is_active', true)
            ->where('bot_present', true)
            ->whereHas('config', fn ($query) => $query->where('subscription_mode', 'all'))
            ->with('config')
            ->get();

        foreach ($servers as $server) {
            try {
                $this->queueServerNotification(
                    $server,
                    $game,
                    'new_game',
                    "New game: {$game->name}",
                    $game->latestVersion,
                );
            } catch (Exception $exception) {
                Log::error('Error queuing new game notification for server', [
                    'game_id' => $game->id,
                    'server_id' => $server->id,
                    'exception' => $exception,
                ]);
            }
        }
    }

    /**
     * Queue a notification for a specific server.
     */
    public function queueServerNotification(
        DiscordServer $server,
        Game $game,
        string $type = 'update',
        string $description = '',
        ?GameVersion $gameVersion = null,
    ): void {
        if (! $server->is_active || ! $server->bot_present) {
            return;
        }
        $config = $server->config;
        $result = $this->routingService->evaluateRoutes($server, $game, $type, $gameVersion);
        if ($result->shouldSkip) {
            Log::info('Notification skipped by routing rules', ['server_id' => $server->id, 'game_id' => $game->id]);

            return;
        }

        $targetChannels = $result->getTargetChannels();
        if (empty($targetChannels)) {
            Log::warning('No target channels for notification', ['server_id' => $server->id, 'game_id' => $game->id]);

            return;
        }

        $daysSinceLastAnnouncement = $type === 'update'
            ? app(DiscordUpdateReviewService::class)->daysSinceLastAnnouncement($server, $game)
            : null;

        foreach ($targetChannels as $target) {
            $channelId = $target['channel_id'];

            if ($type === 'new_game') {
                $alreadyTracked = DB::table('discord_catalog_messages')
                    ->where('discord_server_id', $server->id)
                    ->where('game_id', $game->id)
                    ->where('discord_channel_id', $channelId)
                    ->whereNotNull('discord_message_id')
                    ->exists();
                if ($alreadyTracked) {
                    DiscordNotificationHistory::query()
                        ->where('discord_server_id', $server->id)
                        ->where('game_id', $game->id)
                        ->where('channel_id', $channelId)
                        ->where('notification_type', 'new_game')
                        ->where('delivery_mode', 'delete')
                        ->where('delivery_status', 'pending')
                        ->update([
                            'delivery_status' => 'failed',
                            'batch_key' => null,
                            'retry_at' => null,
                            'error_message' => 'game_reshown',
                        ]);

                    continue;
                }
            }

            $payload = $this->embedRenderer->renderPayload($server, $game, $type, $gameVersion, $target['embed_override'] ?? null);
            $payloadHash = hash('sha256', json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            if (
                $type === 'update'
                && $gameVersion !== null
                && $config?->is_update_approval_required
                && ! empty($config->approval_channel_id)
                && in_array($config->approval_channel_id, $server->channelIds(), true)
            ) {
                app(DiscordUpdateReviewService::class)->queueCard(
                    $server,
                    $game,
                    $gameVersion,
                    $channelId,
                    $payload,
                    $payloadHash,
                    $daysSinceLastAnnouncement,
                );

                continue;
            }

            if (
                $type === 'update'
                && ($config?->update_cooldown_days ?? 0) > 0
                && $daysSinceLastAnnouncement !== null
                && $daysSinceLastAnnouncement < $config->update_cooldown_days
            ) {
                Log::info('Skipping direct update notification due to cooldown', [
                    'server_id' => $server->id,
                    'game_id' => $game->id,
                    'days_since_last' => $daysSinceLastAnnouncement,
                    'cooldown_days' => $config->update_cooldown_days,
                ]);

                continue;
            }

            if ($type === 'new_game') {
                $inFlightSend = DiscordNotificationHistory::query()
                    ->where('discord_server_id', $server->id)
                    ->where('game_id', $game->id)
                    ->where('notification_type', 'new_game')
                    ->where('channel_id', $channelId)
                    ->where('delivery_mode', 'send')
                    ->whereIn('delivery_status', ['pending', 'processing'])
                    ->exists();

                if ($inFlightSend) {
                    continue;
                }

                DiscordNotificationHistory::create([
                    'discord_server_id' => $server->id,
                    'game_id' => $game->id,
                    'game_version_id' => $gameVersion?->id,
                    'notification_type' => 'new_game',
                    'channel_id' => $channelId,
                    'delivery_mode' => 'send',
                    'delivery_status' => 'pending',
                    'is_crosspost' => false,
                    'payload' => $payload,
                    'payload_hash' => $payloadHash,
                ]);

                continue;
            }

            DiscordNotificationHistory::firstOrCreate([
                'discord_server_id' => $server->id,
                'game_id' => $game->id,
                'game_version_id' => $gameVersion?->id,
                'notification_type' => $type,
                'channel_id' => $channelId,
            ], [
                'delivery_mode' => 'send',
                'delivery_status' => 'pending',
                'is_crosspost' => $type === 'update' && (bool) ($config?->is_update_crosspost_enabled ?? false),
                'payload' => $payload,
                'payload_hash' => $payloadHash,
            ]);
        }

        Log::info('Queued server notification', [
            'server_id' => $server->id,
            'game_id' => $game->id,
            'channels' => count($targetChannels),
        ]);
    }

    /**
     * Queue notifications for tag-based subscriptions.
     */
    public function queueTagBasedNotifications(Game $game, string $type = 'update', ?GameVersion $gameVersion = null): void
    {
        try {
            $gameTags = $game->tags()->pluck('name')->toArray();

            if (empty($gameTags)) {
                return;
            }

            $servers = DiscordServer::whereHas('tagSubscriptions', function ($query) use ($gameTags) {
                $query->whereIn('tag_name', $gameTags)
                    ->where('is_subscribed', true);
            })
                ->whereDoesntHave('config', fn ($query) => $query->where('subscription_mode', 'all'))
                ->where('is_active', true)->where('bot_present', true)
                ->get();

            foreach ($servers as $server) {
                if (! $server->games()
                    ->where('games.id', $game->id)
                    ->wherePivot('is_active', true)
                    ->exists()) {
                    $this->queueServerNotification($server, $game, $type, gameVersion: $gameVersion);
                }
            }

            Log::info('Queued tag-based notifications', [
                'game_id' => $game->id,
                'tags' => $gameTags,
                'servers_count' => $servers->count(),
            ]);
        } catch (Exception $e) {
            Log::error('Error queuing tag-based notifications', [
                'game_id' => $game->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function getPendingNotifications(DiscordServer $server, int $limit = 50)
    {
        return $server->notificationHistory()
            ->pending()
            ->with('game')
            ->orderBy('created_at')
            ->limit($limit)
            ->get();
    }

    public function getAllPendingNotifications(int $limit = 100)
    {
        return DiscordNotificationHistory::pending()
            ->with(['discordServer', 'game'])
            ->orderBy('created_at')
            ->limit($limit)
            ->get();
    }

    /**
     * Mark notification as sent.
     */
    public function markAsSent(DiscordNotificationHistory $notification, ?string $messageId = null): void
    {
        $notification->markAsSent($messageId);

        Log::info('Notification marked as sent', [
            'notification_id' => $notification->id,
            'message_id' => $messageId,
        ]);
    }

    /**
     * Mark notification as failed.
     */
    public function markAsFailed(DiscordNotificationHistory $notification, ?string $errorMessage = null): void
    {
        $notification->markAsFailed($errorMessage);

        Log::warning('Notification marked as failed', [
            'notification_id' => $notification->id,
            'error' => $errorMessage,
        ]);
    }

    /**
     * Format notification message for a server.
     */
    public function formatNotification(DiscordServer $server, Game $game, string $type = 'update'): string
    {
        $config = $server->config;

        if (! $config) {
            return "{$game->name} has been updated.";
        }

        return $config->formatNotification($game, $type);
    }

    /**
     * Record manual update from Discord bot.
     */
    public function recordManualUpdate(DiscordServer $server, Game $game, ?string $messageId = null): void
    {
        try {
            $notification = DiscordNotificationHistory::create([
                'discord_server_id' => $server->id,
                'game_id' => $game->id,
                'notification_type' => 'manual',
                'message_id' => $messageId,
                'channel_id' => $server->resolveNotificationChannelId() ?? 'unknown',
                'delivery_status' => 'sent',
                'sent_at' => now(),
            ]);

            Log::info('Recorded manual update', [
                'notification_id' => $notification->id,
                'server_id' => $server->id,
                'game_id' => $game->id,
            ]);
        } catch (Exception $e) {
            Log::error('Error recording manual update', [
                'server_id' => $server->id,
                'game_id' => $game->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function wasAnnouncedAsNewGame(DiscordServer $server, Game $game, GameVersion $version): bool
    {
        $hasPriorVersion = $game->gameVersions()
            ->where('id', '!=', $version->id)
            ->when(
                $version->published_at !== null,
                fn ($query) => $query->where(fn ($q) => $q->where('published_at', '<', $version->published_at)
                    ->orWhere(fn ($q2) => $q2->where('published_at', $version->published_at)->where('id', '<', $version->id))),
                fn ($query) => $query->where('id', '<', $version->id),
            )
            ->exists();

        if ($hasPriorVersion) {
            return false;
        }

        return DiscordNotificationHistory::query()
            ->where('discord_server_id', $server->id)
            ->where('game_id', $game->id)
            ->where('notification_type', 'new_game')
            ->whereIn('delivery_status', ['pending', 'processing', 'sent'])
            ->where(fn ($query) => $query->where('game_version_id', $version->id)->orWhereNull('game_version_id'))
            ->exists();
    }
}
