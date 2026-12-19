<?php

declare(strict_types=1);

use App\Console\Commands\ImportRatings;
use App\Console\Commands\ProcessFeed;
use App\Console\Commands\UpdateWatchlist;
use App\Models\Game;
use App\Models\GameVersion;
use App\Services\ItchAuthService;
use App\Services\ItchHttpClientService;
use App\Services\MeilisearchService;
use App\Services\SteamDataSyncService;
use App\Services\SteamReviewImportService;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Response;
use Illuminate\Console\OutputStyle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

uses(RefreshDatabase::class);

it('exposes ordered store_platforms and store_links for dual-platform games without altering slug when adding secondary url', function () {
    $game = Game::factory()->create([
        'name' => 'Dual Store Novel',
        'slug' => 'dual-store-novel',
        'platform' => 'steam',
        'steam_app_id' => 123456,
        'url' => [
            'steam' => 'https://store.steampowered.com/app/123456/Dual_Store_Novel/',
        ],
    ]);

    $originalSlug = $game->slug;

    $game->itch_id = 98765;
    $game->setUrlForPlatform('itch_io', 'https://creator.itch.io/dual-store-novel');
    $game->save();
    $game->refresh();

    expect($game->slug)->toBe($originalSlug)
        ->and($game->store_platforms)->toBe(['steam', 'itch_io'])
        ->and($game->store_links)->toBe([
            ['platform' => 'steam', 'url' => 'https://store.steampowered.com/app/123456/Dual_Store_Novel/'],
            ['platform' => 'itch_io', 'url' => 'https://creator.itch.io/dual-store-novel'],
        ])
        ->and($game->toSearchableArray()['platform'])->toBe(['steam', 'itch_io']);
});

it('resolves best price across steam and itch.io sales dynamically', function () {
    $game = Game::factory()->create([
        'platform' => 'steam',
        'steam_app_id' => 555001,
        'itch_id' => 555002,
    ]);

    // Steam is $14.99 full price, itch.io is $14.99 at 30% off ($10.49) -> itch.io wins
    $game->setPlatformPricing('steam', [
        'is_paid' => true,
        'min_price' => 14.99,
        'currency' => 'USD',
        'is_on_sale' => false,
        'sale_discount_percent' => null,
    ]);
    $game->setPlatformPricing('itch_io', [
        'is_paid' => true,
        'min_price' => 14.99,
        'currency' => 'USD',
        'is_on_sale' => true,
        'sale_discount_percent' => 30,
    ]);

    expect($game->is_paid)->toBeTrue()
        ->and($game->min_price)->toBe(14.99)
        ->and($game->is_on_sale)->toBeTrue()
        ->and($game->sale_discount_percent)->toBe(30)
        ->and($game->current_price)->toBe(10.49)
        ->and($game->best_price_platform)->toBe('itch_io');

    // Steam goes 50% off ($7.50) -> Steam wins
    $game->setPlatformPricing('steam', [
        'is_paid' => true,
        'min_price' => 14.99,
        'currency' => 'USD',
        'is_on_sale' => true,
        'sale_discount_percent' => 50,
    ]);

    expect($game->sale_discount_percent)->toBe(50)
        ->and($game->current_price)->toBe(7.5)
        ->and($game->best_price_platform)->toBe('steam');

    // Steam sale ends, itch.io is still 30% off -> itch.io wins again
    $game->setPlatformPricing('steam', [
        'is_paid' => true,
        'min_price' => 14.99,
        'currency' => 'USD',
        'is_on_sale' => false,
        'sale_discount_percent' => null,
    ]);

    expect($game->sale_discount_percent)->toBe(30)
        ->and($game->best_price_platform)->toBe('itch_io');
});

it('matches dual-platform games under both store platform filters in database search', function () {
    $dualGame = Game::factory()->create([
        'name' => 'Cross Store VN',
        'platform' => 'steam',
        'steam_app_id' => 777001,
        'itch_id' => 777002,
        'url' => [
            'steam' => 'https://store.steampowered.com/app/777001/Cross_Store_VN/',
            'itch_io' => 'https://dev.itch.io/cross-store-vn',
        ],
        'is_visible' => true,
    ]);

    $steamOnly = Game::factory()->create([
        'name' => 'Steam Only VN',
        'platform' => 'steam',
        'steam_app_id' => 777003,
        'itch_id' => null,
        'url' => ['steam' => 'https://store.steampowered.com/app/777003/Steam_Only_VN/'],
        'is_visible' => true,
    ]);

    $service = app(MeilisearchService::class);

    $itchResults = $service->searchGamesFromDatabase('*', ['platform' => ['itch_io']], 20, 1, 'name', 'asc', []);
    $steamResults = $service->searchGamesFromDatabase('*', ['platform' => ['steam']], 20, 1, 'name', 'asc', []);

    expect(collect($itchResults->items())->pluck('id')->all())->toContain($dualGame->id)
        ->and(collect($itchResults->items())->pluck('id')->all())->not->toContain($steamOnly->id)
        ->and(collect($steamResults->items())->pluck('id')->all())->toContain($dualGame->id, $steamOnly->id);
});

