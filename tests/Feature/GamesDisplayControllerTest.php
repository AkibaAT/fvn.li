<?php

use App\Models\Character;
use App\Models\DialogueLine;
use App\Models\Game;
use App\Models\GameVersion;
use App\Models\Rater;
use App\Models\Rating;
use App\Models\SocialAccount;
use App\Models\User;
use App\Models\UserGameProgress;
use App\Models\VersionCharacterStats;
use App\Models\VersionLanguageStats;
use App\Models\VersionSupportedLanguage;
use App\Models\VnList;
use App\Models\VnListEntry;
use App\Services\DenKitStashPersistenceService;
use App\Services\GameSocialMetaBuilder;
use App\Services\GameStatsService;
use App\Services\RouteGraphService;
use App\Services\SimilarGamesService;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

function gameShowInertiaHeaders(): array
{
    $manifest = public_path('build/manifest.json');

    return [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => file_exists($manifest) ? hash_file('xxh128', $manifest) : '',
    ];
}

test('game social meta tags format numeric string word counts without crashing', function () {
    $game = Game::factory()->create([
        'name' => 'String Word Count Game',
        'slug' => 'string-word-count-game',
        'description' => 'A detail page with imported stats.',
        'authors' => 'Stat Author',
        'status' => 'released',
        'is_visible' => true,
    ]);

    $metaTags = app(GameSocialMetaBuilder::class)->build($game, new LengthAwarePaginator([], 0, 5), [
        'words' => '12345',
    ]);

    expect($metaTags->description)->toContain('12,345 words');
});

test('game structured data offers free games at zero price and describes the application', function () {
    $game = Game::factory()->create([
        'name' => 'Free Novel',
        'authors' => 'Solo Dev',
        'is_paid' => false,
        'is_nsfw' => false,
        'is_visible' => true,
    ]);

    $metaTags = app(GameSocialMetaBuilder::class)->build($game, new LengthAwarePaginator([], 0, 5));
    [$videoGame, $breadcrumbs] = $metaTags->structuredData['@graph'];

    expect($metaTags->browserTitle)->toBe('Free Novel by Solo Dev – Furry Visual Novel')
        ->and($metaTags->isAdult)->toBeFalse()
        ->and($videoGame['name'])->toBe('Free Novel')
        ->and($videoGame['applicationCategory'])->toBe('GameApplication')
        ->and($videoGame['offers']['price'])->toBe(0)
        ->and($videoGame['offers']['priceCurrency'])->toBe('USD')
        ->and($breadcrumbs['@type'])->toBe('BreadcrumbList')
        ->and($breadcrumbs['itemListElement'][1]['item'])->toBe(route('games.show', $game));
});

test('game structured data prices paid games in their own currency and flags adult games', function () {
    $game = Game::factory()->create([
        'name' => 'A Very Long Visual Novel Title That Keeps Going',
        'authors' => 'Studio',
        'is_paid' => true,
        'min_price' => 1500,
        'currency' => 'JPY',
        'is_nsfw' => true,
        'is_visible' => true,
    ]);

    $metaTags = app(GameSocialMetaBuilder::class)->build($game, new LengthAwarePaginator([], 0, 5));
    $offer = $metaTags->structuredData['@graph'][0]['offers'];

    expect($metaTags->browserTitle)->toBe('A Very Long Visual Novel Title That Keeps Going')
        ->and($metaTags->isAdult)->toBeTrue()
        ->and($offer['price'])->toEqual(1500)
        ->and($offer['priceCurrency'])->toBe('JPY');
});

test('adult game pages carry the adult rating meta tag', function () {
    $game = Game::factory()->create(['is_nsfw' => true, 'is_visible' => true]);

    expect($this->get(route('games.show', $game))->getContent())->toContain('<meta name="rating" content="adult">');
});

