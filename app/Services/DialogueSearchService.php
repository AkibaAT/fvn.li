<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\DialogueLine;
use App\Models\GameVersion;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Meilisearch\Client;

class DialogueSearchService
{
    /**
     * Search for dialogue texts using Meilisearch, then fetch actual dialogue lines from PostgreSQL.
     * Returns dialogue lines with full context information (file path, line number, context, etc.)
     */
    public function search(
        string $searchTerm,
        array $filters = [],
        int $perPage = 20,
        int $page = 1
    ): LengthAwarePaginator {
        $language = $filters['language'] ?? null;
        $exactMatch = $filters['exact_match'] ?? false;
        $characterDatabaseIds = [];
        $hasCharacterFilter = $this->parseCharacterIds($filters['character_id'] ?? null) !== [];

        if ($hasCharacterFilter) {
            $characterDatabaseIds = $this->resolveCharacterDatabaseIds($filters);
            if (empty($characterDatabaseIds)) {
                return $this->emptyPaginator($perPage, $page);
            }
        }

        $client = app(Client::class);
        $index = $client->index('game_dialogue_texts');

        $filterParts = [];
        $locale = null;
        if (! empty($language)) {
            $safeLanguage = preg_replace('/[^a-zA-Z0-9]/', '', $language);
            $filterParts[] = "language = '{$safeLanguage}'";
            $locale = config("scout.meilisearch.dialogue-locales.{$safeLanguage}");
        }
        if (! empty($filters['game_id'])) {
            $filterParts[] = 'game_id = ' . (int) $filters['game_id'];
        }
        if (! empty($filters['version_id'])) {
            $filterParts[] = 'version_ids = ' . (int) $filters['version_id'];
        }
        if ($hasCharacterFilter) {
            $characterFilters = collect($characterDatabaseIds)
                ->map(fn (int $id) => 'character_ids = ' . $id)
                ->implode(' OR ');
            $filterParts[] = count($characterDatabaseIds) === 1 ? $characterFilters : '(' . $characterFilters . ')';
        }

        // If exact match is requested, wrap the search term in quotes for phrase matching
        // This ensures whole word matching rather than substring matching
        $actualSearchTerm = $exactMatch ? '"' . addslashes($searchTerm) . '"' : $searchTerm;

        // Execute search with highlighting
        $searchParams = [
            'limit' => $perPage,
            'offset' => ($page - 1) * $perPage,
            'attributesToHighlight' => ['text_content'],
            'highlightPreTag' => '<mark>',
            'highlightPostTag' => '</mark>',
        ];
        if (! empty($filterParts)) {
            $searchParams['filter'] = implode(' AND ', $filterParts);
        }
        if ($locale !== null) {
            $searchParams['locales'] = [$locale];
        }

        $results = $index->search($actualSearchTerm, $searchParams);
        $hits = $results->getHits();
        $total = $results->getEstimatedTotalHits();

        $textIds = collect($hits)->pluck('text_id')->toArray();
        $highlightedTexts = collect($hits)->mapWithKeys(function ($hit) {
            return [$hit['text_id'] => $hit['_formatted']['text_content'][$hit['language']] ?? null];
        });
        $versions = GameVersion::whereIn('id', collect($hits)->pluck('first_seen_version_id')->filter()->unique())
            ->get(['id', 'version', 'published_at'])
            ->keyBy('id');
        $firstSeenVersions = collect($hits)->mapWithKeys(function ($hit) use ($versions) {
            $version = $versions->get($hit['first_seen_version_id'] ?? null);

            return [
                $hit['text_id'] => $version ? [
                    'id' => $version->id,
                    'version' => $version->version,
                    'published_at' => $version->published_at?->toISOString(),
                ] : null,
            ];
        });

        if (empty($textIds)) {
            return $this->emptyPaginator($perPage, $page);
        }

        $query = DialogueLine::whereIn('text_id', $textIds)
            ->with(['game', 'text', 'character']);

        if (! empty($filters['game_id'])) {
            $query->where('dialogue_lines.game_id', (int) $filters['game_id']);
        }
        if (! empty($filters['version_id'])) {
            $query->forVersion((int) $filters['version_id']);
        }
        if (! empty($filters['language'])) {
            $query->where('iso_code', $filters['language']);
        }
        if ($hasCharacterFilter) {
            $query->whereIn('character_id', $characterDatabaseIds);
        }
        if (! empty($filters['context'])) {
            $query->where('context', $filters['context']);
        }
        if (! empty($filters['game_names'])) {
            $query->whereHas('game', function ($q) use ($filters) {
                $q->whereIn('name', (array) $filters['game_names']);
            });
        }
        if (! empty($filters['character_names'])) {
            $query->whereHas('character', function ($q) use ($filters) {
                $q->whereIn('name', (array) $filters['character_names']);
            });
        }

        $dialogueLines = $query
            ->orderBy('text_id')
            ->orderBy('id')
            ->limit($perPage)
            ->get();

        $requestedVersionId = ! empty($filters['version_id']) ? (int) $filters['version_id'] : null;
        $versionIdsToHydrate = $requestedVersionId !== null
            ? [$requestedVersionId]
            : $dialogueLines->flatMap(fn (DialogueLine $line) => $line->version_ids)->unique()->values()->all();

        $hydratedVersions = empty($versionIdsToHydrate)
            ? collect()
            : GameVersion::with('game')
                ->whereIn('id', $versionIdsToHydrate)
                ->orderByDesc('is_latest')
                ->orderByDesc('published_at')
                ->orderByDesc('id')
                ->get()
                ->keyBy('id');

        $versionPriority = array_flip($hydratedVersions->keys()->all());

        foreach ($dialogueLines as $line) {
            $resolvedVersion = null;
            if ($requestedVersionId !== null) {
                $resolvedVersion = $hydratedVersions->get($requestedVersionId);
            } else {
                $bestPriority = PHP_INT_MAX;
                foreach ($line->version_ids as $candidateId) {
                    $priority = $versionPriority[$candidateId] ?? PHP_INT_MAX;
                    if ($priority < $bestPriority) {
                        $bestPriority = $priority;
                        $resolvedVersion = $hydratedVersions->get($candidateId);
                    }
                }
            }

            if ($resolvedVersion) {
                $line->setRelation('gameVersion', $resolvedVersion);
                $line->setAttribute('game_version_id', $resolvedVersion->id);
            } else {
                $line->setRelation('gameVersion', null);
                $line->setAttribute('game_version_id', null);
            }
        }

        $linesByTextId = $dialogueLines->groupBy('text_id');

        // Attach highlighted text from Meilisearch to each line
        $items = collect($textIds)->flatMap(function ($textId) use ($linesByTextId, $highlightedTexts, $firstSeenVersions) {
            $lines = $linesByTextId->get($textId, collect());
            $highlightedText = $highlightedTexts->get($textId);
            $firstSeenVersion = $firstSeenVersions->get($textId);

            return $lines->map(function ($line) use ($highlightedText, $firstSeenVersion) {
                $line->highlighted_text = $highlightedText;
                $line->first_seen_version = $firstSeenVersion;

                return $line;
            });
        });

        return new LengthAwarePaginator(
            $items,
            $total,
            $perPage,
            $page,
            [
                'path' => request()->url(),
                'pageName' => 'page',
            ]
        );
    }

