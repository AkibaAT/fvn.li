<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;
use Laravel\Scout\Searchable;
use Meilisearch\Client;
use Meilisearch\Contracts\DocumentsQuery;
use Meilisearch\Exceptions\ApiException;
use Throwable;

/**
 * GameDialogueText represents unique dialogue texts aggregated per game.
 * This is a virtual model (no database table) used solely for Meilisearch indexing.
 * Each record represents one unique text in the current indexed version of one game,
 * with metadata about where the text first appeared historically.
 */
class GameDialogueText extends Model
{
    use Searchable;

    /**
     * This model doesn't use a database table - it's a view model for indexing.
     */
    public $table = null;

    /**
     * Disable timestamps since this is a virtual model.
     */
    public $timestamps = false;

    /**
     * Composite string IDs ("{text_id}_{game_id}_{language}") must not be cast to int.
     */
    public $incrementing = false;

    /**
     * @return Collection<int, int>
     */
    public static function indexableGameIds(): Collection
    {
        return DB::table('dialogue_lines as dl')
            ->join('games as g', 'g.id', '=', 'dl.game_id')
            ->where('g.is_visible', true)
            ->whereRaw("COALESCE(g.content_type, 'visual_novel') = 'visual_novel'")
            ->distinct()
            ->pluck('dl.game_id')
            ->map(static fn (mixed $gameId): int => (int) $gameId)
            ->values();
    }

    public static function makeAllSearchableUsing($query)
    {
        return static::indexableGameIds()
            ->map(fn (int $gameId) => static::getForGame($gameId))
            ->flatten();
    }