test('game show exposes itch screenshots as effective screenshots in original view mode', function () {
    $game = Game::factory()->create([
        'is_visible' => true,
        'has_custom_page' => true,
        'view_mode' => 'original',
        'screenshots' => [
            ['url' => 'https://itch.example/original-a.jpg'],
            ['url' => 'https://itch.example/original-b.jpg'],
        ],
        'custom_screenshots' => [
            ['url' => 'https://custom.example/custom-a.jpg'],
        ],
    ]);

    $response = $this
        ->withHeaders(gameShowInertiaHeaders())
        ->get(route('games.show', $game));

    $response->assertOk();

    $gameProps = $response->json('props.game');

    expect($response->json('component'))->toBe('games/show')
        ->and($gameProps)->not->toHaveKey('screenshots')
        ->and($gameProps['custom_screenshots'])->toHaveCount(0)
        ->and($gameProps['effective_screenshots'])->toHaveCount(0);
});

test('game show exposes original name and description to guests in original view mode', function () {
    $game = Game::factory()->create([
        'name' => 'Original itch.io Name',
        'full_description' => '<p>Original itch.io text</p>',
        'is_visible' => true,
        'has_custom_page' => true,
        'view_mode' => 'original',
        'custom_name' => 'Custom Name',
        'custom_description' => '<p>Custom text</p>',
    ]);

    $response = $this
        ->withHeaders(gameShowInertiaHeaders())
        ->get(route('games.show', $game));

    $response->assertOk();

    $gameProps = $response->json('props.game');

    expect($gameProps['effective_name'])->toBe('Original itch.io Name')
        ->and($gameProps['effective_description'])->toBe('<p>Original itch.io text</p>')
        ->and($gameProps['custom_name'])->toBe('Custom Name')
        ->and($gameProps['custom_description'])->toBe('<p>Custom text</p>');
});

test('game show exposes custom name and description to guests in custom view mode', function () {
    $game = Game::factory()->create([
        'name' => 'Original itch.io Name',
        'full_description' => '<p>Original itch.io text</p>',
        'is_visible' => true,
        'has_custom_page' => true,
        'view_mode' => 'custom',
        'custom_name' => 'Custom Name',
        'custom_description' => '<p>Custom text</p>',
    ]);

    $response = $this
        ->withHeaders(gameShowInertiaHeaders())
        ->get(route('games.show', $game));

    $response->assertOk();

    $gameProps = $response->json('props.game');

    expect($gameProps['effective_name'])->toBe('Custom Name')
        ->and($gameProps['effective_description'])->toBe('<p>Custom text</p>')
        ->and($gameProps['name'])->toBe('Original itch.io Name')
        ->and($gameProps)->not->toHaveKey('full_description');
});

test('game show preserves missing custom screenshot list as null', function () {
    $game = Game::factory()->create([
        'is_visible' => true,
        'has_custom_page' => false,
        'screenshots' => [
            ['url' => 'https://itch.example/original-a.jpg'],
        ],
        'custom_screenshots' => null,
    ]);

    $response = $this
        ->withHeaders(gameShowInertiaHeaders())
        ->get(route('games.show', $game));

    $response->assertOk();

    $gameProps = $response->json('props.game');

    expect($gameProps['custom_screenshots'])->toBeNull()
        ->and($gameProps['effective_screenshots'])->toHaveCount(0);
});

test('game show sanitizes stored review html in initial props', function () {
    $viewer = User::factory()->create();
    $game = Game::factory()->create([
        'is_visible' => true,
        'name' => 'Review Sanitized Game',
    ]);
    $rater = Rater::factory()->create(['name' => 'Imported Reviewer']);

    Rating::create([
        'game_id' => $game->id,
        'rater_id' => $rater->id,
        'rating' => 5,
        'review' => '<div onmouseover="alert(1)">Public review</div><a href="javascript:alert(2)">bad link</a>',
        'is_visible' => true,
        'is_reviewed' => true,
        'source_platform' => 'itch_io',
        'published_at' => now(),
    ]);

    Rating::create([
        'game_id' => $game->id,
        'user_id' => $viewer->id,
        'rating' => 4,
        'review' => '<p style="color:red;position:absolute;background-image:url(javascript:alert(3))">Own review</p>',
        'is_visible' => true,
        'is_reviewed' => true,
        'source_platform' => 'fvn_li',
        'published_at' => now()->subMinute(),
    ]);

    $response = $this
        ->actingAs($viewer)
        ->withHeaders(gameShowInertiaHeaders())
        ->get(route('games.show', $game));

    $response->assertOk();

    $reviews = collect($response->json('props.reviews.data'));
    $publicReview = $reviews->firstWhere('rating', 5)['review'];

    expect($publicReview)->toBe('<div>Public review</div><a rel="noopener">bad link</a>')
        ->and($response->json('props.userReview.review'))->toBe('<p style="color:red">Own review</p>')
        ->and($publicReview)->not->toContain('onmouseover')
        ->and($response->json('props.userReview.review'))->not->toContain('javascript:')
        ->and($response->json('props.userReview.review'))->not->toContain('position:absolute');
});