it('tracks and redirects to either verified store url while blocking arbitrary external urls', function () {
    $game = Game::factory()->create([
        'platform' => 'steam',
        'steam_app_id' => 888001,
        'itch_id' => 888002,
        'url' => [
            'steam' => 'https://store.steampowered.com/app/888001/Test/',
            'itch_io' => 'https://creator.itch.io/test',
        ],
        'is_visible' => true,
    ]);

    $this->get(route('track.external-project', [
        'game_id' => $game->id,
        'url' => 'https://creator.itch.io/test',
    ]))->assertRedirect('https://creator.itch.io/test');

    $this->get(route('track.external-project', [
        'game_id' => $game->id,
        'url' => 'https://store.steampowered.com/app/888001/Test/',
    ]))->assertRedirect('https://store.steampowered.com/app/888001/Test/');

    // Unlisted URL must never become an open redirect; falls back to primary URL.
    $this->get(route('track.external-project', [
        'game_id' => $game->id,
        'url' => 'https://evil.example/phish',
    ]))->assertRedirect('https://store.steampowered.com/app/888001/Test/');
});

it('imports steam reviews onto an itch.io-primary game that has a linked steam_app_id', function () {
    $game = Game::factory()->create([
        'platform' => 'itch_io',
        'itch_id' => 444001,
        'steam_app_id' => 444002,
        'url' => [
            'itch_io' => 'https://creator.itch.io/hybrid-vn',
            'steam' => 'https://store.steampowered.com/app/444002/Hybrid_VN/',
        ],
    ]);

    $httpClient = Mockery::mock(Client::class);
    $httpClient->shouldReceive('get')
        ->once()
        ->with('https://api.steampowered.com/IUserReviewsService/GetAppReviews/v1/', Mockery::type('array'))
        ->andReturn(new Response(200, [], json_encode([
            'response' => [
                'reviews' => [
                    [
                        'recommendationid' => '999001',
                        'language' => 'english',
                        'review' => 'Great visual novel on Steam!',
                        'voted_up' => true,
                        'timestamp_created' => 1710000000,
                        'author' => ['steamid' => '76561198000000001'],
                    ],
                ],
                'cursor' => null,
            ],
        ])));

    $httpClient->shouldReceive('get')
        ->once()
        ->with('https://steamcommunity.com/profiles/76561198000000001/?xml=1', Mockery::type('array'))
        ->andReturn(new Response(200, [], '<profile><steamID><![CDATA[SteamReviewer]]></steamID></profile>'));

    $service = new SteamReviewImportService;
    $ref = new ReflectionProperty($service, 'client');
    $ref->setAccessible(true);
    $ref->setValue($service, $httpClient);

    $stats = $service->syncAllReviews($game);
    $service->updateGameRatingStats($game);
    $game->refresh();

    expect($stats['imported'])->toBe(1)
        ->and($game->ratings()->where('source_platform', 'steam')->count())->toBe(1)
        ->and($game->rating_count)->toBe(1)
        ->and((float) $game->rating_score)->toBe(5.0);
});

it('imports itch.io ratings onto a steam-primary game without overwriting its name or slug', function () {
    $game = Game::factory()->create([
        'name' => 'Steam Canonical Title',
        'slug' => 'steam-canonical-title',
        'platform' => 'steam',
        'steam_app_id' => 333001,
        'itch_id' => 333002,
        'url' => [
            'steam' => 'https://store.steampowered.com/app/333001/Steam_Canonical_Title/',
        ],
    ]);

    $originalSlug = $game->slug;

    $command = new ImportRatings(Mockery::mock(ItchAuthService::class));
    $method = new ReflectionMethod($command, 'processRating');
    $method->setAccessible(true);
    $method->invoke(
        $command,
        500001,
        10101,
        'Itch User',
        'itchuser',
        new DateTime('2026-12-01 12:00:00'),
        333002,
        'Different Itch Title',
        'https://dev.itch.io/different-itch-title',
        5,
        'Loved the itch build!'
    );

    $game->refresh();

    expect($game->name)->toBe('Steam Canonical Title')
        ->and($game->slug)->toBe($originalSlug)
        ->and($game->getUrlForPlatform('itch_io'))->toBe('https://dev.itch.io/different-itch-title')
        ->and($game->ratings()->where('source_platform', 'itch_io')->count())->toBe(1);
});

