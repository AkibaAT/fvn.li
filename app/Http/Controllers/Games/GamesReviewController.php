<?php

declare(strict_types=1);

namespace App\Http\Controllers\Games;

use App\Http\Controllers\Controller;
use App\Models\Game;
use App\Models\Rating;
use App\Services\HtmlSanitizerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GamesReviewController extends Controller
{
    public function getGameReviews(Request $request, $gameId): JsonResponse
    {
        $request->validate([
            'showAllRatings' => 'sometimes|in:true,false,1,0',
            'selectedRating' => 'nullable|integer|min:1|max:5',
            'page' => 'integer|min:1',
            'perPage' => 'integer|min:1|max:50',
        ]);

        $game = Game::findOrFail($gameId);

        $showAllRatingsParam = $request->input('showAllRatings', 'false');
        $showAllRatings = in_array($showAllRatingsParam, ['true', '1', 1, true], true);
        $selectedRating = $request->input('selectedRating');
        $perPage = $request->input('perPage', 5);

        $sanitizer = app(HtmlSanitizerService::class);

        $reviews = $game->ratings()
            ->where('is_visible', true)
            ->when(! $showAllRatings, fn ($query) => $query->where('is_reviewed', true))
            ->when($selectedRating !== null, fn ($query) => $query->where('rating', $selectedRating))
            ->with(['rater.user:id,name,avatar', 'user:id,name,avatar'])
            ->orderBy('published_at', 'desc')
            ->paginate($perPage);

        $previousCounts = Rating::previousRatingCountsForGame($game->id, $reviews->getCollection()->pluck('rater_id'));

        $reviews->through(function ($rating) use ($sanitizer, $previousCounts) {
            $rating->review = $rating->source_platform === 'fvn_li'
                ? $sanitizer->sanitizeFvnReview($rating->review)
                : $sanitizer->sanitizeReview($rating->review);
            $rating->previous_ratings_count = $rating->rater_id !== null ? (int) ($previousCounts[$rating->rater_id] ?? 0) : 0;
            $rating->assignAuthorUser();

            return $rating->makeHidden('external_metadata');
        });

        $availableRatings = $game->ratings()
            ->where('is_visible', true)
            ->when(! $showAllRatings, fn ($query) => $query->where('is_reviewed', true))
            ->distinct()
            ->pluck('rating')
            ->sort()
            ->values()
            ->toArray();

        return response()->json([
            'success' => true,
            'reviews' => $reviews,
            'availableRatings' => $availableRatings,
        ]);
    }
}
