<?php

declare(strict_types=1);

use App\Models\Game;
use App\Models\Rater;
use App\Models\Rating;
use App\Models\User;
use App\Services\SteamReviewImportService;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;

function banRaterCommandTestRating(array $attributes = []): Rating
{
    $game = $attributes['game'] ?? Game::factory()->create([
        'name' => 'Rated Game',
        'is_visible' => true,
        'url' => ['itch_io' => 'https://example.itch.io/rated-game'],
    ]);
    unset($attributes['game']);

    return Rating::create(array_merge([
        'event_id' => fake()->unique()->numberBetween(10000, 999999),
        'game_id' => $game->id,
        'rating' => 1,
        'review' => 'Spammy shadow-banned review.',
        'is_visible' => true,
        'is_moderation_hidden' => false,
        'is_reviewed' => true,
        'has_spoilers' => false,
        'source_platform' => 'itch_io',
        'published_at' => now(),
    ], $attributes));
}

it('bans a rater by id, hides visible and historical ratings, and updates game rating stats', function () {
    $game = Game::factory()->create([
        'name' => 'Target VN',
        'is_visible' => true,
        'url' => ['itch_io' => 'https://example.itch.io/target-vn'],
    ]);

    $otherRater = Rater::factory()->create([
        'name' => 'Legit Reviewer',
        'external_platform' => 'itch_io',
    ]);
    $badRater = Rater::factory()->create([
        'itch_id' => 424242,
        'name' => 'Shadow Banned',
        'external_platform' => 'itch_io',
        'is_review_banned' => false,
    ]);
    $badRater->username = 'shadow_banned';
    $badRater->save();

    $legitRating = banRaterCommandTestRating([
        'game' => $game,
        'rater_id' => $otherRater->id,
        'rating' => 5,
    ]);
    $visibleBadRating = banRaterCommandTestRating([
        'game' => $game,
        'rater_id' => $badRater->id,
        'rating' => 1,
        'is_visible' => true,
        'is_moderation_hidden' => false,
    ]);
    $historicalBadRating = banRaterCommandTestRating([
        'game' => $game,
        'rater_id' => $badRater->id,
        'rating' => 2,
        'is_visible' => false,
        'is_moderation_hidden' => false,
    ]);

    $game->refresh();
    expect($game->rating_count)->toBe(2)
        ->and((float) $game->rating_score)->toBe(3.0);

    $this->artisan('rater:ban', ['rater_id' => (string) $badRater->id])
        ->expectsOutputToContain("Rater #{$badRater->id}: Shadow Banned (@shadow_banned)")
        ->expectsOutputToContain('Reviewer banned. Hidden 2 rating(s) (1 visible, 1 historical)')
        ->assertExitCode(0);

    expect($badRater->refresh()->is_review_banned)->toBeTrue()
        ->and($visibleBadRating->refresh()->is_visible)->toBeFalse()
        ->and($visibleBadRating->is_moderation_hidden)->toBeTrue()
        ->and($historicalBadRating->refresh()->is_visible)->toBeFalse()
        ->and($historicalBadRating->is_moderation_hidden)->toBeTrue()
        ->and($legitRating->refresh()->is_visible)->toBeTrue()
        ->and($legitRating->is_moderation_hidden)->toBeFalse()
        ->and($game->refresh()->rating_count)->toBe(1)
        ->and((float) $game->rating_score)->toBe(5.0);
});

it('supports lookup by itch-id, username (case-insensitive), and steam-id', function () {
    $itchRater = Rater::factory()->create([
        'itch_id' => 777888,
        'name' => 'Itch Troll',
        'external_platform' => 'itch_io',
    ]);
    $itchRater->username = 'ItchTroll';
    $itchRater->save();

    $steamRater = Rater::factory()->create([
        'itch_id' => null,
        'steam_id' => '76561198000000123',
        'name' => 'Steam Troll',
        'external_platform' => 'steam',
    ]);

    $this->artisan('rater:ban', ['--itch-id' => '777888'])
        ->assertExitCode(0);
    expect($itchRater->refresh()->is_review_banned)->toBeTrue();

    $this->artisan('rater:ban', ['--username' => 'itchtroll', '--unban' => true])
        ->expectsOutputToContain('Reviewer unbanned.')
        ->assertExitCode(0);
    expect($itchRater->refresh()->is_review_banned)->toBeFalse();

    $this->artisan('rater:ban', ['--steam-id' => '76561198000000123'])
        ->assertExitCode(0);
    expect($steamRater->refresh()->is_review_banned)->toBeTrue();
});

