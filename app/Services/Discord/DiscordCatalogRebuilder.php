<?php

declare(strict_types=1);

namespace App\Services\Discord;

use App\Models\DiscordServer;
use App\Models\DiscordServerCustomEntry;
use App\Models\Game;
use Illuminate\Support\Facades\DB;

class DiscordCatalogRebuilder
{
    public function __construct(
        private readonly DiscordCatalogMessageSyncService $sync,
        private readonly DiscordEmbedRendererService $renderer,
        private readonly DiscordRoutingService $routingService,
    ) {}

    /**
     * Queue catalog sends and edits for a server.
     *
     * @return array{games_queued: int, custom_entries_queued: int}
     */
    public function rebuild(DiscordServer $server, ?string $onlyChannelId = null): array
    {
        $server->loadMissing(['config', 'gameOverrides']);

        return [
            'games_queued' => $this->queueGames($server, $onlyChannelId),
            'custom_entries_queued' => $this->queueCustomEntries($server, $onlyChannelId),
        ];
    }

    private function queueGames(DiscordServer $server, ?string $onlyChannelId): int
    {
        $renderer = $this->renderer;
        $routingService = $this->routingService;
        $queued = 0;

        $gameIds = Game::query()
            ->leftJoin('discord_server_games as dsg', function ($join) use ($server): void {
                $join->on('dsg.game_id', '=', 'games.id')
                    ->where('dsg.discord_server_id', '=', $server->id);
            })
            ->where(function ($query) use ($server): void {
                if ($server->config?->subscription_mode === 'all') {
                    $query->where('games.is_visible', true)
                        ->orWhere(function ($botOnlyQuery): void {
                            $botOnlyQuery->whereIn('games.content_type', ['adjacent', 'other'])
                                ->whereNotNull('dsg.game_id');
                        });
                } else {
                    $query->where(function ($subscribedQuery) use ($server): void {
                        $subscribedQuery->where('games.is_visible', true)
                            ->where(function ($inner) use ($server): void {
                                $inner->whereIn('games.id', $server->activeGameSubscriptions()->select('game_id'))
                                    ->orWhereNotNull('dsg.game_id');
                            });
                    })->orWhere(function ($botOnlyQuery): void {
                        $botOnlyQuery->whereIn('games.content_type', ['adjacent', 'other'])
                            ->whereNotNull('dsg.game_id');
                    });
                }
            })
            ->orderByRaw('COALESCE(dsg.last_announced_at, (SELECT gv.published_at FROM game_versions gv WHERE gv.game_id = games.id AND gv.is_latest = true ORDER BY gv.id DESC LIMIT 1), to_timestamp(0)) ASC')
            ->orderBy('games.id')
            ->pluck('games.id')
            ->all();

        foreach (array_chunk($gameIds, 200) as $chunkIds) {
            $gamesById = Game::query()
                ->with(['tags', 'sourceLanguage', 'latestVersion'])
                ->whereIn('id', $chunkIds)
                ->get()
                ->keyBy('id');

            $existingCatalog = DB::table('discord_catalog_messages')
                ->where('discord_server_id', $server->id)
                ->whereIn('game_id', $chunkIds)
                ->get()
                ->groupBy('game_id');

            foreach ($chunkIds as $gameId) {
                $game = $gamesById->get($gameId);
                if (! $game) {
                    continue;
                }

                $routing = $routingService->evaluateRoutes($server, $game, 'new_game', $game->latestVersion);
                if ($routing->shouldSkip) {
                    continue;
                }

                $override = $server->gameOverrides->firstWhere('game_id', $game->id);
                $trackedForGame = $existingCatalog->get($game->id, collect());

                foreach ($routing->targetChannels as $channelId => $target) {
                    if ($onlyChannelId !== null && $channelId !== $onlyChannelId) {
                        continue;
                    }

                    $template = $target['embed_override'] ?? $override?->new_game_embed;
                    $payload = $renderer->renderPayload($server, $game, 'new_game', $game->latestVersion, $template);
                    $hash = hash('sha256', json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

                    $existing = $trackedForGame->firstWhere('discord_channel_id', $channelId);
                    if ($existing && ! empty($existing->discord_message_id)) {
                        if ($existing->discord_payload_hash === $hash) {
                            continue;
                        }

                        $queued += $this->sync->queueCatalogWrite(
                            $server->id,
                            $game->id,
                            null,
                            $game->latestVersion?->id,
                            $channelId,
                            'edit',
                            (string) $existing->discord_message_id,
                            $payload,
                            $hash,
                        );

                        continue;
                    }

                    $queued += $this->sync->queueCatalogWrite(
                        $server->id,
                        $game->id,
                        null,
                        $game->latestVersion?->id,
                        $channelId,
                        'send',
                        null,
                        $payload,
                        $hash,
                    );
                }
            }
        }

        return $queued;
    }

    private function queueCustomEntries(DiscordServer $server, ?string $onlyChannelId): int
    {
        $renderer = $this->renderer;
        $queued = 0;

        $customEntryIds = DiscordServerCustomEntry::query()
            ->where('discord_server_id', $server->id)
            ->whereNotNull('channel_id')
            ->when($onlyChannelId !== null, fn ($q) => $q->where('channel_id', $onlyChannelId))
            ->orderBy('last_announced_at')
            ->orderBy('id')
            ->pluck('id')
            ->all();

        $knownChannels = $server->channelIds();

        foreach (array_chunk($customEntryIds, 200) as $chunkIds) {
            $entriesById = DiscordServerCustomEntry::query()
                ->whereIn('id', $chunkIds)
                ->get()
                ->keyBy('id');

            foreach ($chunkIds as $entryId) {
                $entry = $entriesById->get($entryId);
                if (! $entry || ! $entry->channel_id || ! in_array($entry->channel_id, $knownChannels, true)) {
                    continue;
                }

                $payload = $renderer->renderCustomEntryPayload($server, $entry, 'new_game');
                $hash = hash('sha256', json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

                if ($entry->discord_message_id) {
                    if ($entry->discord_payload_hash === $hash) {
                        continue;
                    }

                    $queued += $this->sync->queueCatalogWrite(
                        $server->id,
                        null,
                        $entry->id,
                        null,
                        $entry->channel_id,
                        'edit',
                        $entry->discord_message_id,
                        $payload,
                        $hash,
                    );

                    continue;
                }

                $queued += $this->sync->queueCatalogWrite(
                    $server->id,
                    null,
                    $entry->id,
                    null,
                    $entry->channel_id,
                    'send',
                    null,
                    $payload,
                    $hash,
                );
            }
        }

        return $queued;
    }
}
