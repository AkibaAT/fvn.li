<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ResolvesDiscordServer;
use App\Http\Controllers\Controller;
use App\Models\DiscordServerCustomEntry;
use App\Models\DiscordServerGameVote;
use App\Models\Game;
use App\Services\Discord\DiscordCatalogVoteService;
use App\Services\Discord\DiscordEmbedRendererService;
use App\Services\Discord\DiscordRoutingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DiscordBotVoteController extends Controller
{
    use ResolvesDiscordServer;

    public function __construct(private readonly DiscordCatalogVoteService $votes) {}

    public function vote(string $discordServerId, string $targetType, int $targetId, Request $request): JsonResponse
    {
        $server = $this->resolveServer($discordServerId);
        if (! in_array($targetType, ['game', 'custom'], true)) {
            return response()->json(['error' => 'Invalid target type'], 422);
        }

        $validated = $request->validate([
            'discord_user_id' => ['required', 'string', 'regex:/^\d{1,20}$/'],
            'rating' => 'required|in:like,dislike,clear',
            'channel_id' => 'nullable|string|max:64',
        ]);

        $userId = $validated['discord_user_id'];
        $rating = $validated['rating'];
        $renderer = app(DiscordEmbedRendererService::class);

        if ($targetType === 'game') {
            $game = Game::with(['tags', 'sourceLanguage', 'latestVersion'])->findOrFail($targetId);
            $this->votes->record($server->id, $game->id, null, $userId, $rating);

            $override = $server->gameOverrides()->where('game_id', $game->id)->first();
            $routing = app(DiscordRoutingService::class)->evaluateRoutes($server, $game, 'new_game', $game->latestVersion);
            $channelId = $validated['channel_id'] ?? null;
            $template = ($channelId && isset($routing->targetChannels[$channelId]))
                ? ($routing->targetChannels[$channelId]['embed_override'] ?? $override?->new_game_embed)
                : $override?->new_game_embed;

            $payload = $renderer->renderPayload($server, $game, 'new_game', $game->latestVersion, $template);
            $hash = hash('sha256', json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            DB::table('discord_catalog_messages')
                ->where('discord_server_id', $server->id)
                ->where('game_id', $game->id)
                ->when($channelId !== null, fn ($q) => $q->where('discord_channel_id', $channelId))
                ->update(['discord_payload_hash' => $hash, 'updated_at' => now()]);

            [$likes, $dislikes] = $this->votes->counts($server->id, $game->id, null);

            return response()->json([
                'likes' => $likes,
                'dislikes' => $dislikes,
                'user_vote' => $rating,
                'payload' => $payload,
            ]);
        }

        $entry = DiscordServerCustomEntry::query()
            ->where('discord_server_id', $server->id)
            ->findOrFail($targetId);

        $this->votes->record($server->id, null, $entry->id, $userId, $rating);

        $payload = $renderer->renderCustomEntryPayload($server, $entry, 'new_game');
        $hash = hash('sha256', json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $entry->update(['discord_payload_hash' => $hash]);

        [$likes, $dislikes] = $this->votes->counts($server->id, null, $entry->id);

        return response()->json([
            'likes' => $likes,
            'dislikes' => $dislikes,
            'user_vote' => $rating,
            'payload' => $payload,
        ]);
    }

    public function userVotes(string $discordServerId, string $discordUserId): JsonResponse
    {
        $server = $this->resolveServer($discordServerId);

        if (preg_match('/^\d{1,20}$/', $discordUserId) !== 1) {
            return response()->json(['error' => 'Invalid Discord user ID'], 422);
        }

        $votes = DiscordServerGameVote::query()
            ->where('discord_server_id', $server->id)
            ->where('discord_user_id', $discordUserId)
            ->with(['game:id,name,custom_name,has_custom_page,slug,url,platform', 'customEntry'])
            ->get();

        $gameIds = $votes->pluck('game_id')->filter()->unique()->values()->all();
        $catalogMessages = $gameIds !== []
            ? DB::table('discord_catalog_messages')
                ->where('discord_server_id', $server->id)
                ->whereIn('game_id', $gameIds)
                ->whereNotNull('discord_message_id')
                ->get()
                ->keyBy('game_id')
            : collect();

        $likes = [];
        $dislikes = [];

        foreach ($votes as $vote) {
            if ($vote->game) {
                $cat = $catalogMessages->get($vote->game->id);
                $item = [
                    'target_type' => 'game',
                    'id' => $vote->game->id,
                    'name' => $vote->game->effective_name ?? $vote->game->name,
                    'url' => $vote->game->getPrimaryUrl() ?? route('games.show', $vote->game->slug),
                    'catalog_message_url' => $cat
                        ? "https://discord.com/channels/{$server->discord_server_id}/{$cat->discord_channel_id}/{$cat->discord_message_id}"
                        : null,
                ];
            } elseif ($vote->customEntry) {
                $entry = $vote->customEntry;
                $item = [
                    'target_type' => 'custom',
                    'id' => $entry->id,
                    'name' => $entry->name,
                    'url' => $entry->url,
                    'catalog_message_url' => ($entry->channel_id && $entry->discord_message_id)
                        ? "https://discord.com/channels/{$server->discord_server_id}/{$entry->channel_id}/{$entry->discord_message_id}"
                        : null,
                ];
            } else {
                continue;
            }

            if ($vote->vote === DiscordServerGameVote::LIKE) {
                $likes[] = $item;
            } else {
                $dislikes[] = $item;
            }
        }

        usort($likes, fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));
        usort($dislikes, fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        return response()->json([
            'likes' => $likes,
            'dislikes' => $dislikes,
        ]);
    }
}