test('game show exposes rich version review progress analytics and recommendation props', function () {
    DB::table('iso_639_3_languages')->updateOrInsert(
        ['id' => 'eng'],
        [
            'part1' => 'en',
            'scope' => 'I',
            'type' => 'L',
            'ref_name' => 'English',
            'flag_code' => 'gb',
            'created_at' => now(),
            'updated_at' => now(),
        ]
    );

    $user = User::factory()->create(['is_admin' => false]);
    $game = Game::factory()->create([
        'itch_id' => 123456,
        'name' => 'Rich Game',
        'slug' => 'rich-game',
        'authors' => '<strong>Dev Name</strong>',
        'description' => 'Short description',
        'full_description' => '<p>Long description</p>',
        'source_language_id' => 'eng',
        'is_visible' => true,
        'has_custom_page' => true,
        'view_mode' => 'custom',
        'custom_name' => 'Custom Rich Game',
        'custom_description' => '<p>Custom long description</p>',
        'additional_links' => [
            ['id' => 'discord', 'name' => 'Discord', 'url' => 'https://discord.example'],
        ],
    ]);
    SocialAccount::factory()->create([
        'user_id' => $user->id,
        'provider_name' => 'itchio',
        'provider_id' => 'itchio-user',
        'itchio_game_ids' => [123456],
    ]);

    $version = GameVersion::factory()->create([
        'game_id' => $game->id,
        'version' => '3.0',
        'published_at' => now(),
        'is_windows' => true,
        'is_linux' => true,
        'is_mac' => true,
        'is_android' => false,
        'is_web' => true,
    ]);
    $version->forceFill(['is_latest' => true])->save();

    VersionSupportedLanguage::create([
        'game_version_id' => $version->id,
        'iso_code' => 'eng',
        'is_available' => true,
    ]);
    VersionLanguageStats::create([
        'game_version_id' => $version->id,
        'iso_code' => 'eng',
        'blocks' => 10,
        'words' => 420,
        'menus' => 2,
        'options' => 4,
    ]);
    $character = Character::factory()->create([
        'game_id' => $game->id,
        'character_id' => 'hero',
        'display_names' => ['eng' => 'Hero'],
    ]);
    VersionCharacterStats::factory()->create([
        'game_version_id' => $version->id,
        'character_id' => $character->id,
        'iso_code' => 'eng',
        'blocks' => 3,
        'words' => 90,
    ]);
    DB::table('version_file_categories')->insert([
        'game_version_id' => $version->id,
        'category' => 'images',
        'total_count' => 2,
        'total_size' => 2048,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DialogueLine::create([
        'game_id' => $version->game_id,
        'version_ids' => [$version->id],
        'character_id' => $character->id,
        'iso_code' => 'eng',
        'file_path' => 'script.rpy',
        'line_number' => 10,
        'text_id' => null,
        'context' => 'start',
    ]);
    DB::table('version_route_labels')->insert([
        'game_version_id' => $version->id,
        'name' => 'start',
        'file_path' => 'script.rpy',
        'line_number' => 1,
        'is_ending' => false,
        'returns_to_caller' => false,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $version->forceFill([
        'route_graph_data' => [
            'graph_revision' => RouteGraphService::GRAPH_REVISION,
            'has_graph_data' => true,
        ],
    ])->saveQuietly();

    $rater = Rater::factory()->create(['name' => 'Imported Rater']);
    Rating::create([
        'published_at' => now(),
        'event_id' => 987,
        'game_id' => $game->id,
        'rater_id' => $rater->id,
        'user_id' => $user->id,
        'rating' => 5,
        'review' => '<p>User review</p>',
        'is_visible' => true,
        'is_reviewed' => true,
        'has_spoilers' => true,
        'source_platform' => 'fvn_li',
    ]);
    UserGameProgress::factory()->create([
        'user_id' => $user->id,
        'game_id' => $game->id,
        'game_version_id' => $version->id,
        'is_receiving_updates' => true,
    ]);
    $list = VnList::factory()->create([
        'user_id' => $user->id,
        'is_public' => true,
        'name' => 'Public Picks',
    ]);
    VnListEntry::factory()->create([
        'vn_list_id' => $list->id,
        'game_id' => $game->id,
    ]);

    $similar = Game::factory()->create(['name' => 'Similar Game', 'is_visible' => true]);
    $developer = Game::factory()->create(['name' => 'Developer Game', 'is_visible' => true]);
    $recommendations = Mockery::mock(SimilarGamesService::class);
    $recommendations->shouldReceive('findSimilarGames')->once()->andReturn(collect([$similar]));
    $recommendations->shouldReceive('findDeveloperGames')->once()->andReturn(collect([$developer]));
    app()->instance(SimilarGamesService::class, $recommendations);

    $stash = Mockery::mock(DenKitStashPersistenceService::class);
    $stash->shouldReceive('persistedArchiveAvailability')
        ->once()
        ->andReturn([$version->id => true]);
    app()->instance(DenKitStashPersistenceService::class, $stash);

    $response = $this
        ->actingAs($user)
        ->withHeaders(gameShowInertiaHeaders())
        ->get(route('games.show', $game));

    $response->assertOk();

    expect($response->json('component'))->toBe('games/show')
        ->and($response->json('props.game.effective_name'))->toBe('Custom Rich Game')
        ->and($response->json('props.editPermissions.canEdit'))->toBeTrue()
        ->and($response->json('props.editPermissions.isOwner'))->toBeTrue()
        ->and($response->json('props.canSeeAnalytics'))->toBeTrue()
        ->and($response->json('props.supportedLanguages.0.iso_code'))->toBe('eng')
        ->and($response->json('props.englishStats.words'))->toBe(420)
        ->and($response->json('props.primaryStats.words'))->toBe(420)
        ->and($response->json('props.estimatedReadingTime.total_minutes'))->toBe(3)
        ->and($response->json("props.versionCharacterCounts.{$version->id}"))->toBe(1)
        ->and($response->json("props.versionHasFileStats.{$version->id}"))->toBeTrue()
        ->and($response->json("props.versionHasDialogueLines.{$version->id}"))->toBeTrue()
        ->and($response->json("props.versionHasRouteData.{$version->id}"))->toBeTrue()
        ->and($response->json("props.versionOptimizedArchiveAvailability.{$version->id}"))->toBeTrue()
        ->and($response->json('props.userReview.rating'))->toBe(5)
        ->and($response->json('props.publicListsCount'))->toBe(1)
        ->and($response->json('props.similarGames.0.name'))->toBe('Similar Game')
        ->and($response->json('props.similarGames.0'))->toHaveKeys(['effective_name', 'is_nsfw', 'tags', 'supported_languages', 'english_word_count'])
        ->and($response->json('props.similarGames.0'))->not->toHaveKey('description')
        ->and($response->json('props.developerGames.0.name'))->toBe('Developer Game')
        ->and($response->json('props.developerGames.0'))->toHaveKeys(['effective_name', 'is_nsfw', 'tags', 'supported_languages']);
});

test('game show caches empty similar-game results', function () {
    $game = Game::factory()->create(['name' => 'Recommendation Host', 'is_visible' => true]);

    $recommendations = Mockery::mock(SimilarGamesService::class);
    $recommendations->shouldReceive('findDeveloperGames')->andReturn(collect());
    $recommendations->shouldReceive('findSimilarGames')->once()->andReturn(collect());
    app()->instance(SimilarGamesService::class, $recommendations);

    $show = fn () => $this->withHeaders(gameShowInertiaHeaders())->get(route('games.show', $game));

    expect($show()->json('props.similarGames'))->toBe([])
        ->and($show()->json('props.similarGames'))->toBe([]);
});

test('a failed similar-game lookup can recover while the game page stays cached', function () {
    config(['fvn.game_page_cache_ttl' => 3600]);
    $game = Game::factory()->create(['is_visible' => true]);
    $similar = Game::factory()->create(['name' => 'Recovered', 'is_visible' => true]);

    $recommendations = Mockery::mock(SimilarGamesService::class);
    $recommendations->shouldReceive('findDeveloperGames')->once()->andReturn(collect());
    $recommendations->shouldReceive('findSimilarGames')->once()->andThrow(new RuntimeException('Request timed out'));
    $recommendations->shouldReceive('findSimilarGames')->once()->andReturn(collect([$similar]));
    app()->instance(SimilarGamesService::class, $recommendations);

    $show = fn () => $this->withHeaders(gameShowInertiaHeaders())->get(route('games.show', $game))->assertOk();

    $show()->assertJsonPath('props.similarGames', []);
    $show()->assertJsonPath('props.similarGames', []);
    $this->travel(61)->seconds();
    $show()->assertJsonPath('props.similarGames.0.name', 'Recovered');
});

test('game show character count matches modal display name fallback semantics', function () {
    DB::table('iso_639_3_languages')->updateOrInsert(
        ['id' => 'eng'],
        [
            'part1' => 'en',
            'scope' => 'I',
            'type' => 'L',
            'ref_name' => 'English',
            'flag_code' => 'gb',
            'created_at' => now(),
            'updated_at' => now(),
        ]
    );

    $game = Game::factory()->create([
        'name' => 'Fallback Character Count Game',
        'slug' => 'fallback-character-count-game',
        'is_visible' => true,
        'source_language_id' => 'eng',
    ]);

    $version = GameVersion::factory()->create([
        'game_id' => $game->id,
        'version' => '1.0',
        'published_at' => now(),
    ]);
    $version->forceFill(['is_latest' => true])->save();

    $correctedCharacter = Character::factory()->for($game)->create([
        'character_id' => 'corrected_character',
        'display_names' => ['jpn' => 'Corrected JP'],
        'display_name_corrections' => ['eng' => 'Corrected Character'],
    ]);
    $fallbackCharacter = Character::factory()->for($game)->create([
        'character_id' => 'fallback_character',
        'display_names' => ['jpn' => 'Fallback JP'],
        'display_name_corrections' => null,
    ]);

    foreach ([$correctedCharacter, $fallbackCharacter] as $character) {
        VersionCharacterStats::factory()->create([
            'game_version_id' => $version->id,
            'character_id' => $character->id,
            'iso_code' => 'eng',
            'blocks' => 1,
            'words' => 10,
        ]);
    }

    $response = $this
        ->withHeaders(gameShowInertiaHeaders())
        ->get(route('games.show', $game));

    $response->assertOk();

    expect($response->json("props.versionCharacterCounts.{$version->id}"))->toBe(2);
});

test('game detail includes the same notification and list membership data as browse', function () {
    $user = User::factory()->create();
    $game = Game::factory()->create(['is_visible' => true]);
    UserGameProgress::updateOrCreate(['user_id' => $user->id, 'game_id' => $game->id], ['is_receiving_updates' => true]);
    $list = VnList::factory()->create(['user_id' => $user->id, 'name' => 'Reading fixture', 'type' => 'custom', 'is_public' => true]);
    VnListEntry::factory()->create(['vn_list_id' => $list->id, 'game_id' => $game->id]);
    $this->actingAs($user)->get(route('games.show', $game), gameShowInertiaHeaders())->assertOk()
        ->assertJsonPath('props.game.user_progress.0.is_receiving_updates', true)
        ->assertJsonPath('props.game.user_list_memberships.0.list_id', $list->id)
        ->assertJsonPath('props.game.user_list_memberships.0.is_public', true);
});

test('game detail shows the viewer\'s own private tags, sorted, and never another user\'s', function () {
    config(['fvn.game_page_cache_ttl' => 300]);
    $viewer = User::factory()->create();
    $other = User::factory()->create();
    $game = Game::factory()->create(['is_visible' => true]);
    $viewer->privateTags()->create(['name' => 'zeta'])->games()->attach($game->id);
    $viewer->privateTags()->create(['name' => 'Alpha'])->games()->attach($game->id);
    $viewer->privateTags()->create(['name' => 'unused']);
    $other->privateTags()->create(['name' => 'theirs'])->games()->attach($game->id);

    $guest = $this->withHeaders(gameShowInertiaHeaders())->get(route('games.show', $game))->json('props');
    $viewerProps = $this->actingAs($viewer)->withHeaders(gameShowInertiaHeaders())->get(route('games.show', $game))->json('props');

    expect($guest['game'])->not->toHaveKey('user_private_tags')
        ->and(array_column($viewerProps['game']['user_private_tags'], 'name'))->toBe(['Alpha', 'zeta']);
});

function gameWithOneReview(): array
{
    config(['fvn.game_page_cache_ttl' => 300]);
    $game = Game::factory()->create(['is_visible' => true]);
    $rating = Rating::create([
        'game_id' => $game->id,
        'user_id' => User::factory()->create()->id,
        'rating' => 4,
        'review' => 'First',
        'is_visible' => true,
        'is_reviewed' => true,
        'source_platform' => 'fvn_li',
        'published_at' => now(),
    ]);

    return [$game, $rating];
}

test('game show caches page data until the game is saved', function () {
    [$game, $rating] = gameWithOneReview();
    $reviews = fn () => $this->withHeaders(gameShowInertiaHeaders())->get(route('games.show', $game))->json('props.reviews.data');

    expect($reviews())->toHaveCount(1);

    DB::table('ratings')->where('id', $rating->id)->delete();

    expect($reviews())->toHaveCount(1);

    $game->forceFill(['updated_at' => now()->addMinute()])->save();

    expect($reviews())->toHaveCount(0);
});

test('game show refreshes a cached review when its author is renamed', function () {
    [$game, $rating] = gameWithOneReview();
    $reviewer = fn () => $this->withHeaders(gameShowInertiaHeaders())->get(route('games.show', $game))->json('props.reviews.data.0.user.name');
    $reviewer();

    $rating->user->update(['name' => 'Renamed Reviewer']);

    expect($reviewer())->toBe('Renamed Reviewer');
});

test('game show drops cached page data when a review changes', function () {
    [$game, $rating] = gameWithOneReview();
    $reviews = fn () => $this->withHeaders(gameShowInertiaHeaders())->get(route('games.show', $game))->json('props.reviews.data');

    expect($reviews())->toHaveCount(1);

    $rating->delete();

    expect($reviews())->toHaveCount(0);
});

test('game show overlays a signed-in visitor\'s own state on the shared page data', function () {
    [$game, $rating] = gameWithOneReview();
    $viewer = $rating->user;
    $list = VnList::create(['user_id' => $viewer->id, 'name' => 'Reading', 'type' => 'custom', 'is_public' => false]);
    VnListEntry::create(['vn_list_id' => $list->id, 'game_id' => $game->id, 'sort_order' => 1]);

    $guest = $this->withHeaders(gameShowInertiaHeaders())->get(route('games.show', $game))->json('props');
    $signedIn = $this->actingAs($viewer)->withHeaders(gameShowInertiaHeaders())->get(route('games.show', $game))->json('props');

    expect($guest['userReview'])->toBeNull()
        ->and($guest['game'])->not->toHaveKey('user_list_memberships')
        ->and($signedIn['userReview']['id'])->toBe($rating->id)
        ->and($signedIn['game']['user_list_memberships'])->toHaveCount(1)
        ->and($signedIn['reviews'])->toBe($guest['reviews']);

    auth()->forgetGuards();
    $after = $this->withHeaders(gameShowInertiaHeaders())->get(route('games.show', $game))->json('props');

    expect($after['userReview'])->toBeNull()
        ->and($after['game'])->not->toHaveKey('user_list_memberships');
});

test('game show builds fresh page data for users who can edit the game', function () {
    [$game, $rating] = gameWithOneReview();

    $this->withHeaders(gameShowInertiaHeaders())->get(route('games.show', $game))->assertOk();
    DB::table('ratings')->where('id', $rating->id)->delete();

    $response = $this->actingAs(User::factory()->create(['is_admin' => true]))
        ->withHeaders(gameShowInertiaHeaders())
        ->get(route('games.show', $game));

    expect($response->json('props.reviews.data'))->toHaveCount(0)
        ->and($response->json('props.editPermissions.canEdit'))->toBeTrue();
});

test('game show clamps out-of-range pages to the last real page', function () {
    [$game] = gameWithOneReview();

    $props = $this->withHeaders(gameShowInertiaHeaders())
        ->get(route('games.show', ['game' => $game, 'page' => 999, 'versionsPage' => -4]))
        ->json('props');

    expect($props['reviews']['current_page'])->toBe(1)
        ->and($props['reviews']['data'])->toHaveCount(1)
        ->and($props['gameVersions']['current_page'])->toBe(1);
});

test('game show drops a public list from cached page data once it turns private', function () {
    [$game] = gameWithOneReview();
    $list = VnList::factory()->create(['is_public' => true]);
    VnListEntry::factory()->create(['vn_list_id' => $list->id, 'game_id' => $game->id]);
    $lists = fn () => $this->withHeaders(gameShowInertiaHeaders())->get(route('games.show', $game))->json('props.publicLists');

    expect($lists())->toHaveCount(1);

    $list->update(['is_public' => false]);

    expect($lists())->toHaveCount(0);
});

test('game show drops a deleted public list from cached page data', function () {
    [$game] = gameWithOneReview();
    $list = VnList::factory()->create(['is_public' => true]);
    VnListEntry::factory()->create(['vn_list_id' => $list->id, 'game_id' => $game->id]);
    $lists = fn () => $this->withHeaders(gameShowInertiaHeaders())->get(route('games.show', $game))->json('props.publicLists');

    expect($lists())->toHaveCount(1);

    $list->delete();

    expect($lists())->toHaveCount(0);
});

test('game show rebuilds cached page data when the game tags change', function () {
    [$game, $rating] = gameWithOneReview();
    $reviews = fn () => $this->withHeaders(gameShowInertiaHeaders())->get(route('games.show', $game))->json('props.reviews.data');

    expect($reviews())->toHaveCount(1);

    DB::table('ratings')->where('id', $rating->id)->delete();
    $game->syncTagsFromString('Mystery');

    expect($reviews())->toHaveCount(0);
});

test('game show refreshes both games when a review moves between them', function () {
    [$game, $rating] = gameWithOneReview();
    $other = Game::factory()->create(['is_visible' => true]);
    $reviews = fn (Game $target) => $this->withHeaders(gameShowInertiaHeaders())->get(route('games.show', $target))->json('props.reviews.data');

    expect($reviews($game))->toHaveCount(1)
        ->and($reviews($other))->toHaveCount(0);

    $rating->update(['game_id' => $other->id]);

    expect($reviews($game))->toHaveCount(0)
        ->and($reviews($other))->toHaveCount(1);
});

test('game show rebuilds cached page data when the game stats cache is cleared', function () {
    [$game, $rating] = gameWithOneReview();
    $reviews = fn () => $this->withHeaders(gameShowInertiaHeaders())->get(route('games.show', $game))->json('props.reviews.data');

    expect($reviews())->toHaveCount(1);

    DB::table('ratings')->where('id', $rating->id)->delete();
    GameStatsService::clearCache($game->id);

    expect($reviews())->toHaveCount(0);
});
