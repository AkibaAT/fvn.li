<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ResolvesDiscordServer;
use App\Http\Controllers\Controller;
use App\Jobs\RebuildDiscordCatalogJob;
use App\Models\DiscordServerCustomEntry;
use App\Models\Game;
use App\Services\Discord\DiscordCatalogSearchPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DiscordBotCatalogController extends Controller
{
    use ResolvesDiscordServer;

    public function __construct(private readonly DiscordCatalogSearchPresenter $presenter) {}

    public function getServerConfig(string $discordServerId): JsonResponse
    {
        $server = $this->resolveServer($discordServerId);
        $config = $server->config;

        return response()->json([
            'server_id' => $server->id,
            'discord_server_id' => $server->discord_server_id,
            'name' => $server->discord_server_name,
            'is_active' => $server->is_active,
            'config' => $config ? [
                'subscription_mode' => $config->subscription_mode,
                'notification_channel_id' => $config->notification_channel_id,
                'approval_channel_id' => $config->approval_channel_id,
                'is_update_approval_required' => (bool) $config->is_update_approval_required,
                'is_stats_wait_required' => (bool) $config->is_stats_wait_required,
                'is_no_text_update_auto_dismissed' => (bool) $config->is_no_text_update_auto_dismissed,
                'update_cooldown_days' => (int) $config->update_cooldown_days,
                'is_update_crosspost_enabled' => (bool) $config->is_update_crosspost_enabled,
                'has_catalog_buttons' => (bool) $config->has_catalog_buttons,
                'edit_request_channel_id' => $config->edit_request_channel_id,
                'add_request_channel_id' => $config->add_request_channel_id,
                'moderator_role_id' => $config->moderator_role_id,
            ] : null,
            'available_channels' => $server->available_channels ?? [],
        ]);
    }

    public function search(string $discordServerId, Request $request): JsonResponse
    {
        $server = $this->resolveServer($discordServerId);
        $validated = $request->validate([
            'query' => 'required|string|min:1|max:200',
            'limit' => 'sometimes|integer|min:1|max:25',
        ]);

        $term = trim($validated['query']);
        $termLower = mb_strtolower($term);
        $limit = (int) ($validated['limit'] ?? 15);
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term) . '%';

        $abbrMatchedGameIds = DB::table('discord_server_games')
            ->where('discord_server_id', $server->id)
            ->whereRaw(
                "EXISTS (SELECT 1 FROM jsonb_array_elements_text(COALESCE(abbreviations, '[]'::jsonb)) AS a WHERE a ILIKE ?)",
                [$like],
            )
            ->pluck('game_id')
            ->all();

        $ignoredGameIds = $server->gameOverrides()->where('is_ignored', true)->pluck('game_id')->all();

        $games = Game::query()
            ->with(['latestVersion', 'tags', 'sourceLanguage'])
            ->where(function ($query) use ($server): void {
                $query->where('is_visible', true)
                    ->orWhere(function ($botOnlyQuery) use ($server): void {
                        $botOnlyQuery->botOnlyContent()
                            ->whereIn('id', DB::table('discord_server_games')->where('discord_server_id', $server->id)->select('game_id'));
                    });
            })
            ->when($ignoredGameIds !== [], fn ($q) => $q->whereNotIn('id', $ignoredGameIds))
            ->where(function ($query) use ($like, $abbrMatchedGameIds): void {
                $query->where('name', 'ilike', $like)
                    ->orWhere('custom_name', 'ilike', $like)
                    ->orWhere('slug', 'ilike', $like);
                if ($abbrMatchedGameIds !== []) {
                    $query->orWhereIn('id', $abbrMatchedGameIds);
                }
            })
            ->limit($limit * 2)
            ->get();

        $customEntries = DiscordServerCustomEntry::query()
            ->where('discord_server_id', $server->id)
            ->where(function ($query) use ($like): void {
                $query->where('name', 'ilike', $like)
                    ->orWhere('slug', 'ilike', $like)
                    ->orWhereRaw(
                        "EXISTS (SELECT 1 FROM jsonb_array_elements_text(COALESCE(abbreviations, '[]'::jsonb)) AS a WHERE a ILIKE ?)",
                        [$like],
                    );
            })
            ->limit($limit)
            ->get();

        $results = [];
        foreach ($games as $game) {
            $item = $this->presenter->formatGame($server, $game);
            $item['_rank'] = $this->computeSearchRank($termLower, $game->effective_name ?? $game->name, $game->slug, $item['abbreviations']);
            $results[] = $item;
        }

        foreach ($customEntries as $entry) {
            $item = $this->presenter->formatCustomEntry($server, $entry);
            $item['_rank'] = $this->computeSearchRank($termLower, $entry->name, $entry->slug, $item['abbreviations']);
            $results[] = $item;
        }

        usort($results, fn (array $a, array $b): int => [$a['_rank'], mb_strtolower($a['name'])] <=> [$b['_rank'], mb_strtolower($b['name'])]);
        $results = array_slice($results, 0, $limit);
        foreach ($results as &$item) {
            unset($item['_rank']);
        }

        return response()->json([
            'matches' => count($results),
            'search_url' => rtrim((string) config('app.url'), '/') . '/games?search=' . urlencode($term),
            'results' => $results,
        ]);
    }

    public function random(string $discordServerId, Request $request): JsonResponse
    {
        $server = $this->resolveServer($discordServerId);
        $validated = $request->validate([
            'channel_id' => 'nullable|string|max:64',
            'category' => 'nullable|string|in:all,wip,finished,undetermined,adjacent,other',
        ]);

        $channelId = $validated['channel_id'] ?? null;
        $category = $validated['category'] ?? 'all';

        $ignoredGameIds = $server->gameOverrides()->where('is_ignored', true)->pluck('game_id')->all();

        $aiServerGameIds = DB::table('discord_server_games')
            ->where('discord_server_id', $server->id)
            ->whereRaw("EXISTS (SELECT 1 FROM jsonb_array_elements_text(COALESCE(discord_tags, '[]'::jsonb)) AS t WHERE LOWER(t) = 'ai')")
            ->pluck('game_id')
            ->all();

        $excludedGameIds = array_values(array_unique(array_merge($ignoredGameIds, $aiServerGameIds)));

        $gameQuery = Game::query()
            ->where(function ($query) use ($server): void {
                $query->where('is_visible', true)
                    ->orWhere(function ($botOnlyQuery) use ($server): void {
                        $botOnlyQuery->botOnlyContent()
                            ->whereIn('id', DB::table('discord_server_games')->where('discord_server_id', $server->id)->select('game_id'));
                    });
            })
            ->when($excludedGameIds !== [], fn ($q) => $q->whereNotIn('id', $excludedGameIds))
            ->whereDoesntHave('tags', fn ($q) => $q->whereRaw("LOWER(name) IN ('ai', 'ai generated', 'ai-generated')"));

        if ($channelId) {
            $gameQuery->whereIn(
                'id',
                DB::table('discord_catalog_messages')
                    ->where('discord_server_id', $server->id)
                    ->where('discord_channel_id', $channelId)
                    ->select('game_id'),
            );
        } elseif ($category !== 'all') {
            $this->applyCategoryFilter($gameQuery, $category);
        }

        $customQuery = DiscordServerCustomEntry::query()
            ->where('discord_server_id', $server->id)
            ->whereRaw("NOT EXISTS (SELECT 1 FROM jsonb_array_elements_text(COALESCE(discord_tags, '[]'::jsonb)) AS t WHERE LOWER(t) = 'ai')");

        if ($channelId) {
            $customQuery->where('channel_id', $channelId);
        } elseif ($category !== 'all') {
            $this->applyCategoryFilter($customQuery, $category);
        }

        $gameCount = $gameQuery->count();
        $customCount = $customQuery->count();
        $total = $gameCount + $customCount;

        if ($total === 0) {
            return response()->json(['found' => false, 'message' => 'No matching visual novels found'], 404);
        }

        $pick = random_int(1, $total);
        if ($pick <= $gameCount) {
            $game = $gameQuery->with(['latestVersion', 'tags', 'sourceLanguage'])->inRandomOrder()->first();
            if (! $game) {
                return response()->json(['found' => false, 'message' => 'No matching visual novels found'], 404);
            }

            return response()->json([
                'found' => true,
                'result' => $this->presenter->formatGame($server, $game),
            ]);
        }

        $entry = $customQuery->inRandomOrder()->first();
        if (! $entry) {
            return response()->json(['found' => false, 'message' => 'No matching visual novels found'], 404);
        }

        return response()->json([
            'found' => true,
            'result' => $this->presenter->formatCustomEntry($server, $entry),
        ]);
    }

    public function rebuildCatalog(
        string $discordServerId,
        Request $request,
    ): JsonResponse {
        $server = $this->resolveServer($discordServerId);

        $validated = $request->validate([
            'channel_id' => $server->channelValidationRules(),
        ]);

        RebuildDiscordCatalogJob::dispatch($server->id, $validated['channel_id'] ?? null);

        return response()->json([
            'message' => 'Catalog rebuild queued in the background',
            'queued' => true,
        ], 202);
    }

    /**
     * @param  list<string>  $abbreviations
     */
    private function computeSearchRank(string $termLower, string $name, string $slug, array $abbreviations): int
    {
        $nameLower = mb_strtolower($name);
        $slugLower = mb_strtolower($slug);
        if ($nameLower === $termLower || $slugLower === $termLower) {
            return 0;
        }
        foreach ($abbreviations as $abbr) {
            if (mb_strtolower($abbr) === $termLower) {
                return 0;
            }
        }
        if (str_starts_with($nameLower, $termLower) || str_starts_with($slugLower, $termLower)) {
            return 1;
        }
        foreach ($abbreviations as $abbr) {
            if (str_starts_with(mb_strtolower($abbr), $termLower)) {
                return 1;
            }
        }

        return 2;
    }

    private function applyCategoryFilter($query, string $category): void
    {
        match ($category) {
            'adjacent' => $query->where('content_type', 'adjacent'),
            'other' => $query->where('content_type', 'other'),
            'wip' => $query->where('content_type', 'visual_novel')
                ->whereRaw("LOWER(COALESCE(status, '')) IN ('in development', 'ongoing')"),
            'finished' => $query->where('content_type', 'visual_novel')
                ->whereRaw("LOWER(COALESCE(status, '')) IN ('completed', 'finished', 'released')"),
            'undetermined' => $query->where('content_type', 'visual_novel')
                ->whereRaw("LOWER(COALESCE(status, '')) NOT IN ('in development', 'ongoing', 'completed', 'finished', 'released')"),
            default => null,
        };
    }
}
