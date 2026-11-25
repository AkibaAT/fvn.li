<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DiscordServer;
use App\Models\DiscordServerTag;
use App\Models\Game;
use App\Models\GameDiscordSubscription;
use App\Services\Discord\DiscordCatalogMessageSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DiscordSubscriptionController extends Controller
{
    public function __construct(
        private readonly DiscordCatalogMessageSyncService $catalogMessageSync,
    ) {}

    /**
     * Subscribe a server to a game.
     */
    public function subscribeGame(DiscordServer $server, Request $request): JsonResponse
    {
        $this->authorize('update', $server);

        $validated = $request->validate([
            'game_id' => 'required|exists:games,id',
        ]);

        $game = Game::findOrFail($validated['game_id']);

        $existing = GameDiscordSubscription::where([
            'game_id' => $game->id,
            'discord_server_id' => $server->id,
        ])->first();

        if ($existing) {
            // Enable again if inactive
            if (! $existing->is_active) {
                $existing->update(['is_active' => true]);
            }

            return response()->json([
                'message' => 'Already subscribed to this game',
                'subscription' => $existing,
            ]);
        }

        $subscription = GameDiscordSubscription::create([
            'game_id' => $game->id,
            'discord_server_id' => $server->id,
            'is_active' => true,
        ]);

        return response()->json([
            'message' => 'Subscribed successfully',
            'subscription' => $subscription,
        ], 201);
    }

    /**
     * Unsubscribe a server from a game.
     */
    public function unsubscribeGame(DiscordServer $server, Game $game, Request $request): JsonResponse
    {
        $this->authorize('update', $server);

        $subscription = GameDiscordSubscription::where([
            'game_id' => $game->id,
            'discord_server_id' => $server->id,
        ])->firstOrFail();

        $subscription->delete();

        return response()->json([
            'message' => 'Unsubscribed successfully',
        ]);
    }

    public function listSubscriptions(DiscordServer $server, Request $request): JsonResponse
    {
        $this->authorize('view', $server);

        $subscriptions = $server->gameSubscriptions()
            ->with('game')
            ->paginate(50);

        return response()->json($subscriptions);
    }

    /**
     * Subscribe a server to a tag.
     */
    public function subscribeTag(DiscordServer $server, Request $request): JsonResponse
    {
        $this->authorize('update', $server);

        $validated = $request->validate([
            'tag_name' => 'required|string|max:255',
        ]);

        $tag = DiscordServerTag::firstOrCreate([
            'discord_server_id' => $server->id,
            'tag_name' => $validated['tag_name'],
        ]);

        $tag->update(['is_subscribed' => true]);

        return response()->json([
            'message' => 'Tag subscription created',
            'tag' => $tag,
        ], 201);
    }

    /**
     * Unsubscribe a server from a tag.
     */
    public function unsubscribeTag(DiscordServer $server, string $tagName, Request $request): JsonResponse
    {
        $this->authorize('update', $server);

        $tag = DiscordServerTag::where([
            'discord_server_id' => $server->id,
            'tag_name' => $tagName,
        ])->firstOrFail();

        $tag->delete();

        return response()->json([
            'message' => 'Tag unsubscribed',
        ]);
    }

    public function listTags(DiscordServer $server, Request $request): JsonResponse
    {
        $this->authorize('view', $server);

        $tags = $server->tagSubscriptions()->get();

        return response()->json([
            'tags' => $tags,
            'count' => $tags->count(),
        ]);
    }

    /**
     * Bulk subscribe to games.
     */
    public function bulkSubscribe(DiscordServer $server, Request $request): JsonResponse
    {
        $this->authorize('update', $server);

        $validated = $request->validate([
            'game_ids' => 'required|array',
            'game_ids.*' => 'exists:games,id',
        ]);

        $created = 0;
        $skipped = 0;

        foreach ($validated['game_ids'] as $gameId) {
            $existing = GameDiscordSubscription::where([
                'game_id' => $gameId,
                'discord_server_id' => $server->id,
            ])->first();

            if ($existing) {
                $skipped++;

                continue;
            }

            GameDiscordSubscription::create([
                'game_id' => $gameId,
                'discord_server_id' => $server->id,
                'is_active' => true,
            ]);

            $created++;
        }

        return response()->json([
            'message' => 'Bulk subscription completed',
            'created' => $created,
            'skipped' => $skipped,
        ]);
    }

    public function getGameMetadata(DiscordServer $server, Game $game): JsonResponse
    {
        $this->authorize('view', $server);

        $subscription = GameDiscordSubscription::where([
            'game_id' => $game->id,
            'discord_server_id' => $server->id,
        ])->firstOrFail();
        $metadata = $this->getOrCreateServerGameMetadata($server, $game);

        return response()->json([
            'id' => $game->id,
            'name' => $game->name,
            'url' => $game->getPrimaryUrl(),
            'platform' => $game->platform,
            'content_type' => $game->content_type,
            'subscription_id' => $subscription->id,
            'discord_channel_id' => $metadata->discord_channel_id,
            'discord_message_id' => $metadata->discord_message_id,
            'abbreviations' => $this->decodeJsonArray($metadata->abbreviations),
            'discord_tags' => $this->decodeJsonArray($metadata->discord_tags),
            'discord_updated_at' => $metadata->discord_updated_at,
        ]);
    }

    public function updateGameMetadata(DiscordServer $server, Game $game, Request $request): JsonResponse
    {
        $this->authorize('update', $server);

        GameDiscordSubscription::where([
            'game_id' => $game->id,
            'discord_server_id' => $server->id,
        ])->firstOrFail();

        $validated = $request->validate([
            'discord_channel_id' => $server->channelValidationRules(),
            'discord_message_id' => 'nullable|string',
            'abbreviations' => 'nullable|array',
            'discord_tags' => 'nullable|array',
            'content_type' => 'nullable|in:visual_novel,adjacent,other',
        ]);

        $updates = array_filter($validated, fn ($value) => $value !== null);

        if (! empty($updates)) {
            // If content_type is being updated, update it on the game model too
            if (isset($updates['content_type'])) {
                $game->update(['content_type' => $updates['content_type']]);
                unset($updates['content_type']);
            }

            if (! empty($updates)) {
                $metadataUpdates = [];
                foreach ($updates as $key => $value) {
                    $metadataUpdates[$key] = is_array($value) ? json_encode(array_values($value)) : $value;
                }
                $metadataUpdates['discord_updated_at'] = now();
                $metadataUpdates['updated_at'] = now();

                DB::table('discord_server_games')->upsert(
                    [
                        $metadataUpdates + [
                            'discord_server_id' => $server->id,
                            'game_id' => $game->id,
                            'created_at' => now(),
                        ],
                    ],
                    ['discord_server_id', 'game_id'],
                    array_keys($metadataUpdates)
                );
                if (isset($updates['discord_channel_id']) || isset($updates['discord_message_id'])) {
                    $metadata = $this->getOrCreateServerGameMetadata($server, $game);
                    if ($metadata->discord_channel_id) {
                        $this->catalogMessageSync->trackMessage(
                            $server->id, $game->id, $metadata->discord_channel_id, $metadata->discord_message_id,
                        );
                    }
                }
            }
        }

        return response()->json([
            'message' => 'Game metadata updated successfully',
            'metadata' => $this->getGameMetadata($server, $game)->getData(true),
        ]);
    }

    private function getOrCreateServerGameMetadata(DiscordServer $server, Game $game): object
    {
        DB::table('discord_server_games')->insertOrIgnore([
            'discord_server_id' => $server->id,
            'game_id' => $game->id,
            'updated_at' => now(),
            'created_at' => now(),
        ]);

        return DB::table('discord_server_games')
            ->where('discord_server_id', $server->id)
            ->where('game_id', $game->id)
            ->first();
    }

    private function decodeJsonArray(mixed $value): array
    {
        if (is_array($value)) {
            return array_values($value);
        }

        if (is_string($value)) {
            $decoded = json_decode($value, true);

            return is_array($decoded) ? array_values($decoded) : [];
        }

        return [];
    }
}
