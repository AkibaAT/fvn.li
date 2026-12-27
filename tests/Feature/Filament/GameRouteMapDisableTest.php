<?php

declare(strict_types=1);

use App\Filament\Resources\Games\Pages\EditGame;
use App\Models\Game;
use App\Models\User;
use Livewire\Livewire;

test('admin can toggle hiding the route map from visitors in filament', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $game = Game::factory()->create([
        'itch_id' => 39096,
        'is_route_map_disabled' => false,
    ]);

    Livewire::actingAs($admin)
        ->test(EditGame::class, ['record' => $game->getRouteKey()])
        ->set('data.is_route_map_disabled', true)
        ->call('save')
        ->assertHasNoErrors();

    expect($game->refresh()->is_route_map_disabled)->toBeTrue();

    Livewire::actingAs($admin)
        ->test(EditGame::class, ['record' => $game->getRouteKey()])
        ->set('data.is_route_map_disabled', false)
        ->call('save')
        ->assertHasNoErrors();

    expect($game->refresh()->is_route_map_disabled)->toBeFalse();
});