it('bans linked user and raters together and hides both native and imported ratings', function () {
    $user = User::factory()->create([
        'name' => 'Linked Reviewer',
        'email' => 'linked@example.test',
        'is_review_banned' => false,
    ]);
    $rater = Rater::factory()->create([
        'itch_id' => 919191,
        'name' => 'Linked Itch',
        'external_platform' => 'itch_io',
        'user_id' => $user->id,
        'is_review_banned' => false,
    ]);

    $importedRating = banRaterCommandTestRating([
        'rater_id' => $rater->id,
        'user_id' => null,
        'source_platform' => 'itch_io',
    ]);
    $nativeRating = banRaterCommandTestRating([
        'rater_id' => null,
        'user_id' => $user->id,
        'event_id' => null,
        'source_platform' => 'fvn_li',
    ]);

    $this->artisan('rater:ban', ['--user' => 'LINKED@example.test'])
        ->expectsOutputToContain("Rater #{$rater->id}:")
        ->expectsOutputToContain("User #{$user->id}:")
        ->expectsOutputToContain('Hidden 2 rating(s) (2 visible, 0 historical)')
        ->assertExitCode(0);

    expect($user->refresh()->is_review_banned)->toBeTrue()
        ->and($rater->refresh()->is_review_banned)->toBeTrue()
        ->and($importedRating->refresh()->is_visible)->toBeFalse()
        ->and($importedRating->is_moderation_hidden)->toBeTrue()
        ->and($nativeRating->refresh()->is_visible)->toBeFalse()
        ->and($nativeRating->is_moderation_hidden)->toBeTrue();

    // Unbanning clears the ban flags without restoring previously hidden reviews
    $this->artisan('rater:ban', ['rater_id' => (string) $rater->id, '--unban' => true])
        ->assertExitCode(0);

    expect($user->refresh()->is_review_banned)->toBeFalse()
        ->and($rater->refresh()->is_review_banned)->toBeFalse()
        ->and($importedRating->refresh()->is_visible)->toBeFalse()
        ->and($nativeRating->refresh()->is_visible)->toBeFalse();
});

it('previews changes without modifying database when --dry-run is set', function () {
    $rater = Rater::factory()->create([
        'itch_id' => 555111,
        'name' => 'Dry Run Rater',
        'external_platform' => 'itch_io',
        'is_review_banned' => false,
    ]);
    $rating = banRaterCommandTestRating(['rater_id' => $rater->id]);

    $this->artisan('rater:ban', ['rater_id' => (string) $rater->id, '--dry-run' => true])
        ->expectsOutputToContain('[Dry run] Would ban reviewer and hide 1 rating(s) (1 visible, 0 historical).')
        ->assertExitCode(0);

    expect($rater->refresh()->is_review_banned)->toBeFalse()
        ->and($rating->refresh()->is_visible)->toBeTrue()
        ->and($rating->is_moderation_hidden)->toBeFalse();
});

it('validates target selectors and reports missing or ambiguous targets', function () {
    $this->artisan('rater:ban')
        ->expectsOutputToContain('Provide a rater_id or one of --itch-id, --username, --steam-id, or --user.')
        ->assertExitCode(1);

    $this->artisan('rater:ban', ['rater_id' => '1', '--itch-id' => '2'])
        ->expectsOutputToContain('Specify only one target selector at a time.')
        ->assertExitCode(1);

    $this->artisan('rater:ban', ['rater_id' => 'not-a-number'])
        ->expectsOutputToContain("Invalid rater_id: 'not-a-number' must be a positive integer.")
        ->assertExitCode(1);

    $this->artisan('rater:ban', ['rater_id' => '999999'])
        ->expectsOutputToContain('Rater with id 999999 not found.')
        ->assertExitCode(1);

    $first = Rater::factory()->create(['name' => 'Dup One', 'external_platform' => 'itch_io']);
    $first->username = 'duplicate_user';
    $first->save();

    $second = Rater::factory()->create(['name' => 'Dup Two', 'external_platform' => 'itch_io']);
    $second->username = 'duplicate_user';
    $second->save();

    $this->artisan('rater:ban', ['--username' => 'duplicate_user'])
        ->expectsOutputToContain("Multiple raters matched username 'duplicate_user'")
        ->assertExitCode(1);
});

it('auto-hides newly imported steam reviews from a banned rater', function () {
    $game = Game::factory()->create([
        'name' => 'Steam Game',
        'platform' => 'steam',
        'steam_app_id' => 123456,
        'is_visible' => true,
        'url' => ['steam' => 'https://store.steampowered.com/app/123456/'],
    ]);

    $bannedRater = Rater::factory()->create([
        'itch_id' => null,
        'steam_id' => '76561198000009999',
        'name' => 'Banned Steam Reviewer',
        'external_platform' => 'steam',
        'is_review_banned' => true,
    ]);

    $mock = new MockHandler([
        new Response(200, [], json_encode([
            'response' => [
                'success' => 1,
                'cursor' => null,
                'reviews' => [
                    [
                        'recommendationid' => '987654321',
                        'language' => 'english',
                        'review' => 'Future review from banned Steam rater',
                        'voted_up' => false,
                        'timestamp_created' => now()->timestamp,
                        'timestamp_updated' => now()->timestamp,
                        'author' => [
                            'steamid' => $bannedRater->steam_id,
                        ],
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR)),
    ]);

    $service = new SteamReviewImportService;
    $property = new ReflectionProperty($service, 'client');
    $property->setValue($service, new Client(['handler' => HandlerStack::create($mock)]));

    $stats = $service->syncAllReviews($game);

    $imported = Rating::where('source_platform', 'steam')
        ->where('external_id', '987654321')
        ->first();

    expect($stats['imported'])->toBe(1)
        ->and($imported)->not->toBeNull()
        ->and($imported->is_visible)->toBeFalse()
        ->and($imported->is_moderation_hidden)->toBeTrue();
});
