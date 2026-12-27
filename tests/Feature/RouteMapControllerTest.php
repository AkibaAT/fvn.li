<?php

declare(strict_types=1);

use App\Models\Game;
use App\Models\GameVersion;
use App\Models\Language;
use App\Models\User;
use App\Models\VersionRouteLabel;
use App\Models\VersionSupportedLanguage;
use App\Services\RenpySaveParser;
use App\Services\RouteGraphService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;

uses()->group('route-map');

function makeRouteMapSaveUpload(string $name, string $contents): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'renpy-save-');
    file_put_contents($path, $contents);

    return new UploadedFile($path, $name, 'application/octet-stream', null, true);
}

test('route map only exposes languages that are available for the selected version', function () {
    config()->set('scout.driver', 'null');

    Language::query()->upsert(
        [
            [
                'id' => 'eng',
                'scope' => 'I',
                'type' => 'L',
                'ref_name' => 'English',
                'part1' => 'en',
                'flag_code' => 'gb',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 'jpn',
                'scope' => 'I',
                'type' => 'L',
                'ref_name' => 'Japanese',
                'part1' => 'ja',
                'flag_code' => 'jp',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ],
        ['id'],
        ['scope', 'type', 'ref_name', 'part1', 'flag_code', 'updated_at']
    );

    $game = Game::withoutEvents(fn () => Game::factory()->create([
        'name' => 'Route Map Languages',
        'slug' => 'route-map-languages',
        'is_visible' => true,
    ]));

    $version = GameVersion::withoutEvents(fn () => GameVersion::factory()->create([
        'game_id' => $game->id,
        'version' => '1.0.0',
    ]));
    $version->is_latest = true;
    $version->saveQuietly();

    VersionSupportedLanguage::create([
        'game_version_id' => $version->id,
        'iso_code' => 'eng',
        'is_available' => true,
    ]);
    VersionSupportedLanguage::create([
        'game_version_id' => $version->id,
        'iso_code' => 'jpn',
        'is_available' => false,
    ]);
    VersionRouteLabel::create([
        'game_version_id' => $version->id,
        'name' => 'start',
        'file_path' => 'game/script.rpy',
        'line_number' => 1,
        'is_ending' => true,
    ]);
    app(RouteGraphService::class)->computeAndStore($version);

    $disabledLanguageResponse = $this->get(route('games.route-map', [
        'game' => $game->slug,
        'lang' => 'jpn',
    ]));

    $disabledLanguageResponse->assertOk();

    $disabledLanguageProps = $disabledLanguageResponse->viewData('page')['props'];

    expect($disabledLanguageProps['availableLanguages'])->toBe(['eng'])
        ->and($disabledLanguageProps['currentLanguage'])->toBeNull();

    $availableLanguageResponse = $this->get(route('games.route-map', [
        'game' => $game->slug,
        'lang' => 'eng',
    ]));

    $availableLanguageResponse->assertOk();

    $availableLanguageProps = $availableLanguageResponse->viewData('page')['props'];

    expect($availableLanguageProps['availableLanguages'])->toBe(['eng'])
        ->and($availableLanguageProps['currentLanguage'])->toBe('eng');

    $this->getJson(route('browser-api.games.version.route-graph', [
        'game' => $game->slug,
        'version' => $version->id,
    ]))
        ->assertOk()
        ->assertJsonPath('available_languages', ['eng']);
});

test('route map frontend and API require a current precomputed graph', function () {
    $game = Game::withoutEvents(fn () => Game::factory()->create([
        'slug' => 'route-map-cache-required',
        'is_visible' => true,
    ]));
    $version = GameVersion::withoutEvents(fn () => GameVersion::factory()->for($game)->create([
        'is_latest' => true,
    ]));
    VersionRouteLabel::create([
        'game_version_id' => $version->id,
        'name' => 'start',
        'file_path' => 'script.rpy',
        'line_number' => 1,
    ]);

    $this->get(route('games.route-map', ['game' => $game->slug]))->assertNotFound();
    $this->getJson(route('browser-api.games.version.route-graph', [
        'game' => $game->slug,
        'version' => $version->id,
    ]))->assertNotFound();

    expect($version->fresh()->route_graph_data)->toBeNull();

    $version->forceFill([
        'route_graph_data' => [
            'graph_revision' => RouteGraphService::GRAPH_REVISION - 1,
            'has_graph_data' => true,
        ],
    ])->saveQuietly();

    $this->get(route('games.route-map', ['game' => $game->slug]))->assertNotFound();
    expect($version->fresh()->route_graph_data['graph_revision'])->toBe(RouteGraphService::GRAPH_REVISION - 1);
});

test('version listings only advertise current precomputed route maps', function () {
    $game = Game::withoutEvents(fn () => Game::factory()->create(['is_visible' => true]));
    $cachedVersion = GameVersion::withoutEvents(fn () => GameVersion::factory()->for($game)->create([
        'version' => 'cached',
        'route_graph_data' => [
            'graph_revision' => RouteGraphService::GRAPH_REVISION,
            'has_graph_data' => true,
        ],
    ]));
    $uncachedVersion = GameVersion::withoutEvents(fn () => GameVersion::factory()->for($game)->create([
        'version' => 'uncached',
    ]));

    foreach ([$cachedVersion, $uncachedVersion] as $version) {
        VersionRouteLabel::create([
            'game_version_id' => $version->id,
            'name' => 'start',
            'file_path' => 'script.rpy',
            'line_number' => 1,
        ]);
    }

    $response = $this->getJson(route('browser-api.games.versions', ['game' => $game->id]))
        ->assertOk();

    $versions = collect($response->json('versions.data'))->keyBy('id');
    expect($versions[$cachedVersion->id]['has_route_data'])->toBeTrue()
        ->and($versions[$uncachedVersion->id]['has_route_data'])->toBeFalse();
});

test('unreachable route controls require their own precomputed graph', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $game = Game::withoutEvents(fn () => Game::factory()->create([
        'slug' => 'route-map-unreachable-cache-required',
        'is_visible' => true,
    ]));
    $version = GameVersion::withoutEvents(fn () => GameVersion::factory()->for($game)->create([
        'is_latest' => true,
        'route_graph_data' => [
            'graph_revision' => RouteGraphService::GRAPH_REVISION,
            'has_graph_data' => true,
            'nodes' => [],
            'edges' => [],
        ],
    ]));

    $response = $this->actingAs($admin)->get(route('games.route-map', ['game' => $game->slug]));
    $response->assertOk();
    expect($response->viewData('page')['props']['canInspectFullRouteMap'])->toBeFalse();

    $this->get(route('games.route-map', [
        'game' => $game->slug,
        'include_unreachable' => 1,
    ]))->assertNotFound();

    $this->getJson(route('browser-api.games.version.route-graph', [
        'game' => $game->slug,
        'version' => $version->id,
        'include_unreachable' => 1,
    ]))->assertNotFound();
});

