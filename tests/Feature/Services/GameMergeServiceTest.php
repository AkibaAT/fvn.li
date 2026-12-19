<?php

declare(strict_types=1);

use App\Models\AdditionRequest;
use App\Models\Game;
use App\Models\GameVersion;
use App\Models\Rater;
use App\Models\Rating;
use App\Models\Tag;
use App\Models\User;
use App\Models\UserGameProgress;
use App\Models\VnList;
use App\Models\VnListEntry;
use App\Services\GameMergeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('merges a duplicate itch.io game into a steam-primary game safely and combines reviews, links, pricing, and user data', function () {
    $steamGame = Game::factory()->create([
        'name' => 'Starlight VN',
        'slug' => 'starlight-vn',
        'description' => 'Steam description wins',
        'platform' => 'steam',
        'steam_app_id' => 910001,
        'itch_id' => null,
        'url' => ['steam' => 'https://store.steampowered.com/app/910001/Starlight_VN/'],
        'is_visible' => true,
        'is_paid' => true,
        'min_price' => 14.99,
        'currency' => 'USD',
        'is_on_sale' => false,
    ]);
    GameVersion::factory()->for($steamGame)->latest()->create(['version' => 'current']);

    $itchGame = Game::factory()->create([
        'name' => 'Starlight VN (itch)',
        'description' => 'Itch description should be discarded',
        'platform' => 'itch_io',
        'itch_id' => 910002,
        'steam_app_id' => null,
        'url' => ['itch_io' => 'https://dev.itch.io/starlight-vn'],
        'is_visible' => false,
        'is_paid' => true,
        'min_price' => 14.99,
        'currency' => 'USD',
        'is_on_sale' => true,
        'sale_discount_percent' => 25,
    ]);
    GameVersion::factory()->for($itchGame)->latest()->create(['version' => '1.0']);

    $steamRater = Rater::create([
        'name' => 'SteamFan',
        'steam_id' => '76561198000001111',
        'external_platform' => 'steam',
    ]);
    $itchRater = Rater::create([
        'name' => 'ItchFan',
        'itch_id' => 88001,
        'external_platform' => 'itch_io',
    ]);

    Rating::create([
        'game_id' => $steamGame->id,
        'rater_id' => $steamRater->id,
        'rating' => 5,
        'review' => 'Great on Steam',
        'is_visible' => true,
        'is_reviewed' => true,
        'source_platform' => 'steam',
        'external_id' => 'rec-1',
        'published_at' => now()->subDay(),
    ]);
    Rating::create([
        'game_id' => $itchGame->id,
        'rater_id' => $itchRater->id,
        'rating' => 3,
        'review' => 'Good on itch',
        'is_visible' => true,
        'is_reviewed' => true,
        'source_platform' => 'itch_io',
        'event_id' => 770001,
        'published_at' => now(),
    ]);

    // User who reviewed BOTH games natively (unique user_id + game_id constraint test)
    $sharedUser = User::factory()->create();
    $itchOnlyUser = User::factory()->create();

    Rating::create([
        'game_id' => $steamGame->id,
        'user_id' => $sharedUser->id,
        'rating' => 4,
        'review' => 'Native review on Steam entry',
        'is_visible' => true,
        'is_reviewed' => true,
        'source_platform' => 'fvn_li',
        'published_at' => now(),
    ]);
    Rating::create([
        'game_id' => $itchGame->id,
        'user_id' => $sharedUser->id,
        'rating' => 2,
        'review' => 'Duplicate native review on itch entry',
        'is_visible' => true,
        'is_reviewed' => true,
        'source_platform' => 'fvn_li',
        'published_at' => now()->subDays(2),
    ]);

    UserGameProgress::create(['user_id' => $sharedUser->id, 'game_id' => $steamGame->id, 'status' => 'reading']);
    UserGameProgress::create(['user_id' => $sharedUser->id, 'game_id' => $itchGame->id, 'status' => 'plan_to_read']);
    UserGameProgress::create(['user_id' => $itchOnlyUser->id, 'game_id' => $itchGame->id, 'status' => 'completed']);

    $list = VnList::factory()->for($sharedUser)->create();
    VnListEntry::create(['vn_list_id' => $list->id, 'game_id' => $steamGame->id]);
    VnListEntry::create(['vn_list_id' => $list->id, 'game_id' => $itchGame->id]);

    $itchOnlyList = VnList::factory()->for($itchOnlyUser)->create();
    VnListEntry::create(['vn_list_id' => $itchOnlyList->id, 'game_id' => $itchGame->id]);

    $tagA = Tag::create(['name' => 'Drama', 'slug' => 'drama']);
    $tagB = Tag::create(['name' => 'Sci-Fi', 'slug' => 'sci-fi']);
    $steamGame->tags()->attach($tagA->id);
    $itchGame->tags()->attach([$tagA->id, $tagB->id]);

    $additionRequest = AdditionRequest::create([
        'game_url' => 'https://dev.itch.io/starlight-vn',
        'normalized_url' => 'dev.itch.io/starlight-vn',
        'platform' => 'itch_io',
        'status' => 'approved',
        'game_id' => $itchGame->id,
    ]);

    $stats = app(GameMergeService::class)->merge($steamGame, $itchGame);

    $steamGame->refresh();

    expect(Game::find($itchGame->id))->toBeNull()
        ->and($steamGame->name)->toBe('Starlight VN')
        ->and($steamGame->description)->toBe('Steam description wins')
        ->and($steamGame->platform)->toBe('steam')
        ->and($steamGame->steam_app_id)->toBe(910001)
        ->and($steamGame->itch_id)->toBe(910002)
        ->and($steamGame->store_platforms)->toBe(['steam', 'itch_io'])
        ->and($steamGame->getUrlForPlatform('itch_io'))->toBe('https://dev.itch.io/starlight-vn')
        ->and($steamGame->is_on_sale)->toBeTrue()
        ->and($steamGame->sale_discount_percent)->toBe(25)
        ->and($steamGame->best_price_platform)->toBe('itch_io')
        ->and($steamGame->ratings()->where('is_visible', true)->count())->toBe(3)
        ->and((float) $steamGame->rating_score)->toBe(4.0)
        ->and($steamGame->rating_count)->toBe(3)
        ->and($steamGame->tags()->pluck('slug')->sort()->values()->all())->toBe(['drama', 'sci-fi'])
        ->and($steamGame->gameVersions()->pluck('version')->all())->toBe(['current'])
        ->and(UserGameProgress::where('game_id', $steamGame->id)->count())->toBe(2)
        ->and(VnListEntry::where('game_id', $steamGame->id)->count())->toBe(2)
        ->and($additionRequest->fresh()->game_id)->toBe($steamGame->id)
        ->and($stats['ratings_moved'])->toBe(1)
        ->and($stats['user_progress_moved'])->toBe(1)
        ->and($stats['list_entries_moved'])->toBe(1)
        ->and(DB::table('game_versions')->where('game_id', $itchGame->id)->count())->toBe(0);
});

