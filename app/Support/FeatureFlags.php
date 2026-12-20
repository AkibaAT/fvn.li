<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Laravel\Pennant\Feature;

/**
 * Central registry and helper for Laravel Pennant feature flags.
 *
 * Resolution hierarchy:
 *  1. Per-user stored Pennant value (when an authenticated User scope is checked)
 *  2. Global stored Pennant value (`Feature::for(null)`)
 *  3. Configured default in `config/features.php`
 *
 * Unauthenticated requests evaluate only the global scope (`null`), keeping
 * cookie-free shared-cacheable public pages safe for CDN edge caching.
 */
class FeatureFlags
{
    private const string NULL_SCOPE = '__laravel_null';

    /** @var array<string, bool|null> */
    private static array $overrideCache = [];

    /**
     * Register all configured feature flags with Laravel Pennant.
     */
    public static function register(): void
    {
        foreach (self::definitions() as $name => $definition) {
            $default = $definition['default'];

            Feature::define($name, static function (?User $user) use ($name, $default): bool {
                if ($user === null) {
                    return $default;
                }

                return Feature::for(null)->active($name);
            });
        }
    }

    /**
     * @return array<string, array{label: string, description: string, default: bool, shared_with_frontend: bool}>
     */
    public static function definitions(): array
    {
        $flags = Config::get('features.flags', []);
        if (! is_array($flags)) {
            return [];
        }

        $normalized = [];
        foreach ($flags as $name => $config) {
            if (! is_string($name) || $name === '' || ! is_array($config)) {
                continue;
            }

            $normalized[$name] = [
                'label' => (string) ($config['label'] ?? $name),
                'description' => (string) ($config['description'] ?? ''),
                'default' => (bool) ($config['default'] ?? false),
                'shared_with_frontend' => (bool) ($config['shared_with_frontend'] ?? true),
            ];
        }

        return $normalized;
    }

    public static function exists(string $name): bool
    {
        return array_key_exists($name, self::definitions());
    }

    public static function active(string $name, ?User $user = null): bool
    {
        if (! self::exists($name)) {
            return false;
        }

        if ($user !== null) {
            $override = self::storedUserOverride($name, $user);
            if ($override !== null) {
                return $override;
            }
        }

        return Feature::for(null)->active($name);
    }

    public static function globalActive(string $name): bool
    {
        if (! self::exists($name)) {
            return false;
        }

        return Feature::for(null)->active($name);
    }

    /**
     * Feature flags to expose to Inertia pages for the given viewer.
     *
     * @return array<string, bool>
     */
    public static function forFrontend(?User $user = null): array
    {
        $definitions = self::definitions();
        if ($definitions === []) {
            return [];
        }

        $shared = [];
        foreach ($definitions as $name => $definition) {
            if (! $definition['shared_with_frontend']) {
                continue;
            }

            $shared[$name] = self::active($name, $user);
        }

        return $shared;
    }

    public static function activateGlobally(string $name): void
    {
        self::assertDefined($name);

        Feature::for(null)->activate($name);
        self::flushLocalCache();
    }

    public static function deactivateGlobally(string $name): void
    {
        self::assertDefined($name);

        Feature::for(null)->deactivate($name);
        self::flushLocalCache();
    }

    public static function activateForUser(string $name, User $user): void
    {
        self::assertDefined($name);

        Feature::for($user)->activate($name);
        self::flushLocalCache();
    }

    public static function deactivateForUser(string $name, User $user): void
    {
        self::assertDefined($name);

        Feature::for($user)->deactivate($name);
        self::flushLocalCache();
    }

    public static function forgetForUser(string $name, User $user): void
    {
        self::assertDefined($name);

        Feature::for($user)->forget($name);
        self::flushLocalCache();
    }

    public static function purge(string $name): void
    {
        self::assertDefined($name);

        Feature::purge($name);
        self::flushLocalCache();
    }

    public static function flushLocalCache(): void
    {
        self::$overrideCache = [];
        Feature::flushCache();
    }

    /**
     * List stored per-user overrides for a feature flag from the Pennant database table.
     *
     * @return array<int, array{user_id: int, name: string, email: ?string, active: bool}>
     */
    public static function userOverrides(string $name): array
    {
        $table = (string) Config::get('pennant.stores.database.table', 'features');
        $rows = DB::table($table)
            ->where('name', $name)
            ->where('scope', '!=', self::NULL_SCOPE)
            ->get(['scope', 'value']);

        $userIds = [];
        $statesByUserId = [];

        foreach ($rows as $row) {
            $scope = (string) $row->scope;
            if (! preg_match('/\|(\d+)$/', $scope, $matches)) {
                continue;
            }

            $userId = (int) $matches[1];
            $userIds[] = $userId;
            $statesByUserId[$userId] = json_decode((string) $row->value, true) === true;
        }

        if ($userIds === []) {
            return [];
        }

        $users = User::whereIn('id', $userIds)
            ->orderBy('name')
            ->get(['id', 'name', 'email']);

        return $users->map(static fn (User $user): array => [
            'user_id' => (int) $user->id,
            'name' => (string) $user->name,
            'email' => $user->email,
            'active' => $statesByUserId[(int) $user->id] ?? false,
        ])->values()->all();
    }

    private static function storedUserOverride(string $name, User $user): ?bool
    {
        $scope = Feature::serializeScope($user);
        $cacheKey = $name . '|' . $scope;

        if (array_key_exists($cacheKey, self::$overrideCache)) {
            return self::$overrideCache[$cacheKey];
        }

        $table = (string) Config::get('pennant.stores.database.table', 'features');
        $raw = DB::table($table)
            ->where('name', $name)
            ->where('scope', $scope)
            ->value('value');

        if ($raw === null) {
            return self::$overrideCache[$cacheKey] = null;
        }

        return self::$overrideCache[$cacheKey] = (json_decode((string) $raw, true) === true);
    }

    private static function assertDefined(string $name): void
    {
        if (! self::exists($name)) {
            throw new InvalidArgumentException("Unknown feature flag [{$name}]. Register it in config/features.php first.");
        }
    }
}
