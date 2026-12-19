<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Game;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

class GameMergeService
{
    public function __construct(
        private readonly RatingCalculationService $ratingCalculationService,
    ) {}

    /**
     * Preview what would be transferred when merging $source into $target.
     *
     * @return array<string, mixed>
     */
    public function preview(Game $target, Game $source): array
    {
        $this->assertMergeable($target, $source);

        return [
            'target_id' => $target->id,
            'target_name' => $target->name,
            'target_platform' => $target->platform,
            'source_id' => $source->id,
            'source_name' => $source->name,
            'source_platform' => $source->platform,
            'will_transfer_itch_id' => $target->itch_id === null ? $source->itch_id : null,
            'will_transfer_steam_app_id' => $target->steam_app_id === null ? $source->steam_app_id : null,
            'will_add_urls' => array_diff_key(
                array_filter($source->getAllUrls(), fn ($u) => is_string($u) && trim($u) !== ''),
                array_filter($target->getAllUrls(), fn ($u) => is_string($u) && trim($u) !== '')
            ),
            'counts' => [
                'ratings' => DB::table('ratings')->where('game_id', $source->id)->count(),
                'user_game_progress' => DB::table('user_game_progress')->where('game_id', $source->id)->count(),
                'vn_list_entries' => DB::table('vn_list_entries')->where('game_id', $source->id)->count(),
                'user_ignored_games' => DB::table('user_ignored_games')->where('game_id', $source->id)->count(),
                'addition_requests' => DB::table('addition_requests')->where('game_id', $source->id)->count(),
                'click_stats' => DB::table('click_stats')->where('game_id', $source->id)->count(),
                'tags' => DB::table('game_tag')->where('game_id', $source->id)->count(),
                'game_jams' => DB::table('game_game_jam')->where('game_id', $source->id)->count(),
                'game_versions' => DB::table('game_versions')->where('game_id', $source->id)->count(),
            ],
        ];
    }

    /**
     * Merge $source into $target and delete $source.
     *
     * $target keeps its primary platform, metadata (name, description, screenshots, thumbnail),
     * and versions (unless it has none). $source's external store IDs, URLs, pricing, reviews/ratings,
     * user progress, list memberships, tags, game jams, click stats, and Discord links are migrated
     * to $target without violating unique constraints.
     *
     * @return array<string, int|string|null>
     */
    public function merge(Game $target, Game $source): array
    {
        $this->assertMergeable($target, $source);

        $stats = DB::transaction(function () use ($target, $source): array {
            $locked = Game::query()
                ->whereIn('id', [$target->id, $source->id])
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            /** @var Game $target */
            $target = $locked->get($target->id) ?? throw new InvalidArgumentException("Target game {$target->id} not found.");
            /** @var Game $source */
            $source = $locked->get($source->id) ?? throw new InvalidArgumentException("Source game {$source->id} not found.");

            $sourceItchId = $source->itch_id;
            $sourceSteamAppId = $source->steam_app_id;
            $sourceUrls = $source->getAllUrls();
            $sourceAdditionalLinks = is_array($source->additional_links) ? $source->additional_links : [];
            $sourcePricing = $this->extractPricingMap($source);
            $targetPricing = $this->extractPricingMap($target);

            // Release unique external IDs on $source before assigning to $target.
            $source->itch_id = null;
            $source->steam_app_id = null;
            $source->saveQuietly();

            if ($target->itch_id === null && $sourceItchId !== null) {
                $target->itch_id = $sourceItchId;
            }
            if ($target->steam_app_id === null && $sourceSteamAppId !== null) {
                $target->steam_app_id = $sourceSteamAppId;
            }

            // Merge platform URLs, preserving $target's existing entries.
            $mergedUrls = $target->getAllUrls();
            foreach ($sourceUrls as $platformKey => $url) {
                if (! is_string($url) || trim($url) === '') {
                    continue;
                }
                if (empty($mergedUrls[$platformKey])) {
                    $mergedUrls[$platformKey] = trim($url);
                }
            }
            $target->url = $mergedUrls;

            // Merge additional links (deduplicated by URL).
            if ($sourceAdditionalLinks !== []) {
                $targetLinks = is_array($target->additional_links) ? $target->additional_links : [];
                $existingUrls = [];
                foreach ($targetLinks as $link) {
                    if (is_array($link) && ! empty($link['url'])) {
                        $existingUrls[(string) $link['url']] = true;
                    }
                }
                foreach ($sourceAdditionalLinks as $link) {
                    if (is_array($link) && ! empty($link['url']) && ! isset($existingUrls[(string) $link['url']])) {
                        $targetLinks[] = $link;
                        $existingUrls[(string) $link['url']] = true;
                    }
                }
                $target->additional_links = $targetLinks;
            }

            // Merge per-platform pricing and resolve best price.
            $mergedPricing = array_merge($sourcePricing, $targetPricing);
            if ($mergedPricing !== []) {
                $target->platform_pricing = $mergedPricing;
                $target->resolveBestPricing();
            }

            $ratingsMoved = $this->mergeRatings($target->id, $source->id);
            $progressMoved = $this->mergeUniqueByColumn('user_game_progress', 'user_id', $target->id, $source->id);
            $listEntriesMoved = $this->mergeUniqueByColumn('vn_list_entries', 'vn_list_id', $target->id, $source->id);
            $ignoredMoved = $this->mergeUniqueByColumn('user_ignored_games', 'user_id', $target->id, $source->id);
            $tagsMoved = $this->mergeUniqueByColumn('game_tag', 'tag_id', $target->id, $source->id);
            $gameJamsMoved = $this->mergeUniqueByColumn('game_game_jam', 'game_jam_id', $target->id, $source->id);

            $additionRequestsMoved = DB::table('addition_requests')
                ->where('game_id', $source->id)
                ->update(['game_id' => $target->id]);

            $clickStatsMoved = DB::table('click_stats')
                ->where('game_id', $source->id)
                ->update(['game_id' => $target->id]);

            $this->mergeUniqueByColumn('game_discord_subscriptions', 'discord_server_id', $target->id, $source->id);
            $this->mergeUniqueByColumn('discord_server_games', 'discord_server_id', $target->id, $source->id);
            $this->mergeUniqueByColumn('discord_server_game_overrides', 'discord_server_id', $target->id, $source->id);

            if (Schema::hasTable('discord_server_game_votes')) {
                $this->mergeDiscordVotes($target->id, $source->id);
            }

            if (Schema::hasTable('discord_catalog_messages')) {
                $this->mergeDiscordCatalogMessages($target->id, $source->id);
            }

            $this->mergeDiscordNotificationHistory($target->id, $source->id);

            $versionsMoved = $this->mergeVersions($target->id, $source->id);

            $target->save();
            $source->delete();

            return [
                'target_id' => $target->id,
                'source_id' => $source->id,
                'ratings_moved' => $ratingsMoved,
                'user_progress_moved' => $progressMoved,
                'list_entries_moved' => $listEntriesMoved,
                'ignored_games_moved' => $ignoredMoved,
                'tags_moved' => $tagsMoved,
                'game_jams_moved' => $gameJamsMoved,
                'addition_requests_moved' => $additionRequestsMoved,
                'click_stats_moved' => $clickStatsMoved,
                'versions_moved' => $versionsMoved,
            ];
        });

        $target->refresh();
        $this->ratingCalculationService->updateGameRating($target);

        Log::info('Merged duplicate game into target', $stats);

        return $stats;
    }

