<?php

declare(strict_types=1);

use App\Models\Game;
use App\Services\MeilisearchService;
use App\Services\SimilarGamesService;

describe('publicContent guardrails for bot-only content types', function () {
    test('shouldBeSearchable excludes adjacent and other content types even when visible', function () {
        $vn = Game::factory()->create(['content_type' => 'visual_novel', 'is_visible' => true]);
        $adjacent = Game::factory()->create(['content_type' => 'adjacent', 'is_visible' => true]);
        $other = Game::factory()->create(['content_type' => 'other', 'is_visible' => true]);

        expect($vn->shouldBeSearchable())->toBeTrue();
        expect($adjacent->shouldBeSearchable())->toBeFalse();
        expect($other->shouldBeSearchable())->toBeFalse();
    });

    test('public game queries exclude adjacent and other games', function () {
        $vn = Game::factory()->create([
            'name' => 'Guardrail Target VN',
            'slug' => 'guardrail-target-vn',
            'authors' => 'Shared Studio',
            'content_type' => 'visual_novel',
            'is_visible' => true,
        ]);
        $secondVn = Game::factory()->create([
            'name' => 'Guardrail Sequel VN',
            'slug' => 'guardrail-sequel-vn',
            'authors' => 'Shared Studio',
            'content_type' => 'visual_novel',
            'is_visible' => true,
        ]);
        $adjacent = Game::factory()->create([
            'name' => 'Guardrail Target Adjacent',
            'slug' => 'guardrail-target-adjacent',
            'authors' => 'Shared Studio',
            'content_type' => 'adjacent',
            'is_visible' => true,
        ]);
        $other = Game::factory()->create([
            'name' => 'Guardrail Target Other',
            'slug' => 'guardrail-target-other',
            'authors' => 'Shared Studio',
            'content_type' => 'other',
            'is_visible' => true,
        ]);

        $searchResponse = $this->getJson(route('api.games.search', ['q' => 'Guardrail Target']));
        $searchResponse->assertOk();
        $returnedIds = collect($searchResponse->json())->pluck('id')->all();
        expect($returnedIds)->toContain($vn->id);
        expect($returnedIds)->not->toContain($adjacent->id);
        expect($returnedIds)->not->toContain($other->id);

        $dbResults = app(MeilisearchService::class)->searchGamesFromDatabase(
            query: 'Guardrail Target',
            filters: [],
            perPage: 20,
            page: 1,
            sortField: 'name',
            sortDirection: 'asc',
            ignoredGameIds: [],
        );
        $dbIds = collect($dbResults->items())->pluck('id')->all();
        expect($dbIds)->toContain($vn->id);
        expect($dbIds)->not->toContain($adjacent->id);
        expect($dbIds)->not->toContain($other->id);

        $devGames = app(SimilarGamesService::class)->findDeveloperGames($vn);
        $devIds = $devGames->pluck('id')->all();
        expect($devIds)->toContain($secondVn->id);
        expect($devIds)->not->toContain($adjacent->id);
        expect($devIds)->not->toContain($other->id);

        Game::whereIn('id', [$vn->id, $secondVn->id])->update(['is_visible' => false]);
        $this->getJson(route('games.random'))->assertNotFound();
    });
});