it('supports dry-run and actual execution via games:merge artisan command', function () {
    $target = Game::factory()->create([
        'name' => 'Target Steam Game',
        'slug' => 'target-steam-game',
        'platform' => 'steam',
        'itch_id' => null,
        'steam_app_id' => 920001,
        'url' => ['steam' => 'https://store.steampowered.com/app/920001/Target/'],
    ]);

    $source = Game::factory()->create([
        'name' => 'Source Itch Game',
        'slug' => 'source-itch-game',
        'platform' => 'itch_io',
        'itch_id' => 920002,
        'url' => ['itch_io' => 'https://dev.itch.io/target'],
    ]);

    $this->artisan('games:merge', [
        'target' => $target->slug,
        'source' => (string) $source->id,
        '--dry-run' => true,
    ])->assertSuccessful();

    expect(Game::find($source->id))->not->toBeNull()
        ->and($target->fresh()->itch_id)->toBeNull();

    $this->artisan('games:merge', [
        'target' => (string) $target->id,
        'source' => $source->slug,
        '--force' => true,
    ])->assertSuccessful();

    $target->refresh();

    expect(Game::find($source->id))->toBeNull()
        ->and($target->itch_id)->toBe(920002)
        ->and($target->getUrlForPlatform('itch_io'))->toBe('https://dev.itch.io/target');
});
