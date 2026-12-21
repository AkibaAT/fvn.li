<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Game;
use App\Models\Rating;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;

class RatingCalculationService
{
    public function updateGameRating(Game $game): void
    {
        $ratingData = $this->calculateGameRating($game->id);
        $newScore = $ratingData['average_rating'];
        $newCount = $ratingData['total_count'];

        if ($this->ratingsUnchanged($game, $newScore, $newCount)) {
            return;
        }

        $game->updateQuietly([
            'rating_score' => $newScore,
            'rating_count' => $newCount,
        ]);
        $this->refreshGameSearchIndex($game);

        Log::info('Updated game rating', [
            'game_id' => $game->id,
            'game_name' => $game->name,
            'rating_score' => $newScore,
            'rating_count' => $newCount,
        ]);
    }

    public function calculateGameRating(int $gameId): array
    {
        $ratingStats = Rating::where('game_id', $gameId)->where('is_visible', true)
            ->selectRaw('
                COUNT(*) as total_count,
                AVG(rating) as average_rating
            ')
            ->first();

        return [
            'total_count' => (int) ($ratingStats->total_count ?? 0),
            'average_rating' => $ratingStats->average_rating ? round((float) $ratingStats->average_rating, 2) : null,
        ];
    }

    /**
     * Recalculate ratings for all visible games
     */
    public function recalculateAllGameRatings(): int
    {
        $updatedCount = 0;
        $resetCount = 0;

        // Only iterate over visible games since we only care about those
        Game::where('is_visible', true)
            ->orderBy('id')
            ->chunk(100, function ($games) use (&$updatedCount, &$resetCount) {
                $changedSearchableGames = [];

                foreach ($games as $game) {
                    $ratingData = $this->calculateGameRating($game->id);
                    $newScore = $ratingData['total_count'] > 0 ? $ratingData['average_rating'] : null;
                    $newCount = $ratingData['total_count'];

                    if ($this->ratingsUnchanged($game, $newScore, $newCount)) {
                        continue;
                    }

                    $game->updateQuietly([
                        'rating_score' => $newScore,
                        'rating_count' => $newCount,
                    ]);

                    if ($game->shouldBeSearchable()) {
                        $changedSearchableGames[] = $game;
                    }

                    if ($newCount > 0) {
                        $updatedCount++;
                    } else {
                        $resetCount++;
                    }
                }

                if ($changedSearchableGames !== []) {
                    $this->refreshGameSearchIndexes((new Game)->newCollection($changedSearchableGames));
                }
            });

        Log::info('Recalculated ratings for visible games', [
            'games_updated' => $updatedCount,
            'games_reset' => $resetCount,
            'total_processed' => $updatedCount + $resetCount,
        ]);

        return $updatedCount + $resetCount;
    }

    protected function refreshGameSearchIndex(Game $game): void
    {
        if ($game->shouldBeSearchable()) {
            $game->searchable();
        }
    }

    /**
     * @param  Collection<int, Game>  $games
     */
    protected function refreshGameSearchIndexes(Collection $games): void
    {
        $searchableGames = $games->filter(fn (Game $game): bool => $game->shouldBeSearchable());

        if ($searchableGames->isNotEmpty()) {
            $searchableGames->searchable();
        }
    }

    private function ratingsUnchanged(Game $game, ?float $newScore, int $newCount): bool
    {
        $currentScore = $game->rating_score !== null ? round((float) $game->rating_score, 2) : null;
        $currentCount = (int) ($game->rating_count ?? 0);

        return $currentScore === $newScore && $currentCount === $newCount;
    }
}
