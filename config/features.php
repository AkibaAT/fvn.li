<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Feature Flags Registry
    |--------------------------------------------------------------------------
    |
    | Declare work-in-progress or gradually rolled out features here. Each flag
    | is backed by Laravel Pennant (database store) and supports both global
    | toggles and per-user overrides via:
    |
    |   - Admin panel: /admin/feature-flags
    |   - Artisan CLI: php artisan features:manage
    |   - Code:        Feature::for($user)->active('flag-name')
    |                  FeatureFlags::active('flag-name', $user)
    |
    | Note on public edge caching: for unauthenticated requests on shared
    | cacheable pages, only the global scope (`null`) is evaluated so cached
    | responses never leak per-user overrides.
    |
    | Example flag entry:
    |
    |   'my-wip-feature' => [
    |       'label' => 'My WIP Feature',
    |       'description' => 'Short explanation of what this flag gates.',
    |       'default' => false,
    |       'shared_with_frontend' => true,
    |   ],
    |
    */

    'flags' => [
        // Register new feature flags here as you build work-in-progress features.
    ],
];
