<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\UniqueDialogueText;
use Exception;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Meilisearch\Client;

class IndexDialogueTexts extends Command
{
    protected $signature = 'dialogue:index-texts {--batch-size=1000 : Number of texts to process per batch}';

    protected $description = 'Efficiently index unique dialogue texts to Meilisearch with pre-aggregated metadata';

    public function handle(): int
    {
        $this->info('  Indexing unique dialogue texts to Meilisearch...');

        $batchSize = (int) $this->option('batch-size');
        $totalTexts = UniqueDialogueText::whereRaw("trim(text_content) != ''")->count();

        $this->line("  Total unique texts to index: {$totalTexts}");
        $this->line("  Batch size: {$batchSize}");

        $bar = $this->output->createProgressBar($totalTexts);
        $bar->start();

        $client = app(Client::class);
        $index = $client->index('dialogue_texts');

        $processed = 0;
        $errors = [];

        UniqueDialogueText::whereRaw("trim(text_content) != ''")
            ->orderBy('id')
            ->chunk($batchSize, function ($texts) use ($bar, &$processed, &$errors, $index) {
                try {
                    // Pre-aggregate all metadata for this batch in a single query
                    $textIds = $texts->pluck('id')->toArray();
                    $metadata = $this->aggregateMetadata($textIds);

                    $documents = [];
                    foreach ($texts as $text) {
                        $meta = $metadata[$text->id] ?? null;
                        if (! $meta) {
                            continue; // Skip texts with no dialogue lines
                        }

                        $documents[] = [
                            'id' => $text->id,
                            'text_content' => $text->text_content,
                            'game_ids' => $meta['game_ids'],
                            'game_names' => $meta['game_names'],
                            'version_ids' => $meta['version_ids'],
                            'character_ids' => $meta['character_ids'],
                            'character_names' => $meta['character_names'],
                            'languages' => $meta['languages'],
                            'usage_count' => $meta['usage_count'],
                            'games_count' => $meta['games_count'],
                        ];
                    }

                    if (! empty($documents)) {
                        $index->addDocuments($documents);
                    }

                    $processed += $texts->count();
                    $bar->advance($texts->count());
                } catch (Exception $e) {
                    $errors[] = "Batch error: {$e->getMessage()}";
                    $bar->advance($texts->count());
                }
            });

        $bar->finish();
        $this->newLine();

        if (! empty($errors)) {
            $this->error('Errors occurred during indexing:');
            foreach ($errors as $error) {
                $this->line("  - {$error}");
            }

            return Command::FAILURE;
        }

        $this->info("Successfully indexed {$processed} unique dialogue texts.");

        return Command::SUCCESS;
    }

    /**
     * Aggregate metadata for a batch of text IDs in a single efficient query.
     */
    private function aggregateMetadata(array $textIds): array
    {
        $aggregated = DB::select('
            SELECT
                dl.text_id,
                COUNT(DISTINCT dl.game_id) as games_count,
                SUM(cardinality(dl.version_ids))::bigint as usage_count,
                ARRAY_AGG(DISTINCT dl.game_id) as game_ids,
                ARRAY_AGG(DISTINCT g.name) as game_names,
                ARRAY(
                    SELECT DISTINCT v_id
                    FROM dialogue_lines dl2
                    CROSS JOIN LATERAL unnest(dl2.version_ids) AS v_id
                    WHERE dl2.text_id = dl.text_id
                ) as version_ids,
                ARRAY_AGG(DISTINCT dl.character_id) FILTER (WHERE dl.character_id IS NOT NULL) as character_ids,
                ARRAY_AGG(DISTINCT dl.iso_code) as languages
            FROM dialogue_lines dl
            JOIN games g ON dl.game_id = g.id
            WHERE dl.text_id = ANY(?)
            GROUP BY dl.text_id
        ', ['{' . implode(',', $textIds) . '}']);

        $characterNamesByText = DB::table('dialogue_lines as dl')
            ->join('characters as c', 'dl.character_id', '=', 'c.id')
            ->whereIn('dl.text_id', $textIds)
            ->select('dl.text_id', 'c.display_names')
            ->get()
            ->groupBy('text_id')
            ->map(function ($group) {
                return $group->pluck('display_names')
                    ->flatMap(function ($displayNames) {
                        if (is_string($displayNames)) {
                            $displayNames = json_decode($displayNames, true);
                        }
                        if (is_array($displayNames) && ! empty($displayNames)) {
                            return [reset($displayNames)];
                        }

                        return [];
                    })
                    ->unique()
                    ->values()
                    ->toArray();
            })
            ->toArray();

        $result = [];
        foreach ($aggregated as $row) {
            $result[$row->text_id] = [
                'game_ids' => $this->parseIntArray($row->game_ids),
                'game_names' => $this->parseStringArray($row->game_names),
                'version_ids' => $this->parseIntArray($row->version_ids),
                'character_ids' => $this->parseIntArray($row->character_ids),
                'character_names' => $characterNamesByText[$row->text_id] ?? [],
                'languages' => $this->parseStringArray($row->languages),
                'usage_count' => (int) $row->usage_count,
                'games_count' => (int) $row->games_count,
            ];
        }

        return $result;
    }

    /**
     * Parse PostgreSQL integer array to PHP array.
     */
    private function parseIntArray(?string $pgArray): array
    {
        if (empty($pgArray) || $pgArray === '{}') {
            return [];
        }
        $cleaned = trim($pgArray, '{}');
        if (empty($cleaned)) {
            return [];
        }

        return array_values(array_unique(array_map('intval', explode(',', $cleaned))));
    }

    /**
     * Parse PostgreSQL string array to PHP array.
     */
    private function parseStringArray(?string $pgArray): array
    {
        if (empty($pgArray) || $pgArray === '{}') {
            return [];
        }
        $cleaned = trim($pgArray, '{}');
        if (empty($cleaned)) {
            return [];
        }
        $parts = [];
        $current = '';
        $inQuotes = false;

        for ($i = 0; $i < strlen($cleaned); $i++) {
            $char = $cleaned[$i];

            if ($char === '"') {
                $inQuotes = ! $inQuotes;
            } elseif ($char === ',' && ! $inQuotes) {
                if ($current !== '') {
                    $parts[] = $current;
                    $current = '';
                }
            } else {
                $current .= $char;
            }
        }

        if ($current !== '') {
            $parts[] = $current;
        }

        return array_values(array_unique($parts));
    }
}
