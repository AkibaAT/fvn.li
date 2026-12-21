<?php

declare(strict_types=1);

use App\Models\Game;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('avoids scout sync churn for invisible games and non-indexed updates', function () {
    $hidden = Game::factory()->create([
        'is_visible' => false,
        'name' => 'Hidden VN',
    ]);

    expect($hidden->shouldBeSearchable())->toBeFalse()
        ->and($hidden->wasSearchableBeforeUpdate())->toBeFalse()
        ->and($hidden->wasSearchableBeforeDelete())->toBeFalse()
        ->and($hidden->searchIndexShouldBeUpdated())->toBeFalse();

    // Updating an invisible game must not look searchable before or after save
    $hidden->update(['thumb_url' => 'https://img.itch.zone/hidden.png']);

    expect($hidden->wasSearchableBeforeUpdate())->toBeFalse()
        ->and($hidden->searchIndexShouldBeUpdated())->toBeFalse();

    // Creating a visible game should update the index
    $visible = Game::factory()->create([
        'is_visible' => true,
        'name' => 'Visible VN',
    ]);

    expect($visible->shouldBeSearchable())->toBeTrue()
        ->and($visible->searchIndexShouldBeUpdated())->toBeTrue();

    // Updating only a non-indexed column on a visible game should not re-index
    $visible->update(['thumb_url' => 'https://img.itch.zone/visible.png']);

    expect($visible->wasSearchableBeforeUpdate())->toBeTrue()
        ->and($visible->searchIndexShouldBeUpdated())->toBeFalse();

    // Updating an indexed column on a visible game should re-index
    $visible->update(['name' => 'Renamed Visible VN']);

    expect($visible->searchIndexShouldBeUpdated())->toBeTrue();

    // Transitioning visible -> hidden inside a transaction still remembers it was searchable before save
    DB::transaction(function () use ($visible): void {
        $visible->update(['is_visible' => false]);

        expect($visible->shouldBeSearchable())->toBeFalse()
            ->and($visible->wasSearchableBeforeUpdate())->toBeTrue()
            ->and($visible->searchIndexShouldBeUpdated())->toBeTrue();
    });
});
