<?php

declare(strict_types=1);

namespace App\Services\Discord;

use App\Models\DiscordNotificationHistory;
use App\Models\DiscordServer;
use App\Models\Game;
use App\Models\GameVersion;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class DiscordUpdateReviewService
{
    /**
     * Queue a staff review card for an update candidate.
     *
     * @param  array<string, mixed>  $payload
     */
    public function queueCard(
        DiscordServer $server,
        Game $game,
        GameVersion $gameVersion,
        string $channelId,
        array $payload,
        string $payloadHash,
        ?int $daysSinceLastAnnouncement,
    ): void {
        $config = $server->config;
        $renderer = app(DiscordEmbedRendererService::class);

        $alreadyQueued = DiscordNotificationHistory::query()
            ->where('discord_server_id', $server->id)
            ->where('game_id', $game->id)
            ->where('game_version_id', $gameVersion->id)
            ->where('notification_type', 'update')
            ->where('channel_id', $channelId)
            ->exists();

        if ($alreadyQueued) {
            return;
        }

        $telemetry = $renderer->computeVersionTextTelemetry($game, $gameVersion);

        if (
            $config->is_stats_wait_required
            && $telemetry['status'] === 'pending'
            && $gameVersion->published_at !== null
            && $gameVersion->published_at->gt(now()->subHour())
        ) {
            Log::info('Deferring update approval card until stats extraction completes', [
                'server_id' => $server->id,
                'game_id' => $game->id,
                'game_version_id' => $gameVersion->id,
            ]);

            return;
        }

        if (
            $config->is_no_text_update_auto_dismissed
            && $telemetry['status'] === 'available'
            && ($telemetry['word_diff'] ?? 0) <= 0
            && ($telemetry['block_diff'] ?? 0) <= 0
        ) {
            DiscordNotificationHistory::create([
                'discord_server_id' => $server->id,
                'game_id' => $game->id,
                'game_version_id' => $gameVersion->id,
                'notification_type' => 'update',
                'channel_id' => $channelId,
                'approval_channel_id' => $config->approval_channel_id,
                'delivery_status' => 'dismissed',
                'error_message' => 'auto_dismissed_no_text_change',
                'payload' => $payload,
                'payload_hash' => $payloadHash,
                'reviewed_at' => now(),
            ]);

            return;
        }

        $notification = DiscordNotificationHistory::create([
            'discord_server_id' => $server->id,
            'game_id' => $game->id,
            'game_version_id' => $gameVersion->id,
            'notification_type' => 'update',
            'channel_id' => $channelId,
            'approval_channel_id' => $config->approval_channel_id,
            'is_crosspost' => (bool) $config->is_update_crosspost_enabled,
            'delivery_status' => 'pending',
            'payload' => $payload,
            'payload_hash' => $payloadHash,
        ]);

        $approvalPayload = $renderer->renderUpdateApprovalPayload(
            $server,
            $game,
            $gameVersion,
            $notification,
            $telemetry,
            $daysSinceLastAnnouncement,
            $payload,
        );
        $notification->update(['payload' => $approvalPayload]);
    }

    /**
     * Approve an update review candidate and queue its delivery.
     */
    public function approve(
        DiscordNotificationHistory $notification,
        string $reviewerDiscordId,
        ?string $customTitle = null,
        ?string $customDescription = null,
    ): DiscordNotificationHistory {
        $notification->loadMissing(['discordServer.config', 'game.tags', 'game.sourceLanguage', 'gameVersion']);
        $server = $notification->discordServer;
        $game = $notification->game;
        $version = $notification->gameVersion;

        $renderer = app(DiscordEmbedRendererService::class);
        $routing = $game
            ? app(DiscordRoutingService::class)->evaluateRoutes($server, $game, 'update', $version)
            : null;
        $embedOverride = $routing?->targetChannels[$notification->channel_id]['embed_override'] ?? null;

        $payload = $game
            ? $renderer->renderPayload($server, $game, 'update', $version, $embedOverride)
            : ($notification->payload ?? []);

        if ($customTitle !== null && trim($customTitle) !== '' && isset($payload['embeds'][0])) {
            $payload['embeds'][0]['title'] = mb_strimwidth(trim($customTitle), 0, 256, '…');
        }
        if ($customDescription !== null && trim($customDescription) !== '' && isset($payload['embeds'][0])) {
            $payload['embeds'][0]['description'] = mb_strimwidth(trim($customDescription), 0, 4096, '…');
        }

        $payloadHash = hash('sha256', json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        $notification->update([
            'delivery_status' => 'pending',
            'delivery_mode' => 'send',
            'payload' => $payload,
            'payload_hash' => $payloadHash,
            'is_crosspost' => (bool) ($server->config?->is_update_crosspost_enabled ?? $notification->is_crosspost),
            'reviewed_by_discord_id' => $reviewerDiscordId,
            'reviewed_at' => now(),
            'attempts' => 0,
            'batch_key' => null,
            'retry_at' => null,
            'error_message' => null,
        ]);

        if ($game) {
            DB::table('discord_server_games')->upsert(
                [[
                    'discord_server_id' => $server->id,
                    'game_id' => $game->id,
                    'last_announced_at' => now(),
                    'discord_updated_at' => now(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]],
                ['discord_server_id', 'game_id'],
                ['last_announced_at', 'discord_updated_at', 'updated_at'],
            );

            app(DiscordCatalogMessageSyncService::class)->queueForGame($game);
        }

        return $notification->fresh();
    }

    /**
     * Dismiss an update review candidate.
     */
    public function dismiss(
        DiscordNotificationHistory $notification,
        string $reviewerDiscordId,
    ): DiscordNotificationHistory {
        $notification->update([
            'delivery_status' => 'dismissed',
            'delivery_mode' => 'send',
            'reviewed_by_discord_id' => $reviewerDiscordId,
            'reviewed_at' => now(),
            'batch_key' => null,
            'retry_at' => null,
        ]);

        return $notification->fresh();
    }

    /**
     * Queue an in-place edit of pending staff review cards.
     */
    public function refreshCardsForVersion(GameVersion $version): int
    {
        $notifications = DiscordNotificationHistory::query()
            ->where('game_version_id', $version->id)
            ->where('notification_type', 'update')
            ->where('delivery_status', 'awaiting_approval')
            ->whereNull('reviewed_at')
            ->whereNotNull('approval_channel_id')
            ->whereNotNull('approval_message_id')
            ->with(['discordServer.config', 'game.tags', 'game.sourceLanguage', 'game.latestVersion'])
            ->get();

        if ($notifications->isEmpty()) {
            return 0;
        }

        $renderer = app(DiscordEmbedRendererService::class);
        $routingService = app(DiscordRoutingService::class);
        $updated = 0;

        foreach ($notifications as $notification) {
            $server = $notification->discordServer;
            $game = $notification->game;
            if (! $server || ! $game || ! $server->is_active || ! $server->bot_present) {
                continue;
            }

            $routing = $routingService->evaluateRoutes($server, $game, 'update', $version);
            $embedOverride = $routing->targetChannels[$notification->channel_id]['embed_override'] ?? null;
            $targetPayload = $renderer->renderPayload($server, $game, 'update', $version, $embedOverride);
            $telemetry = $renderer->computeVersionTextTelemetry($game, $version);
            $daysSinceLast = $this->daysSinceLastAnnouncement($server, $game);

            $approvalPayload = $renderer->renderUpdateApprovalPayload(
                $server,
                $game,
                $version,
                $notification,
                $telemetry,
                $daysSinceLast,
                $targetPayload,
            );

            $currentJson = json_encode($notification->payload ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $nextJson = json_encode($approvalPayload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            if ($currentJson === $nextJson) {
                continue;
            }

            $notification->update([
                'delivery_mode' => 'edit',
                'delivery_status' => 'pending',
                'payload' => $approvalPayload,
                'payload_hash' => hash('sha256', $nextJson),
                'attempts' => 0,
                'batch_key' => null,
                'retry_at' => null,
                'error_message' => null,
            ]);
            $updated++;
        }

        return $updated;
    }

    public function daysSinceLastAnnouncement(DiscordServer $server, Game $game): ?int
    {
        $lastAnnounced = DB::table('discord_server_games')
            ->where('discord_server_id', $server->id)
            ->where('game_id', $game->id)
            ->value('last_announced_at');

        if ($lastAnnounced) {
            return (int) floor(Carbon::parse($lastAnnounced)->diffInDays(now()));
        }

        $lastSent = DiscordNotificationHistory::query()
            ->where('discord_server_id', $server->id)
            ->where('game_id', $game->id)
            ->where('notification_type', 'update')
            ->where('delivery_status', 'sent')
            ->max('sent_at');

        return $lastSent ? (int) floor(Carbon::parse($lastSent)->diffInDays(now())) : null;
    }
}
