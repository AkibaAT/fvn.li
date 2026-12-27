<?php

declare(strict_types=1);

use App\Filament\Resources\Games\Pages\EditGame;
use App\Models\Game;
use App\Models\Language;
use App\Models\User;
use Livewire\Livewire;

test('admin can save a valid source language from the select field', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    Language::withoutEvents(fn () => Language::firstOrCreate(['id' => 'eng'], [
        'part2b' => 'eng', 'part2t' => 'eng', 'part1' => 'en', 'scope' => 'I', 'type' => 'L', 'ref_name' => 'English', 'flag_code' => 'gb',
    ]));
    Language::withoutEvents(fn () => Language::firstOrCreate(['id' => 'spa'], [
        'part2b' => 'spa', 'part2t' => 'spa', 'part1' => 'es', 'scope' => 'I', 'type' => 'L', 'ref_name' => 'Spanish', 'flag_code' => 'es',
    ]));
    $game = Game::factory()->create(['source_language_id' => 'eng', 'itch_id' => 39096]);

    Livewire::actingAs($admin)
        ->test(EditGame::class, ['record' => $game->getRouteKey()])
        ->set('data.source_language_id', 'spa')
        ->call('save')
        ->assertHasNoErrors();

    expect($game->refresh()->source_language_id)->toBe('spa');
});

test('invalid source language fails validation instead of throwing a database error', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    Language::withoutEvents(fn () => Language::firstOrCreate(['id' => 'eng'], [
        'part2b' => 'eng', 'part2t' => 'eng', 'part1' => 'en', 'scope' => 'I', 'type' => 'L', 'ref_name' => 'English', 'flag_code' => 'gb',
    ]));
    $game = Game::factory()->create(['source_language_id' => 'eng', 'itch_id' => 39096]);

    Livewire::actingAs($admin)
        ->test(EditGame::class, ['record' => $game->getRouteKey()])
        ->set('data.source_language_id', 'esp')
        ->call('save')
        ->assertHasErrors(['data.source_language_id']);

    expect($game->refresh()->source_language_id)->toBe('eng');
});