    /**
     * Get the most duplicated dialogue lines.
     *
     * @param  array  $filters  Filters to apply (game_id, version_id, language, etc.)
     * @param  int  $limit  Maximum number of duplicates to return
     * @return Collection Collection of duplicate lines with count and examples
     */
    public function getTopDuplicates(array $filters = [], int $limit = 10): Collection
    {
        $language = $filters['language'] ?? 'eng';
        $minLength = $filters['min_length'] ?? 10; // Minimum text length to consider
        $minCount = $filters['min_count'] ?? 3;    // Minimum duplication count

        $countExpr = ! empty($filters['version_id'])
            ? 'COUNT(dialogue_lines.id)'
            : 'SUM(cardinality(dialogue_lines.version_ids))';

        // Base query to get the most duplicated texts
        $query = DB::table('unique_dialogue_texts')
            ->join('dialogue_lines', 'unique_dialogue_texts.id', '=', 'dialogue_lines.text_id')
            ->select([
                'unique_dialogue_texts.id as text_id',
                'unique_dialogue_texts.text_content',
                DB::raw("{$countExpr} as usage_count"),
            ])
            ->whereRaw('LENGTH(unique_dialogue_texts.text_content) >= ?', [$minLength])
            ->groupBy('unique_dialogue_texts.id', 'unique_dialogue_texts.text_content')
            ->having(DB::raw($countExpr), '>=', $minCount)
            ->orderBy('usage_count', 'desc');

        if (! empty($filters['game_id'])) {
            $query->where('dialogue_lines.game_id', '=', (int) $filters['game_id']);
        }

        if (! empty($filters['version_id'])) {
            $query->whereRaw('dialogue_lines.version_ids @> ARRAY[?::integer]', [(int) $filters['version_id']]);
        }

        if (! empty($filters['character_id'])) {
            $characterIds = $this->parseCharacterIds($filters['character_id']);
            $query->join('characters', 'dialogue_lines.character_id', '=', 'characters.id')
                ->whereIn('characters.character_id', $characterIds);
        }

        $query->where('dialogue_lines.iso_code', '=', $language);

        $topDuplicates = $query->limit($limit)->get();

        // For each duplicate, get examples of its usage
        foreach ($topDuplicates as $duplicate) {
            $examples = DB::table('dialogue_lines')
                ->join('games', 'dialogue_lines.game_id', '=', 'games.id')
                ->leftJoin('characters', 'dialogue_lines.character_id', '=', 'characters.id')
                ->select([
                    'games.name as game_name',
                    DB::raw('(SELECT gv.version FROM game_versions gv WHERE gv.id = ANY(dialogue_lines.version_ids) ORDER BY gv.is_latest DESC, gv.published_at DESC NULLS LAST, gv.id DESC LIMIT 1) as version'),
                    'characters.character_id',
                    'characters.display_names',
                    'dialogue_lines.iso_code',
                    'dialogue_lines.context',
                    'dialogue_lines.file_path',
                    'dialogue_lines.line_number',
                ])
                ->where('dialogue_lines.text_id', '=', $duplicate->text_id)
                ->where('dialogue_lines.iso_code', '=', $language)
                ->limit(5)
                ->get();

            foreach ($examples as $example) {
                if ($example->character_id && $example->display_names) {
                    $displayNames = json_decode($example->display_names, true);
                    $example->character_display_name = $displayNames[$language]
                        ?? $displayNames['eng']
                        ?? $example->character_id;
                } else {
                    $example->character_display_name = $example->character_id;
                }

                // Clean up display_names as we no longer need the raw JSON
                unset($example->display_names);
            }

            $duplicate->examples = $examples;
        }

        return collect($topDuplicates);
    }

