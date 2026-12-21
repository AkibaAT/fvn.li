<?php

declare(strict_types=1);

use App\Models\Game;
use App\Services\ImageDownloadUrlValidator;
use App\Services\ImageProcessingService;
use App\Services\ItchGameMetadataExtractor;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('public');
});

test('repair images dry run reports missing files without changing metadata', function () {
    $game = Game::factory()->create([
        'thumb_url' => null,
        'screenshots' => [[
            'url' => 'https://img.itch.zone/missing.png',
            'optimized' => repairImageVariants('screenshots/missing', ['small', 'default', 'large']),
        ]],
        'optimized_thumbnails' => repairImageVariants('thumbnails/missing', ['small', 'default']),
    ]);
    $originalScreenshots = $game->screenshots;
    $originalThumbnails = $game->optimized_thumbnails;

    $this->artisan('games:repair-images', [
        '--game-id' => $game->id,
        '--dry-run' => true,
    ])
        ->expectsOutputToContain("{$game->name} (ID: {$game->id}) has invalid processed images")
        ->expectsOutputToContain('screenshot 1: small: missing file screenshots/missing_small.webp')
        ->expectsOutputToContain('thumbnail: default: missing file thumbnails/missing_default.webp')
        ->expectsOutputToContain('Inspection complete: 1 of 1 game(s) need repair.')
        ->assertSuccessful();

    $game->refresh();
    expect($game->screenshots)->toEqual($originalScreenshots)
        ->and($game->optimized_thumbnails)->toEqual($originalThumbnails);
});

test('repair images regenerates only invalid screenshots and verifies the result', function () {
    $sourceUrl = 'https://img.itch.zone/missing.png';
    $healthyUrl = 'https://img.itch.zone/healthy.png';
    $healthyVariants = repairImageVariants('screenshots/healthy', ['small', 'default', 'large']);
    $thumbnailVariants = repairImageVariants('thumbnails/healthy', ['small', 'default']);
    repairStoreVariants($healthyVariants);
    repairStoreVariants($thumbnailVariants);

    $game = Game::factory()->create([
        'thumb_url' => 'https://img.itch.zone/thumb.png',
        'screenshots' => [
            [
                'url' => $sourceUrl,
                'optimized' => repairImageVariants('screenshots/missing', ['small', 'default', 'large']),
            ],
            [
                'url' => $healthyUrl,
                'optimized' => $healthyVariants,
            ],
        ],
        'optimized_thumbnails' => $thumbnailVariants,
    ]);

    $mock = new MockHandler([
        new Response(200, ['Content-Type' => 'image/png'], repairImagePayload()),
    ]);
    $service = new ImageProcessingService(
        new Client(['handler' => HandlerStack::create($mock)]),
        new ImageDownloadUrlValidator,
    );
    $this->app->instance(ImageProcessingService::class, $service);

    $this->artisan('games:repair-images', ['--game-id' => $game->id])
        ->expectsOutputToContain("Repaired {$game->name}.")
        ->expectsOutputToContain('Repair complete: 1 repaired, 0 still invalid, 1 initially invalid.')
        ->assertSuccessful();

    $game->refresh();
    expect($game->screenshots[0]['optimized'])->toHaveKeys(['small', 'default', 'large'])
        ->and($game->screenshots[1]['optimized'])->toEqual($healthyVariants);

    foreach ($game->screenshots[0]['optimized'] as $variant) {
        expect(Storage::disk('public')->exists($variant['path']))->toBeTrue();
    }
});

test('repair images regenerates invalid custom screenshots and protects shared screenshot files', function () {
    $customUrl = 'https://img.itch.zone/custom-missing.png';
    $sharedVariants = repairImageVariants('screenshots/shared', ['small', 'default', 'large']);
    $thumbnailVariants = repairImageVariants('thumbnails/healthy', ['small', 'default']);
    repairStoreVariants($sharedVariants);
    repairStoreVariants($thumbnailVariants);

    $game = Game::factory()->create([
        'has_custom_page' => true,
        'thumb_url' => 'https://img.itch.zone/thumb.png',
        'screenshots' => [[
            'url' => 'https://img.itch.zone/shared.png',
            'optimized' => $sharedVariants,
        ]],
        'custom_screenshots' => [[
            'url' => $customUrl,
            'thumbnail_url' => $customUrl,
        ]],
        'optimized_thumbnails' => $thumbnailVariants,
    ]);

    $mock = new MockHandler([
        new Response(200, ['Content-Type' => 'image/png'], repairImagePayload()),
    ]);
    $service = new ImageProcessingService(
        new Client(['handler' => HandlerStack::create($mock)]),
        new ImageDownloadUrlValidator,
    );
    $this->app->instance(ImageProcessingService::class, $service);

    $this->artisan('games:repair-images', ['--game-id' => $game->id])
        ->expectsOutputToContain('custom screenshot 1: small: missing path metadata')
        ->expectsOutputToContain("Repaired {$game->name}.")
        ->assertSuccessful();

    $game->refresh();
    expect($game->custom_screenshots[0]['optimized'])->toHaveKeys(['small', 'default', 'large'])
        ->and($game->custom_screenshots[0]['thumbnail_url'])->toBe($customUrl);

    foreach ($game->custom_screenshots[0]['optimized'] as $variant) {
        expect(Storage::disk('public')->exists($variant['path']))->toBeTrue();
    }

    // Replacing itch.io screenshots must not delete files still referenced by custom_screenshots
    $game->update([
        'custom_screenshots' => $game->screenshots,
    ]);
    $extractor = app(ItchGameMetadataExtractor::class);
    $cleanup = new ReflectionMethod($extractor, 'cleanupRemovedScreenshots');
    $cleanup->invoke($extractor, $game, [[
        'url' => 'https://img.itch.zone/brand-new.png',
    ]]);

    foreach ($sharedVariants as $variant) {
        expect(Storage::disk('public')->exists($variant['path']))->toBeTrue();
    }
});

test('repair images requires a selector and validates quality', function () {
    $this->artisan('games:repair-images')
        ->expectsOutputToContain('You must provide either --game-id, --game-name, or --all option')
        ->assertFailed();

    $this->artisan('games:repair-images', ['--all' => true, '--quality' => 101])
        ->expectsOutputToContain('Quality must be between 0 and 100.')
        ->assertFailed();
});

/**
 * @param  array<int, string>  $variants
 * @return array<string, array<string, mixed>>
 */
function repairImageVariants(string $prefix, array $variants): array
{
    return collect($variants)->mapWithKeys(fn (string $variant): array => [
        $variant => [
            'path' => "{$prefix}_{$variant}.webp",
            'width' => 100,
            'height' => 100,
            'mime_type' => 'image/webp',
        ],
    ])->all();
}

/** @param array<string, array<string, mixed>> $variants */
function repairStoreVariants(array $variants): void
{
    foreach ($variants as $variant) {
        Storage::disk('public')->put($variant['path'], 'processed image');
    }
}

function repairImagePayload(): string
{
    $image = imagecreatetruecolor(800, 400);
    imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));

    ob_start();
    imagepng($image);
    imagedestroy($image);

    return (string) ob_get_clean();
}