it('skips itch.io feed version refreshes for steam-primary games with a linked itch_id', function () {
    $game = Game::factory()->create([
        'name' => 'Steam Primary Game',
        'platform' => 'steam',
        'steam_app_id' => 222001,
        'itch_id' => 222002,
        'is_visible' => true,
    ]);
    GameVersion::factory()->for($game)->latest()->create(['version' => 'current']);

    $itchClient = Mockery::mock(ItchHttpClientService::class);
    $itchClient->shouldNotReceive('get');
    app()->instance(ItchHttpClientService::class, $itchClient);

    $command = new ProcessFeed(Mockery::mock(ItchAuthService::class));
    $input = new ArrayInput([]);
    $command->setLaravel(app());
    $command->setInput($input);
    $command->setOutput(new OutputStyle($input, new BufferedOutput));

    $method = new ReflectionMethod($command, 'processGameUpdate');
    $method->setAccessible(true);
    $method->invoke($command, 900001, 222002);

    expect($game->gameVersions()->pluck('version')->all())->toBe(['current']);
});

it('updates only itch.io pricing and url when watchlist processes a steam-primary game', function () {
    $game = Game::factory()->create([
        'name' => 'Steam Wins Metadata',
        'description' => 'Steam description stays intact',
        'thumb_url' => 'https://steam.example/header.jpg',
        'platform' => 'steam',
        'steam_app_id' => 111001,
        'itch_id' => 111002,
        'url' => ['steam' => 'https://store.steampowered.com/app/111001/Steam_Wins/'],
        'is_visible' => true,
    ]);
    $game->setPlatformPricing('steam', [
        'is_paid' => true,
        'min_price' => 19.99,
        'currency' => 'USD',
        'is_on_sale' => false,
        'sale_discount_percent' => null,
    ]);
    $game->save();

    $command = new UpdateWatchlist(Mockery::mock(ItchAuthService::class));
    $input = new ArrayInput([]);
    $command->setLaravel(app());
    $command->setInput($input);
    $command->setOutput(new OutputStyle($input, new BufferedOutput));

    $method = new ReflectionMethod($command, 'processCollectionGame');
    $method->setAccessible(true);
    $method->invoke($command, [
        'id' => 111002,
        'title' => 'Itch Title Should Not Win',
        'short_text' => 'Itch description should not overwrite',
        'cover_url' => 'https://itch.example/cover.jpg',
        'url' => 'https://dev.itch.io/steam-wins',
        'min_price' => 1999,
        'sale' => ['rate' => 40],
    ], true, null);

    $game->refresh();

    expect($game->name)->toBe('Steam Wins Metadata')
        ->and($game->description)->toBe('Steam description stays intact')
        ->and($game->thumb_url)->toBe('https://steam.example/header.jpg')
        ->and($game->getUrlForPlatform('itch_io'))->toBe('https://dev.itch.io/steam-wins')
        ->and($game->is_on_sale)->toBeTrue()
        ->and($game->sale_discount_percent)->toBe(40)
        ->and($game->best_price_platform)->toBe('itch_io');
});

it('refreshes steam pricing only for itch.io-primary games without touching itch metadata', function () {
    $game = Game::factory()->create([
        'name' => 'Itch Primary VN',
        'description' => 'Itch description wins',
        'platform' => 'itch_io',
        'itch_id' => 666001,
        'steam_app_id' => 666002,
        'url' => [
            'itch_io' => 'https://dev.itch.io/itch-primary-vn',
            'steam' => 'https://store.steampowered.com/app/666002/Itch_Primary_VN/',
        ],
    ]);
    $game->setPlatformPricing('itch_io', [
        'is_paid' => true,
        'min_price' => 14.99,
        'currency' => 'USD',
        'is_on_sale' => false,
        'sale_discount_percent' => null,
    ]);
    $game->save();

    $httpClient = Mockery::mock(Client::class);
    $httpClient->shouldReceive('get')
        ->once()
        ->with('https://store.steampowered.com/api/appdetails?appids=666002&cc=us&l=english')
        ->andReturn(new Response(200, [], json_encode([
            '666002' => [
                'success' => true,
                'data' => [
                    'name' => 'Steam Name Should Not Overwrite',
                    'short_description' => 'Steam description should not overwrite',
                    'is_free' => false,
                    'price_overview' => [
                        'initial' => 1499,
                        'discount_percent' => 35,
                        'currency' => 'USD',
                    ],
                ],
            ],
        ])));

    $service = new SteamDataSyncService;
    $ref = new ReflectionProperty($service, 'httpClient');
    $ref->setAccessible(true);
    $ref->setValue($service, $httpClient);

    expect($service->refreshPricingOnly($game))->toBeTrue();
    $game->save();
    $game->refresh();

    expect($game->name)->toBe('Itch Primary VN')
        ->and($game->description)->toBe('Itch description wins')
        ->and($game->is_on_sale)->toBeTrue()
        ->and($game->sale_discount_percent)->toBe(35)
        ->and($game->best_price_platform)->toBe('steam');
});