    /**
     * Get dialogue statistics for a game version.
     *
     * @param  GameVersion  $version  The game version
     * @return array Stats including unique text count, total lines, etc.
     */
    public function getVersionStatistics(GameVersion $version): array
    {
        // Cache version statistics for 1 hour since game versions rarely change
        return Cache::remember(GameStatsService::cacheKey($version->game_id, "dialogue.version_stats.{$version->id}"), 3600, function () use ($version) {
            $totalLines = $version->dialogueLines()->count();

            $totalWords = DB::table('version_character_stats')
                ->where('game_version_id', $version->id)
                ->sum('words');

            // Count unique characters (excluding narrator and menu_choice)
            $uniqueCharacters = DB::table('dialogue_lines as dl')
                ->join('characters as c', 'c.id', '=', 'dl.character_id')
                ->where('dl.game_id', $version->game_id)
                ->whereRaw('dl.version_ids @> ARRAY[?::integer]', [$version->id])
                ->whereNotIn('c.character_id', ['narrator', 'menu_choice'])
                ->distinct('c.id')
                ->count('c.id');

            $avgWordsPerLine = $totalLines > 0 ? round($totalWords / $totalLines, 1) : 0;

            // Language breakdown
            $languageStats = DB::table('dialogue_lines')
                ->where('game_id', $version->game_id)
                ->whereRaw('version_ids @> ARRAY[?::integer]', [$version->id])
                ->select([
                    'iso_code',
                    DB::raw('COUNT(*) as line_count'),
                ])
                ->groupBy('iso_code')
                ->orderBy('line_count', 'desc')
                ->get();

            return [
                'total_lines' => $totalLines,
                'total_words' => (int) $totalWords,
                'unique_characters' => $uniqueCharacters,
                'avg_words_per_line' => $avgWordsPerLine,
                'languages' => $languageStats,
            ];
        });
    }