    private function assertMergeable(Game $target, Game $source): void
    {
        if ($target->id === $source->id) {
            throw new InvalidArgumentException('Cannot merge a game into itself.');
        }
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function extractPricingMap(Game $game): array
    {
        $map = is_array($game->platform_pricing) ? $game->platform_pricing : [];

        if ($map === [] && $game->platform) {
            $snapshot = $game->snapshotCurrentPricing();
            if ($snapshot !== null) {
                $map[$game->platform] = $snapshot;
            }
        }

        return $map;
    }

    private function mergeRatings(int $targetId, int $sourceId): int
    {
        // Native FVN.li reviews have UNIQUE (user_id, game_id). Keep target's review if user reviewed both.
        $existingUserIds = DB::table('ratings')
            ->where('game_id', $targetId)
            ->whereNotNull('user_id')
            ->pluck('user_id');

        if ($existingUserIds->isNotEmpty()) {
            DB::table('ratings')
                ->where('game_id', $sourceId)
                ->whereIn('user_id', $existingUserIds)
                ->delete();
        }

        $moved = DB::table('ratings')
            ->where('game_id', $sourceId)
            ->update(['game_id' => $targetId]);

        // Ensure at most one visible itch.io rating per rater on the merged game.
        $duplicateRaters = DB::table('ratings')
            ->where('game_id', $targetId)
            ->where('source_platform', 'itch_io')
            ->where('is_visible', true)
            ->whereNotNull('rater_id')
            ->groupBy('rater_id')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('rater_id');

        foreach ($duplicateRaters as $raterId) {
            $keepId = DB::table('ratings')
                ->where('game_id', $targetId)
                ->where('source_platform', 'itch_io')
                ->where('rater_id', $raterId)
                ->where('is_visible', true)
                ->orderByDesc('published_at')
                ->orderByDesc('id')
                ->value('id');

            if ($keepId !== null) {
                DB::table('ratings')
                    ->where('game_id', $targetId)
                    ->where('source_platform', 'itch_io')
                    ->where('rater_id', $raterId)
                    ->where('is_visible', true)
                    ->where('id', '!=', $keepId)
                    ->update(['is_visible' => false]);
            }
        }

        return $moved;
    }

    private function mergeUniqueByColumn(string $table, string $uniqueColumn, int $targetId, int $sourceId): int
    {
        $existingValues = DB::table($table)
            ->where('game_id', $targetId)
            ->pluck($uniqueColumn);

        if ($existingValues->isNotEmpty()) {
            DB::table($table)
                ->where('game_id', $sourceId)
                ->whereIn($uniqueColumn, $existingValues)
                ->delete();
        }

        return DB::table($table)
            ->where('game_id', $sourceId)
            ->update(['game_id' => $targetId]);
    }

    private function mergeDiscordVotes(int $targetId, int $sourceId): void
    {
        $existingKeys = DB::table('discord_server_game_votes')
            ->where('game_id', $targetId)
            ->select('discord_server_id', 'discord_user_id')
            ->get()
            ->map(fn ($row) => "{$row->discord_server_id}:{$row->discord_user_id}")
            ->flip();

        if ($existingKeys->isNotEmpty()) {
            $sourceVotes = DB::table('discord_server_game_votes')
                ->where('game_id', $sourceId)
                ->select('id', 'discord_server_id', 'discord_user_id')
                ->get();

            $duplicateIds = $sourceVotes
                ->filter(fn ($row) => $existingKeys->has("{$row->discord_server_id}:{$row->discord_user_id}"))
                ->pluck('id');

            if ($duplicateIds->isNotEmpty()) {
                DB::table('discord_server_game_votes')->whereIn('id', $duplicateIds)->delete();
            }
        }

        DB::table('discord_server_game_votes')
            ->where('game_id', $sourceId)
            ->update(['game_id' => $targetId]);
    }

    private function mergeDiscordCatalogMessages(int $targetId, int $sourceId): void
    {
        $existingKeys = DB::table('discord_catalog_messages')
            ->where('game_id', $targetId)
            ->select('discord_server_id', 'discord_channel_id')
            ->get()
            ->map(fn ($row) => "{$row->discord_server_id}:{$row->discord_channel_id}")
            ->flip();

        if ($existingKeys->isNotEmpty()) {
            $sourceRows = DB::table('discord_catalog_messages')
                ->where('game_id', $sourceId)
                ->select('id', 'discord_server_id', 'discord_channel_id')
                ->get();

            $duplicateIds = $sourceRows
                ->filter(fn ($row) => $existingKeys->has("{$row->discord_server_id}:{$row->discord_channel_id}"))
                ->pluck('id');

            if ($duplicateIds->isNotEmpty()) {
                DB::table('discord_catalog_messages')->whereIn('id', $duplicateIds)->delete();
            }
        }

        DB::table('discord_catalog_messages')
            ->where('game_id', $sourceId)
            ->update(['game_id' => $targetId]);
    }

    private function mergeDiscordNotificationHistory(int $targetId, int $sourceId): void
    {
        $existingKeys = DB::table('discord_notification_history')
            ->where('game_id', $targetId)
            ->whereNotNull('game_version_id')
            ->select('discord_server_id', 'game_version_id', 'notification_type')
            ->get()
            ->map(fn ($row) => "{$row->discord_server_id}:{$row->game_version_id}:{$row->notification_type}")
            ->flip();

        if ($existingKeys->isNotEmpty()) {
            $sourceRows = DB::table('discord_notification_history')
                ->where('game_id', $sourceId)
                ->whereNotNull('game_version_id')
                ->select('id', 'discord_server_id', 'game_version_id', 'notification_type')
                ->get();

            $duplicateIds = $sourceRows
                ->filter(fn ($row) => $existingKeys->has("{$row->discord_server_id}:{$row->game_version_id}:{$row->notification_type}"))
                ->pluck('id');

            if ($duplicateIds->isNotEmpty()) {
                DB::table('discord_notification_history')->whereIn('id', $duplicateIds)->delete();
            }
        }

        DB::table('discord_notification_history')
            ->where('game_id', $sourceId)
            ->update(['game_id' => $targetId]);
    }

    private function mergeVersions(int $targetId, int $sourceId): int
    {
        $targetHasVersions = DB::table('game_versions')->where('game_id', $targetId)->exists();
        $sourceHasVersions = DB::table('game_versions')->where('game_id', $sourceId)->exists();

        if (! $sourceHasVersions) {
            return 0;
        }

        if ($targetHasVersions) {
            // Primary target already owns versions; remove source's versions (cascading version_* rows)
            // before deleting $source so the non-cascading game_versions_game_id_foreign FK is satisfied.
            DB::table('game_versions')->where('game_id', $sourceId)->delete();

            return 0;
        }

        $moved = DB::table('game_versions')
            ->where('game_id', $sourceId)
            ->update(['game_id' => $targetId]);

        $this->mergeUniqueByColumn('characters', 'character_id', $targetId, $sourceId);
        $this->mergeUniqueByColumn('language_mappings', 'game_language_key', $targetId, $sourceId);
        DB::table('android_builds')->where('game_id', $sourceId)->update(['game_id' => $targetId]);

        return $moved;
    }
}