test('parse save route is throttled separately from general browser api traffic', function () {
    $route = Route::getRoutes()->getByName('browser-api.games.version.parse-save');

    expect($route?->gatherMiddleware())->toContain('throttle:save-parser');
});

test('parse save rejects compressed payloads that inflate beyond the parser limit', function () {
    $game = Game::withoutEvents(fn () => Game::factory()->create([
        'slug' => 'route-map-save-bomb',
        'is_visible' => true,
    ]));

    $version = GameVersion::withoutEvents(fn () => GameVersion::factory()->create([
        'game_id' => $game->id,
    ]));

    VersionRouteLabel::create([
        'game_version_id' => $version->id,
        'name' => 'start',
        'file_path' => 'game/script.rpy',
        'line_number' => 1,
    ]);

    $bomb = gzencode(str_repeat('A', RenpySaveParser::MAX_DECOMPRESSED_BYTES + 1024));

    $this->withHeader('Accept', 'application/json')->post(route('browser-api.games.version.parse-save', [
        'game' => $game->slug,
        'version' => $version->id,
    ]), [
        'file' => makeRouteMapSaveUpload('persistent.gz', $bomb),
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('file');
});

test('parse save rejects uploads above the compressed input cap', function () {
    $game = Game::withoutEvents(fn () => Game::factory()->create([
        'slug' => 'route-map-save-upload-cap',
        'is_visible' => true,
    ]));

    $version = GameVersion::withoutEvents(fn () => GameVersion::factory()->create([
        'game_id' => $game->id,
    ]));

    $this->withHeader('Accept', 'application/json')->post(route('browser-api.games.version.parse-save', [
        'game' => $game->slug,
        'version' => $version->id,
    ]), [
        'file' => UploadedFile::fake()->create('persistent.gz', RenpySaveParser::MAX_UPLOAD_KIB + 1),
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('file');
});

test('rejects a foreign version before reading route graphs or parsing saves', function () {
    $game = Game::factory()->create();
    $foreignVersion = GameVersion::factory()->create();
    $this->mock(RouteGraphService::class)->shouldNotReceive('storedGraph');
    $this->actingAs(User::factory()->create(['is_admin' => true]));
    $parameters = ['game' => $game->slug, 'version' => $foreignVersion->id, 'include_unreachable' => true];
    $this->getJson(route('browser-api.games.version.route-graph', $parameters))->assertNotFound();
    $this->postJson(route('browser-api.games.version.parse-save', $parameters))->assertNotFound();
});

test('bounds version pagination for negative and excessive page sizes', function (int $requested, int $expected) {
    $game = Game::factory()->create();
    GameVersion::factory()->for($game)->count(3)->create();
    $this->getJson(route('browser-api.games.versions', ['game' => $game->id, 'perPage' => $requested]))
        ->assertOk()->assertJsonPath('versions.per_page', $expected);
})->with([[-1, 1], [100000, 50]]);

test('disabled route map is hidden from visitors and still visible to owners and admins', function () {
    config()->set('scout.driver', 'null');
    config()->set('fvn.game_page_cache_ttl', 300);

    $owner = User::factory()->create();
    $owner->socialAccounts()->create([
        'provider_name' => 'itchio',
        'provider_id' => 'owner-route-map',
        'provider_data' => [
            'username' => 'secretdev',
            'url' => 'https://secretdev.itch.io',
        ],
        'itchio_game_ids' => [777001],
    ]);
    $admin = User::factory()->create(['is_admin' => true]);
    $visitor = User::factory()->create();

    $game = Game::withoutEvents(fn () => Game::factory()->create([
        'itch_id' => 777001,
        'slug' => 'secret-route-map-vn',
        'is_visible' => true,
        'is_route_map_disabled' => false,
        'url' => ['itch_io' => 'https://secretdev.itch.io/secret-route-map-vn'],
    ]));
    $version = GameVersion::withoutEvents(fn () => GameVersion::factory()->for($game)->create([
        'version' => '1.0.0',
        'is_latest' => true,
    ]));
    VersionRouteLabel::create([
        'game_version_id' => $version->id,
        'name' => 'start',
        'file_path' => 'game/script.rpy',
        'line_number' => 1,
        'is_ending' => true,
    ]);
    app(RouteGraphService::class)->computeAndStore($version);

    // Prime the public game page cache while route map is enabled
    $enabledPage = $this->get(route('games.show', $game));
    $enabledPage->assertOk();
    expect($enabledPage->viewData('page')['props']['versionHasRouteData'][$version->id])->toBeTrue();

    // Disable route map — observer should invalidate cached game page
    $game->update(['is_route_map_disabled' => true]);

    // Guests and unrelated users get 404 on route map endpoints
    $this->get(route('games.route-map', $game))->assertNotFound();
    $this->getJson(route('browser-api.games.version.route-graph', [
        'game' => $game->slug,
        'version' => $version->id,
    ]))->assertNotFound();
    $this->postJson(route('browser-api.games.version.parse-save', [
        'game' => $game->slug,
        'version' => $version->id,
    ]), [
        'file' => makeRouteMapSaveUpload('persistent.gz', gzencode('')),
    ])->assertNotFound();

    $this->actingAs($visitor)->get(route('games.route-map', $game))->assertNotFound();

    // Public game page and paginated versions hide route data
    $disabledGuestPage = $this->app['auth']->guard()->logout() ?? $this->get(route('games.show', $game));
    $disabledGuestPage->assertOk();
    expect($disabledGuestPage->viewData('page')['props']['versionHasRouteData'][$version->id])->toBeFalse();

    $this->getJson(route('browser-api.games.versions', ['game' => $game->id]))
        ->assertOk()
        ->assertJsonPath('versions.data.0.has_route_data', false);

    // Owner still has full access to view the hidden route map and parse saves
    $ownerPage = $this->actingAs($owner)->get(route('games.route-map', $game));
    $ownerPage->assertOk();
    expect($ownerPage->viewData('page')['props']['isRouteMapDisabled'])->toBeTrue();

    $this->actingAs($owner)->getJson(route('browser-api.games.version.route-graph', [
        'game' => $game->slug,
        'version' => $version->id,
    ]))->assertOk();

    $this->actingAs($owner)->postJson(route('browser-api.games.version.parse-save', [
        'game' => $game->slug,
        'version' => $version->id,
    ]), [
        'file' => makeRouteMapSaveUpload('persistent.gz', gzencode('')),
    ])->assertOk();

    $ownerShow = $this->actingAs($owner)->get(route('games.show', $game));
    $ownerShow->assertOk();
    expect($ownerShow->viewData('page')['props']['versionHasRouteData'][$version->id])->toBeTrue();

    $this->actingAs($owner)->getJson(route('browser-api.games.versions', ['game' => $game->id]))
        ->assertOk()
        ->assertJsonPath('versions.data.0.has_route_data', true);

    // Admin also retains access
    $this->actingAs($admin)->get(route('games.route-map', $game))->assertOk();

    // Re-enabling restores public access immediately
    $game->update(['is_route_map_disabled' => false]);
    $this->app['auth']->guard()->logout();

    $this->get(route('games.route-map', $game))->assertOk();
    $reenabledShow = $this->get(route('games.show', $game));
    $reenabledShow->assertOk();
    expect($reenabledShow->viewData('page')['props']['versionHasRouteData'][$version->id])->toBeTrue();
});
