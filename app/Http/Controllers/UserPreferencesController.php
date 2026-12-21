<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Game;
use App\Models\User;
use App\Models\UserPreference;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class UserPreferencesController extends Controller
{
    public function getLanguagePreferences(): JsonResponse
    {
        $authId = Auth::id();
        if (! $authId) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated'], 401);
        }

        $preferences = UserPreference::where('user_id', $authId)->first();

        return response()->json([
            'success' => true,
            'preferred_languages' => $preferences?->preferred_languages ?? [],
        ]);
    }

    public function updateLanguagePreferences(Request $request): JsonResponse
    {
        $authId = Auth::id();
        if (! $authId) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated'], 401);
        }

        // Laravel validates every item even when the array exceeds max.
        $request->validate(['preferred_languages' => 'nullable|array|max:' . UserPreference::MAX_PREFERRED_LANGUAGES]);
        $request->validate([
            'preferred_languages.*' => 'string|distinct|exists:iso_639_3_languages,id',
        ]);

        $preferences = UserPreference::updateOrCreate(
            ['user_id' => $authId],
            ['preferred_languages' => $request->input('preferred_languages') ?? []],
        );

        return response()->json([
            'success' => true,
            'preferred_languages' => $preferences->preferred_languages,
        ]);
    }

    public function getExcludedTags(): JsonResponse
    {
        $authId = Auth::id();
        if (! $authId) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated'], 401);
        }

        $preferences = UserPreference::where('user_id', $authId)->first();

        return response()->json([
            'success' => true,
            'excluded_tags' => $preferences?->excluded_tags ?? [],
        ]);
    }

    public function updateExcludedTags(Request $request): JsonResponse
    {
        $authId = Auth::id();
        if (! $authId) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated'], 401);
        }

        // Laravel validates every item even when the array exceeds max.
        $request->validate(['excluded_tags' => 'nullable|array|max:' . UserPreference::MAX_EXCLUDED_TAGS]);
        $request->validate([
            'excluded_tags.*' => 'integer|exists:tags,id',
        ]);

        $preferences = UserPreference::updateOrCreate(
            ['user_id' => $authId],
            ['excluded_tags' => $request->input('excluded_tags') ?? []],
        );

        return response()->json([
            'success' => true,
            'excluded_tags' => $preferences->excluded_tags,
        ]);
    }

    public function getIgnoredGames(): JsonResponse
    {
        $authId = Auth::id();
        if (! $authId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthenticated',
            ], 401);
        }

        $user = User::findOrFail($authId);
        $ignoredGameIds = $user->ignoredGames()->pluck('games.id')->toArray();

        return response()->json([
            'success' => true,
            'ignored_game_ids' => $ignoredGameIds,
        ]);
    }

    /**
     * Add a game to the user's ignore list
     */
    public function ignoreGame(Request $request): JsonResponse
    {
        $authId = Auth::id();
        if (! $authId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthenticated',
            ], 401);
        }

        $request->validate([
            'game_id' => 'required|integer|exists:games,id',
        ]);

        $user = User::findOrFail($authId);
        $game = Game::findOrFail($request->game_id);

        if ($user->ignoredGames()->where('games.id', $game->id)->exists()) {
            return response()->json([
                'success' => true,
                'message' => 'Game already ignored',
                'ignored_game_ids' => $user->ignoredGames()->pluck('games.id')->toArray(),
            ]);
        }

        $user->ignoredGames()->attach($game->id);

        return response()->json([
            'success' => true,
            'message' => 'Game added to ignore list',
            'ignored_game_ids' => $user->ignoredGames()->pluck('games.id')->toArray(),
        ]);
    }

    public function unignoreGame(Request $request): JsonResponse
    {
        $authId = Auth::id();
        if (! $authId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthenticated',
            ], 401);
        }

        $request->validate([
            'game_id' => 'required|integer|exists:games,id',
        ]);

        $user = User::findOrFail($authId);
        $game = Game::findOrFail($request->game_id);

        $user->ignoredGames()->detach($game->id);

        return response()->json([
            'success' => true,
            'message' => 'Game removed from ignore list',
            'ignored_game_ids' => $user->ignoredGames()->pluck('games.id')->toArray(),
        ]);
    }

    /**
     * Toggle a game's ignored status
     */
    public function toggleIgnoreGame(Request $request): JsonResponse
    {
        $authId = Auth::id();
        if (! $authId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthenticated',
            ], 401);
        }

        $request->validate([
            'game_id' => 'required|integer|exists:games,id',
        ]);

        $user = User::findOrFail($authId);
        $game = Game::findOrFail($request->game_id);

        $isIgnored = $user->ignoredGames()->where('games.id', $game->id)->exists();

        if ($isIgnored) {
            $user->ignoredGames()->detach($game->id);
            $message = 'Game removed from ignore list';
        } else {
            $user->ignoredGames()->attach($game->id);
            $message = 'Game added to ignore list';
        }

        return response()->json([
            'success' => true,
            'message' => $message,
            'is_ignored' => ! $isIgnored,
            'ignored_game_ids' => $user->ignoredGames()->pluck('games.id')->toArray(),
        ]);
    }
}
