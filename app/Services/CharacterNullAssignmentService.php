<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Character;
use App\Models\DialogueLine;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class CharacterNullAssignmentService
{
    public function __construct(
        private readonly EssentialCharacterService $essentialCharacterService
    ) {}

    /**
     * Fix NULL character assignments by creating narrator characters and assigning them
     */
    public function fixNullCharacterAssignments(?int $gameId = null, bool $dryRun = false): array
    {
        Log::info('Checking for NULL character_id assignments...');

        $query = DB::table('dialogue_lines')
            ->whereNull('character_id');

        if ($gameId) {
            $query->where('game_id', $gameId);
        }

        $nullCount = $query->count();

        if ($nullCount === 0) {
            Log::info('No NULL character_id assignments found.');

            return [
                'lines_updated' => 0,
                'narrator_characters_created' => 0,
                'games_processed' => 0,
            ];
        }

        Log::info(sprintf('Found %d dialogue lines with NULL character_id', $nullCount));

        $gameIdsQuery = DB::table('dialogue_lines')
            ->whereNull('character_id')
            ->select('game_id')
            ->distinct();

        if ($gameId) {
            $gameIdsQuery->where('game_id', $gameId);
        }

        $gameIds = $gameIdsQuery->pluck('game_id');

        Log::info(sprintf('Found %d games with NULL character assignments', $gameIds->count()));

        $linesUpdated = 0;
        $narratorCharactersCreated = 0;

        foreach ($gameIds as $currentGameId) {
            $currentGameId = (int) $currentGameId;

            if ($dryRun) {
                $linesToUpdate = DB::table('dialogue_lines')
                    ->where('game_id', $currentGameId)
                    ->whereNull('character_id')
                    ->count();

                Log::info("Would update {$linesToUpdate} NULL character assignments for game {$currentGameId}");
                $linesUpdated += $linesToUpdate;

                $narratorExists = Character::where('game_id', $currentGameId)
                    ->where('character_id', 'narrator')
                    ->exists();

                if (! $narratorExists) {
                    Log::info("Would create narrator character for game {$currentGameId}");
                    $narratorCharactersCreated++;
                }

                continue;
            }

            $narratorCharacter = $this->essentialCharacterService->getOrCreateNarratorCharacter($currentGameId);

            if ($narratorCharacter->wasRecentlyCreated) {
                $narratorCharactersCreated++;
                Log::info("Created narrator character for game {$currentGameId}");
            }

            $updated = DialogueLine::reassignNullCharactersForGame($currentGameId, (int) $narratorCharacter->id);

            $linesUpdated += $updated;
            Log::info("Updated {$updated} NULL character assignments for game {$currentGameId}");
        }

        $result = [
            'lines_updated' => $linesUpdated,
            'narrator_characters_created' => $narratorCharactersCreated,
            'games_processed' => $gameIds->count(),
        ];

        Log::info(sprintf(
            'Completed NULL character assignment fix: %d lines updated, %d narrator characters created, %d games processed',
            $result['lines_updated'],
            $result['narrator_characters_created'],
            $result['games_processed']
        ));

        return $result;
    }
}