    public static function getAllGameDialogueTexts(): Collection
    {
        // Query to aggregate dialogue texts from each visible public game's current dialogue version,
        // excluding private-use/unavailable languages and untranslated source-language fallbacks.
        $results = DB::select("
            WITH current_versions AS (
                SELECT DISTINCT ON (gv.game_id)
                    gv.id,
                    gv.game_id
                FROM game_versions gv
                INNER JOIN games g ON g.id = gv.game_id
                WHERE g.is_visible = true
                  AND COALESCE(g.content_type, 'visual_novel') = 'visual_novel'
                  AND EXISTS (
                    SELECT 1
                    FROM dialogue_lines dl
                    WHERE dl.game_id = gv.game_id
                      AND dl.version_ids @> ARRAY[gv.id::integer]
                    LIMIT 1
                )
                ORDER BY gv.game_id, gv.is_latest DESC, gv.published_at DESC NULLS LAST, gv.id DESC
            ),
            current_texts AS (
                SELECT
                    udt.id as text_id,
                    dl.game_id,
                    udt.text_content,
                    dl.iso_code as language,
                    COALESCE(g.source_language_id, 'eng') as source_language,
                    gv.id as current_version_id,
                    ARRAY_AGG(DISTINCT dl.character_id ORDER BY dl.character_id) FILTER (WHERE dl.character_id IS NOT NULL) as character_ids
                FROM unique_dialogue_texts udt
                INNER JOIN dialogue_lines dl ON udt.id = dl.text_id
                INNER JOIN current_versions cv ON cv.game_id = dl.game_id AND dl.version_ids @> ARRAY[cv.id::integer]
                INNER JOIN game_versions gv ON gv.id = cv.id
                INNER JOIN games g ON dl.game_id = g.id
                WHERE dl.iso_code NOT LIKE 'q%'
                  AND NOT EXISTS (
                    SELECT 1
                    FROM version_supported_languages vsl
                    WHERE vsl.game_version_id = gv.id
                      AND vsl.iso_code = dl.iso_code
                      AND vsl.is_available = false
                  )
                GROUP BY udt.id, dl.game_id, udt.text_content, dl.iso_code, g.source_language_id, gv.id
            ),
            deduped_texts AS (
                SELECT ct.*
                FROM current_texts ct
                WHERE ct.language = ct.source_language
                   OR NOT EXISTS (
                    SELECT 1
                    FROM current_texts src
                    WHERE src.game_id = ct.game_id
                      AND src.text_id = ct.text_id
                      AND src.language = ct.source_language
                  )
            ),
            first_seen AS (
                SELECT DISTINCT ON (dl.game_id, dl.text_id, dl.iso_code)
                    dl.game_id,
                    dl.text_id,
                    dl.iso_code as language,
                    gv.id as first_seen_version_id
                FROM dialogue_lines dl
                CROSS JOIN LATERAL unnest(dl.version_ids) AS v_id
                INNER JOIN game_versions gv ON gv.id = v_id
                ORDER BY dl.game_id, dl.text_id, dl.iso_code, gv.published_at ASC NULLS LAST, gv.id ASC
            )
            SELECT
                deduped_texts.text_id,
                deduped_texts.game_id,
                deduped_texts.text_content,
                deduped_texts.language,
                deduped_texts.current_version_id,
                deduped_texts.character_ids,
                first_seen.first_seen_version_id
            FROM deduped_texts
            INNER JOIN first_seen
                ON first_seen.game_id = deduped_texts.game_id
                AND first_seen.text_id = deduped_texts.text_id
                AND first_seen.language = deduped_texts.language
        ");

        return collect($results)->map(fn ($row) => static::fromIndexRow($row));
    }

    public static function getForGame(int $gameId): Collection
    {
        return static::cursorForGame($gameId)->collect();
    }

    /**
     * Stream dialogue texts for a specific game without loading the full result set.
     */
    public static function cursorForGame(int $gameId): LazyCollection
    {
        return LazyCollection::make(function () use ($gameId) {
            foreach (DB::cursor(self::forGameSql(), [$gameId, $gameId]) as $row) {
                yield static::fromIndexRow($row);
            }
        });
    }

    /**
     * Stream dialogue texts for a specific game in bounded chunks.
     *
     * @param  callable(Collection<int, static>): void  $callback
     */
    public static function chunkForGame(int $gameId, int $chunkSize, callable $callback): int
    {
        $total = 0;
        $batch = collect();

        foreach (static::cursorForGame($gameId) as $dialogueText) {
            $batch->push($dialogueText);

            if ($batch->count() >= $chunkSize) {
                $total += $batch->count();
                $callback($batch);
                $batch = collect();
            }
        }

        if ($batch->isNotEmpty()) {
            $total += $batch->count();
            $callback($batch);
        }

        return $total;
    }

    public static function indexSearchDocumentsForGame(int $gameId, int $batchSize = 500, ?callable $afterBatch = null): int
    {
        $indexed = 0;
        $batch = collect();

        foreach (static::cursorForGame($gameId) as $dialogueText) {
            $batch->push($dialogueText);

            if ($batch->count() >= $batchSize) {
                $indexed += self::indexSearchDocumentBatch($batch, $afterBatch, $indexed);
                $batch = collect();
            }
        }

        if ($batch->isNotEmpty()) {
            $indexed += self::indexSearchDocumentBatch($batch, $afterBatch, $indexed);
        }

        return $indexed;
    }

    /**
     * Upsert current dialogue texts for a game and delete only stale document IDs
     * by primary key, avoiding delete-by-filter barriers that break Meilisearch
     * task auto-batching.
     */
    public static function syncSearchDocumentsForGame(int $gameId, int $batchSize = 500, ?callable $afterBatch = null): int
    {
        $indexed = 0;
        $batch = collect();
        $currentIds = [];

        foreach (static::cursorForGame($gameId) as $dialogueText) {
            if ($dialogueText->shouldBeSearchable() && is_string($dialogueText->id) && $dialogueText->id !== '') {
                $currentIds[$dialogueText->id] = true;
            }

            $batch->push($dialogueText);

            if ($batch->count() >= $batchSize) {
                $indexed += static::indexSearchDocumentBatch($batch, $afterBatch, $indexed);
                $batch = collect();
            }
        }

        if ($batch->isNotEmpty()) {
            $indexed += static::indexSearchDocumentBatch($batch, $afterBatch, $indexed);
        }

        $staleIds = static::staleSearchDocumentIdsForGame($gameId, $currentIds);
        static::deleteSearchDocumentsByIds($staleIds);

        return $indexed;
    }

    /**
     * Fetch existing dialogue document IDs stored in Meilisearch for a game.
     *
     * @return array<int, string>
     */
    public static function existingSearchDocumentIdsForGame(int $gameId, int $pageSize = 1000): array
    {
        $index = app(Client::class)->index('game_dialogue_texts');
        $ids = [];
        $offset = 0;
        $limit = max(1, $pageSize);

        try {
            do {
                $query = (new DocumentsQuery)
                    ->setFilter(['game_id = ' . $gameId])
                    ->setFields(['id'])
                    ->setLimit($limit)
                    ->setOffset($offset);

                $results = $index->getDocuments($query);
                $page = $results->getResults();

                foreach ($page as $document) {
                    if (isset($document['id']) && (is_string($document['id']) || is_int($document['id']))) {
                        $id = (string) $document['id'];
                        if ($id !== '') {
                            $ids[$id] = true;
                        }
                    }
                }

                $fetched = count($page);
                $offset += $fetched;
            } while ($fetched > 0 && $offset < $results->getTotal());
        } catch (Throwable $e) {
            $apiException = $e instanceof ApiException
                ? $e
                : ($e->getPrevious() instanceof ApiException ? $e->getPrevious() : null);

            if ($apiException?->errorCode === 'index_not_found') {
                return [];
            }

            throw $e;
        }

        return array_keys($ids);
    }

    /**
     * Delete specific dialogue documents by primary key so Meilisearch can
     * auto-batch deletions alongside document additions/updates.
     *
     * @param  array<int, string>  $ids
     */
    public static function deleteSearchDocumentsByIds(array $ids, int $chunkSize = 1000): int
    {
        $uniqueIds = array_values(array_unique(array_filter(
            $ids,
            static fn (mixed $id): bool => is_string($id) && $id !== ''
        )));

        if ($uniqueIds === []) {
            return 0;
        }

        $index = app(Client::class)->index('game_dialogue_texts');

        foreach (array_chunk($uniqueIds, max(1, $chunkSize)) as $chunk) {
            $index->deleteDocuments($chunk);
        }

        return count($uniqueIds);
    }

    public static function deleteSearchDocumentsForGame(int $gameId): void
    {
        static::deleteSearchDocumentsByIds(static::existingSearchDocumentIdsForGame($gameId));
    }

    public static function deleteAllSearchDocuments(): void
    {
        app(Client::class)
            ->index('game_dialogue_texts')
            ->deleteAllDocuments();
    }

    protected static function fromIndexRow(object $row): self
    {
        $characterIds = is_array($row->character_ids)
            ? $row->character_ids
            : static::parsePostgresArray($row->character_ids);

        $model = new static;
        $model->id = $row->text_id . '_' . $row->game_id . '_' . $row->language;
        $model->text_id = (int) $row->text_id;
        $model->game_id = (int) $row->game_id;
        $model->text_content = $row->text_content;
        $model->language = $row->language;
        $model->version_ids = [(int) $row->current_version_id];
        $model->character_ids = $characterIds;
        $model->first_seen_version_id = (int) $row->first_seen_version_id;
        $model->exists = true;

        return $model;
    }

    /**
     * Parse PostgreSQL array format to PHP array.
     */
    protected static function parsePostgresArray(?string $pgArray): array
    {
        if (empty($pgArray) || $pgArray === '{}') {
            return [];
        }

        $pgArray = trim($pgArray, '{}');

        if (empty($pgArray)) {
            return [];
        }

        // Split by comma and convert to integers
        return array_map('intval', explode(',', $pgArray));
    }

    private static function indexSearchDocumentBatch(Collection $batch, ?callable $afterBatch, int $indexedBeforeBatch): int
    {
        $count = $batch->count();
        $batch->searchable();

        if ($afterBatch) {
            $afterBatch($count, $indexedBeforeBatch + $count);
        }

        return $count;
    }

    /**
     * Collect stale dialogue document IDs for a game currently stored in Meilisearch.
     *
     * @param  array<string, true>  $currentIds
     * @return array<int, string>
     */
    private static function staleSearchDocumentIdsForGame(int $gameId, array $currentIds): array
    {
        $staleIds = [];

        foreach (static::existingSearchDocumentIdsForGame($gameId) as $existingId) {
            if (! isset($currentIds[$existingId])) {
                $staleIds[$existingId] = true;
            }
        }

        return array_keys($staleIds);
    }

    private static function forGameSql(): string
    {
        return "
            WITH current_version AS (
                SELECT gv.id, gv.game_id
                FROM game_versions gv
                INNER JOIN games g ON g.id = gv.game_id
                WHERE gv.game_id = ?
                  AND g.is_visible = true
                  AND COALESCE(g.content_type, 'visual_novel') = 'visual_novel'
                  AND EXISTS (
                    SELECT 1
                    FROM dialogue_lines dl
                    WHERE dl.game_id = gv.game_id
                      AND dl.version_ids @> ARRAY[gv.id::integer]
                    LIMIT 1
                )
                ORDER BY gv.is_latest DESC, gv.published_at DESC NULLS LAST, gv.id DESC
                LIMIT 1
            ),
            current_texts AS (
                SELECT
                    udt.id as text_id,
                    dl.game_id,
                    udt.text_content,
                    dl.iso_code as language,
                    COALESCE(g.source_language_id, 'eng') as source_language,
                    gv.id as current_version_id,
                    ARRAY_AGG(DISTINCT dl.character_id ORDER BY dl.character_id) FILTER (WHERE dl.character_id IS NOT NULL) as character_ids
                FROM unique_dialogue_texts udt
                INNER JOIN dialogue_lines dl ON udt.id = dl.text_id
                INNER JOIN current_version cv ON cv.game_id = dl.game_id AND dl.version_ids @> ARRAY[cv.id::integer]
                INNER JOIN game_versions gv ON gv.id = cv.id
                INNER JOIN games g ON dl.game_id = g.id
                WHERE dl.iso_code NOT LIKE 'q%'
                  AND NOT EXISTS (
                    SELECT 1
                    FROM version_supported_languages vsl
                    WHERE vsl.game_version_id = gv.id
                      AND vsl.iso_code = dl.iso_code
                      AND vsl.is_available = false
                  )
                GROUP BY udt.id, dl.game_id, udt.text_content, dl.iso_code, g.source_language_id, gv.id
            ),
            deduped_texts AS (
                SELECT ct.*
                FROM current_texts ct
                WHERE ct.language = ct.source_language
                   OR NOT EXISTS (
                    SELECT 1
                    FROM current_texts src
                    WHERE src.game_id = ct.game_id
                      AND src.text_id = ct.text_id
                      AND src.language = ct.source_language
                  )
            ),
            first_seen AS (
                SELECT DISTINCT ON (dl.text_id, dl.iso_code)
                    dl.text_id,
                    dl.iso_code as language,
                    gv.id as first_seen_version_id
                FROM dialogue_lines dl
                CROSS JOIN LATERAL unnest(dl.version_ids) AS v_id
                INNER JOIN game_versions gv ON gv.id = v_id
                WHERE dl.game_id = ?
                ORDER BY dl.text_id, dl.iso_code, gv.published_at ASC NULLS LAST, gv.id ASC
            )
            SELECT
                deduped_texts.text_id,
                deduped_texts.game_id,
                deduped_texts.text_content,
                deduped_texts.language,
                deduped_texts.current_version_id,
                deduped_texts.character_ids,
                first_seen.first_seen_version_id
            FROM deduped_texts
            INNER JOIN first_seen
                ON first_seen.text_id = deduped_texts.text_id
                AND first_seen.language = deduped_texts.language
        ";
    }

    public function toSearchableArray(): array
    {
        return [
            'id' => $this->id,
            'text_id' => $this->text_id,
            'game_id' => $this->game_id,
            'text_content' => [$this->language => $this->text_content],
            'language' => $this->language,
            'version_ids' => $this->version_ids ?? [],
            'character_ids' => $this->character_ids ?? [],
            'first_seen_version_id' => $this->first_seen_version_id,
        ];
    }

    public function searchableAs(): string
    {
        return 'game_dialogue_texts';
    }

    public function shouldBeSearchable(): bool
    {
        // Only index texts that have actual content
        return ! empty(trim($this->text_content ?? ''));
    }

    public function getScoutKey()
    {
        return $this->id;
    }

    public function getScoutKeyName()
    {
        return 'id';
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'version_ids' => 'array',
            'character_ids' => 'array',
        ];
    }
}
