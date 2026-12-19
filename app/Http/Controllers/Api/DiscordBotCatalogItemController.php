<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ResolvesDiscordServer;
use App\Http\Controllers\Controller;
use App\Models\DiscordServer;
use App\Models\DiscordServerCustomEntry;
use App\Models\DiscordServerGameOverride;
use App\Models\Game;
use App\Services\Discord\DiscordCatalogMessageSyncService;
use App\Services\Discord\DiscordCatalogSearchPresenter;
use App\Services\Discord\DiscordEmbedRendererService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DiscordBotCatalogItemController extends Controller
{
    use ResolvesDiscordServer;

    public function __construct(private readonly DiscordCatalogSearchPresenter $presenter) {}

    public function showCatalogItem(string $discordServerId, string $targetType, int $targetId): JsonResponse
    {
        $server = $this->resolveServer($discordServerId);
        if (! in_array($targetType, ['game', 'custom'], true)) {
            return response()->json(['error' => 'Invalid target type'], 422);
        }

        $baseUrl = rtrim((string) config('app.url'), '/');

        if ($targetType === 'game') {
            $game = Game::with('latestVersion')->findOrFail($targetId);
            $meta = $this->presenter->serverGameMeta($server, $game);
            $override = $server->gameOverrides()->where('game_id', $game->id)->first();

            return response()->json([
                'target_type' => 'game',
                'id' => $game->id,
                'name' => $game->effective_name ?? $game->name,
                'description' => $game->effective_description ?? $game->description,
                'status' => $game->status,
                'has_android_support' => (bool) ($game->latestVersion?->is_android ?? $game->is_android ?? false),
                'author_name' => $game->developer ?: $game->authors,
                'url' => $game->getPrimaryUrl(),
                'abbreviations' => $meta['abbreviations'],
                'discord_tags' => $meta['discord_tags'],
                'is_fvn_li_link_disabled' => $meta['is_fvn_li_link_disabled'],
                'override_channel_id' => $override?->channel_id,
                'is_ignored' => (bool) ($override?->is_ignored ?? false),
                'admin_url' => "{$baseUrl}/admin/games/{$game->id}/edit",
            ]);
        }

        $entry = DiscordServerCustomEntry::query()
            ->where('discord_server_id', $server->id)
            ->findOrFail($targetId);

        return response()->json([
            'target_type' => 'custom',
            'id' => $entry->id,
            'name' => $entry->name,
            'description' => $entry->description,
            'status' => $entry->status,
            'has_android_support' => $entry->has_android_support,
            'author_name' => $entry->author_name,
            'thumbnail_url' => $entry->thumbnail_url,
            'url' => $entry->url,
            'content_type' => $entry->content_type,
            'channel_id' => $entry->channel_id,
            'abbreviations' => $entry->abbreviations ?? [],
            'discord_tags' => $entry->discord_tags ?? [],
            'admin_url' => "{$baseUrl}/dashboard/discord/{$server->id}",
        ]);
    }

    public function updateCatalogItem(string $discordServerId, string $targetType, int $targetId, Request $request): JsonResponse
    {
        $server = $this->resolveServer($discordServerId);

        return match ($targetType) {
            'game' => $this->updateGame($server, $targetId, $request),
            'custom' => $this->updateCustomEntry($server, $targetId, $request),
            default => response()->json(['error' => 'Invalid target type'], 422),
        };
    }

    private function updateGame(DiscordServer $server, int $targetId, Request $request): JsonResponse
    {
        $renderer = app(DiscordEmbedRendererService::class);
        $game = Game::with(['tags', 'sourceLanguage', 'latestVersion'])->findOrFail($targetId);

        $validated = $request->validate([
            'abbreviations' => 'sometimes|array|max:50',
            'abbreviations.*' => 'string|max:120',
            'discord_tags' => 'sometimes|array|max:50',
            'discord_tags.*' => 'string|max:80',
            'is_fvn_li_link_disabled' => 'sometimes|boolean',
            'override_channel_id' => $server->channelValidationRules(),
            'is_ignored' => 'sometimes|boolean',
        ]);

        $serverGameUpdates = [];
        if (array_key_exists('abbreviations', $validated)) {
            $serverGameUpdates['abbreviations'] = json_encode(array_values(array_unique(array_filter(array_map('trim', $validated['abbreviations'])))), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }
        if (array_key_exists('discord_tags', $validated)) {
            $serverGameUpdates['discord_tags'] = json_encode(array_values(array_unique(array_filter(array_map('trim', $validated['discord_tags'])))), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }
        if (array_key_exists('is_fvn_li_link_disabled', $validated)) {
            $serverGameUpdates['is_fvn_li_link_disabled'] = (bool) $validated['is_fvn_li_link_disabled'];
        }

        if ($serverGameUpdates !== []) {
            $serverGameUpdates['discord_updated_at'] = now();
            $serverGameUpdates['updated_at'] = now();
            DB::table('discord_server_games')->upsert(
                [$serverGameUpdates + [
                    'discord_server_id' => $server->id,
                    'game_id' => $game->id,
                    'created_at' => now(),
                ]],
                ['discord_server_id', 'game_id'],
                array_keys($serverGameUpdates),
            );
        }

        $routeChanged = false;
        if (array_key_exists('override_channel_id', $validated) || array_key_exists('is_ignored', $validated)) {
            $overrideData = [];
            if (array_key_exists('override_channel_id', $validated)) {
                $overrideData['channel_id'] = $validated['override_channel_id'];
            }
            if (array_key_exists('is_ignored', $validated)) {
                $overrideData['is_ignored'] = (bool) $validated['is_ignored'];
            }

            DiscordServerGameOverride::updateOrCreate(
                ['discord_server_id' => $server->id, 'game_id' => $game->id],
                $overrideData,
            );
            $routeChanged = true;
        }

        if ($routeChanged) {
            app(DiscordCatalogMessageSyncService::class)->queueForGame($game);
        }

        $override = $server->gameOverrides()->where('game_id', $game->id)->first();
        $payload = $renderer->renderPayload($server, $game, 'new_game', $game->latestVersion, $override?->new_game_embed);
        $hash = hash('sha256', json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        if (! $routeChanged) {
            DB::table('discord_catalog_messages')
                ->where('discord_server_id', $server->id)
                ->where('game_id', $game->id)
                ->update(['discord_payload_hash' => $hash, 'updated_at' => now()]);
        }

        return response()->json([
            'message' => 'Catalog item updated',
            'route_changed' => $routeChanged,
            'payload' => $payload,
        ]);
    }

    private function updateCustomEntry(DiscordServer $server, int $targetId, Request $request): JsonResponse
    {
        $renderer = app(DiscordEmbedRendererService::class);
        $entry = DiscordServerCustomEntry::query()
            ->where('discord_server_id', $server->id)
            ->findOrFail($targetId);

        $validated = $request->validate([
            'name' => 'sometimes|string|min:1|max:255',
            'description' => 'sometimes|nullable|string|max:2000',
            'author_name' => 'sometimes|nullable|string|max:255',
            'status' => 'sometimes|string|max:100',
            'has_android_support' => 'sometimes|boolean',
            'thumbnail_url' => 'sometimes|nullable|url|max:1000',
            'abbreviations' => 'sometimes|array|max:50',
            'abbreviations.*' => 'string|max:120',
            'discord_tags' => 'sometimes|array|max:50',
            'discord_tags.*' => 'string|max:80',
            'channel_id' => $server->channelValidationRules(),
        ]);

        if (isset($validated['abbreviations'])) {
            $validated['abbreviations'] = array_values(array_unique(array_filter(array_map('trim', $validated['abbreviations']))));
        }
        if (isset($validated['discord_tags'])) {
            $validated['discord_tags'] = array_values(array_unique(array_filter(array_map('trim', $validated['discord_tags']))));
        }

        $previousChannelId = $entry->channel_id;
        $channelChanged = array_key_exists('channel_id', $validated) && $validated['channel_id'] !== $previousChannelId;
        $sync = app(DiscordCatalogMessageSyncService::class);

        if ($channelChanged) {
            if ($previousChannelId) {
                $sync->cancelPendingForCustomEntry($server->id, $entry->id, $previousChannelId, 'custom_entry_channel_changed', true);
                if ($entry->discord_message_id) {
                    $sync->queueDeleteForCustomEntry($server, $entry, $previousChannelId);
                }
            }
            $validated['discord_message_id'] = null;
            $validated['discord_payload_hash'] = null;
        }

        $entry->update($validated);
        $entry->refresh();

        if ($channelChanged) {
            $sync->queueForCustomEntry($entry);
        }

        $payload = $renderer->renderCustomEntryPayload($server, $entry, 'new_game');
        $hash = hash('sha256', json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        if (! $channelChanged) {
            $entry->update(['discord_payload_hash' => $hash]);
        }

        return response()->json([
            'message' => 'Custom catalog entry updated',
            'route_changed' => $channelChanged,
            'payload' => $payload,
        ]);
    }
}