    /**
     * Get global dialogue statistics across all games.
     *
     * @return array Stats including total unique texts, total lines, etc.
     */
    public function getGlobalStatistics(): array
    {
        $totalLines = (int) (DB::table('dialogue_lines')
            ->selectRaw('COALESCE(SUM(cardinality(version_ids)), 0) as total')
            ->value('total') ?? 0);
        $uniqueTextsCount = DB::table('unique_dialogue_texts')->count();

        $totalTextSize = DB::table('unique_dialogue_texts')
            ->sum(DB::raw('LENGTH(text_content)'));

        // Estimate space saved
        $duplicationRatio = $totalLines > 0 && $uniqueTextsCount > 0
            ? ($totalLines / $uniqueTextsCount)
            : 0;

        $spaceEfficiency = $duplicationRatio > 1
            ? (1 - (1 / $duplicationRatio)) * 100
            : 0;

        $estimatedRawSize = $totalTextSize;
        $estimatedSavedSize = $spaceEfficiency > 0
            ? ($totalTextSize * ($duplicationRatio - 1) / $duplicationRatio)
            : 0;

        $gameStats = $this->getGameDuplicationStats(10);

        return [
            'total_lines' => $totalLines,
            'unique_texts' => $uniqueTextsCount,
            'total_games_with_dialogue' => DB::table('dialogue_lines')
                ->distinct('game_id')
                ->count('game_id'),
            'duplication_ratio' => $duplicationRatio,
            'space_efficiency' => $spaceEfficiency,
            'estimated_raw_size_mb' => round($estimatedRawSize / (1024 * 1024), 2),
            'estimated_saved_mb' => round($estimatedSavedSize / (1024 * 1024), 2),
            'most_duplicated_games' => $gameStats,
        ];
    }

    /**
     * Get a list of games with their duplication statistics.
     *
     * @param  int  $limit  Maximum number of games to return
     * @return Collection Collection of game stats
     */
    public function getGameDuplicationStats(int $limit = 20): Collection
    {
        return DB::table('dialogue_lines as dl')
            ->join('games as g', 'dl.game_id', '=', 'g.id')
            ->select([
                'g.id',
                'g.name',
                DB::raw('SUM(cardinality(dl.version_ids))::bigint as total_lines'),
                DB::raw('COUNT(DISTINCT dl.text_id) as unique_texts'),
                DB::raw('SUM(cardinality(dl.version_ids)) / COUNT(DISTINCT dl.text_id) as duplication_ratio'),
            ])
            ->groupBy('g.id', 'g.name')
            ->having(DB::raw('SUM(cardinality(dl.version_ids))'), '>', 100) // Only consider games with significant dialogue
            ->orderBy('duplication_ratio', 'desc')
            ->limit($limit)
            ->get();
    }

    private function resolveCharacterDatabaseIds(array $filters): array
    {
        $characterIds = $this->parseCharacterIds($filters['character_id'] ?? null);
        if (empty($characterIds)) {
            return [];
        }

        $numericIds = array_values(array_filter($characterIds, fn (string $characterId) => is_numeric($characterId)));
        $characterKeys = array_values(array_filter($characterIds, fn (string $characterId) => ! is_numeric($characterId)));
        $databaseIds = array_map('intval', $numericIds);

        if (empty($characterKeys)) {
            return $databaseIds;
        }

        $query = DB::table('characters')->whereIn('character_id', $characterKeys);
        if (! empty($filters['game_id'])) {
            $query->where('game_id', '=', $filters['game_id']);
        }

        $resolvedIds = $query->pluck('id')->map(fn ($id) => (int) $id)->all();

        return array_values(array_unique([...$databaseIds, ...$resolvedIds]));
    }

    private function emptyPaginator(int $perPage, int $page): LengthAwarePaginator
    {
        return new LengthAwarePaginator(
            [],
            0,
            $perPage,
            $page,
            [
                'path' => request()->url(),
                'pageName' => 'page',
            ]
        );
    }

    private function parseCharacterIds(mixed $characterId): array
    {
        if ($characterId === null || $characterId === '') {
            return [];
        }

        if (is_array($characterId)) {
            return array_values(array_filter(array_map('strval', $characterId), fn (string $id) => $id !== ''));
        }

        return array_values(array_filter(array_map('trim', explode(',', (string) $characterId)), fn (string $id) => $id !== ''));
    }
}
