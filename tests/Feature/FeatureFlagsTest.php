<?php

declare(strict_types=1);

use App\Filament\Pages\FeatureFlags as FeatureFlagsAdminPage;
use App\Models\User;
use App\Support\FeatureFlags;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    config()->set('features.flags', [
        'beta-widget' => [
            'label' => 'Beta Widget',
            'description' => 'Experimental widget for testing.',
            'default' => false,
            'shared_with_frontend' => true,
        ],
        'internal-job' => [
            'label' => 'Internal Job',
            'description' => 'Backend-only flag.',
            'default' => true,
            'shared_with_frontend' => false,
        ],
    ]);

    FeatureFlags::flushLocalCache();
    FeatureFlags::register();
});

it('resolves defaults, global toggles, and per-user overrides without leaking to guests', function () {
    $alice = User::factory()->create();
    $bob = User::factory()->create();

    // Default state
    expect(FeatureFlags::active('beta-widget'))->toBeFalse()
        ->and(FeatureFlags::active('beta-widget', $alice))->toBeFalse()
        ->and(FeatureFlags::active('internal-job'))->toBeTrue()
        ->and(FeatureFlags::forFrontend(null))->toBe(['beta-widget' => false]);

    // Enable for a single user: guests and other users stay disabled
    FeatureFlags::activateForUser('beta-widget', $alice);

    expect(FeatureFlags::active('beta-widget', $alice))->toBeTrue()
        ->and(FeatureFlags::active('beta-widget', $bob))->toBeFalse()
        ->and(FeatureFlags::active('beta-widget', null))->toBeFalse()
        ->and(FeatureFlags::forFrontend($alice))->toBe(['beta-widget' => true])
        ->and(FeatureFlags::forFrontend(null))->toBe(['beta-widget' => false]);

    // Enable globally: guests and Bob inherit global state
    FeatureFlags::activateGlobally('beta-widget');

    expect(FeatureFlags::active('beta-widget', null))->toBeTrue()
        ->and(FeatureFlags::active('beta-widget', $bob))->toBeTrue();

    // Explicit per-user disable overrides global enable
    FeatureFlags::deactivateForUser('beta-widget', $bob);
    expect(FeatureFlags::active('beta-widget', $bob))->toBeFalse()
        ->and(FeatureFlags::active('beta-widget', null))->toBeTrue();

    // Forgetting Bob's override reverts Bob to the global state
    FeatureFlags::forgetForUser('beta-widget', $bob);
    expect(FeatureFlags::active('beta-widget', $bob))->toBeTrue();

    // Purging resets both global and user overrides back to config default
    FeatureFlags::purge('beta-widget');
    expect(FeatureFlags::active('beta-widget', null))->toBeFalse()
        ->and(FeatureFlags::active('beta-widget', $alice))->toBeFalse();
});

it('manages feature flags via the features:manage artisan command', function () {
    $user = User::factory()->create(['email' => 'tester@example.com']);

    $this->artisan('features:manage')->assertExitCode(0);

    $this->artisan('features:manage', ['feature' => 'beta-widget', '--enable' => true, '--user' => 'tester@example.com'])
        ->assertExitCode(0);
    expect(FeatureFlags::active('beta-widget', $user))->toBeTrue()
        ->and(FeatureFlags::globalActive('beta-widget'))->toBeFalse();

    $this->artisan('features:manage', ['feature' => 'beta-widget', '--enable' => true])
        ->assertExitCode(0);
    expect(FeatureFlags::globalActive('beta-widget'))->toBeTrue();

    $this->artisan('features:manage', ['feature' => 'beta-widget', '--forget' => true, '--user' => (string) $user->id])
        ->assertExitCode(0);
    expect(FeatureFlags::userOverrides('beta-widget'))->toBe([]);

    $this->artisan('features:manage', ['feature' => 'beta-widget', '--purge' => true])
        ->assertExitCode(0);
    expect(FeatureFlags::globalActive('beta-widget'))->toBeFalse();

    $this->artisan('features:manage', ['feature' => 'unknown-flag', '--enable' => true])
        ->assertExitCode(1);
});

it('allows admins to toggle feature flags globally and per-user through the Filament page', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $member = User::factory()->create(['email' => 'member@example.com']);

    $this->actingAs($admin);

    $page = new FeatureFlagsAdminPage;
    $page->toggleForSelf('beta-widget');
    expect(FeatureFlags::active('beta-widget', $admin))->toBeTrue()
        ->and(FeatureFlags::globalActive('beta-widget'))->toBeFalse();

    $page->toggleGlobal('beta-widget');
    expect(FeatureFlags::globalActive('beta-widget'))->toBeTrue();

    $page->userInputs['beta-widget'] = 'member@example.com';
    $page->setUserOverride('beta-widget', false);
    expect(FeatureFlags::active('beta-widget', $member))->toBeFalse()
        ->and($page->userInputs['beta-widget'])->toBe('');

    $page->forgetUserOverride('beta-widget', $member->id);
    expect(FeatureFlags::active('beta-widget', $member))->toBeTrue();

    $page->purgeFlag('beta-widget');
    expect(FeatureFlags::globalActive('beta-widget'))->toBeFalse();
});
