<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Support\FeatureFlags;
use Illuminate\Console\Command;

class ManageFeatureFlags extends Command
{
    protected $signature = 'features:manage
        {feature? : Feature flag name from config/features.php (omit to list all flags)}
        {--enable : Enable the feature globally, or for --user when provided}
        {--disable : Disable the feature globally, or for --user when provided}
        {--forget : Remove a per-user override (requires --user)}
        {--purge : Purge all stored global and per-user values, reverting to config default}
        {--user= : User ID or email address for per-user override}';

    protected $description = 'List or toggle Laravel Pennant feature flags globally or for specific users';

    public function handle(): int
    {
        $feature = $this->argument('feature');

        if ($feature === null) {
            return $this->listFlags();
        }

        $feature = (string) $feature;
        if (! FeatureFlags::exists($feature)) {
            $this->error("Unknown feature flag [{$feature}]. Register it in config/features.php first.");

            return self::FAILURE;
        }

        $enable = (bool) $this->option('enable');
        $disable = (bool) $this->option('disable');
        $forget = (bool) $this->option('forget');
        $purge = (bool) $this->option('purge');
        $userOption = $this->option('user');

        $actions = array_filter([$enable, $disable, $forget, $purge]);
        if (count($actions) === 0) {
            return $this->showFlag($feature);
        }

        if (count($actions) > 1) {
            $this->error('Specify only one action: --enable, --disable, --forget, or --purge.');

            return self::FAILURE;
        }

        if ($purge) {
            FeatureFlags::purge($feature);
            $this->info("Purged all stored values for [{$feature}]. It now uses its config default.");

            return self::SUCCESS;
        }

        if ($userOption !== null) {
            $user = $this->resolveUser((string) $userOption);
            if (! $user) {
                $this->error("User [{$userOption}] not found.");

                return self::FAILURE;
            }

            if ($enable) {
                FeatureFlags::activateForUser($feature, $user);
                $this->info("Enabled [{$feature}] for user #{$user->id} ({$user->name}).");
            } elseif ($disable) {
                FeatureFlags::deactivateForUser($feature, $user);
                $this->info("Disabled [{$feature}] for user #{$user->id} ({$user->name}).");
            } else {
                FeatureFlags::forgetForUser($feature, $user);
                $this->info("Removed [{$feature}] override for user #{$user->id} ({$user->name}).");
            }

            return self::SUCCESS;
        }

        if ($forget) {
            $this->error('--forget requires --user=<id|email>. Use --purge to reset global and user state.');

            return self::FAILURE;
        }

        if ($enable) {
            FeatureFlags::activateGlobally($feature);
            $this->info("Enabled [{$feature}] globally.");
        } else {
            FeatureFlags::deactivateGlobally($feature);
            $this->info("Disabled [{$feature}] globally.");
        }

        return self::SUCCESS;
    }

    private function listFlags(): int
    {
        $definitions = FeatureFlags::definitions();
        if ($definitions === []) {
            $this->info('No feature flags are registered in config/features.php.');

            return self::SUCCESS;
        }

        $rows = [];
        foreach ($definitions as $name => $definition) {
            $overrides = FeatureFlags::userOverrides($name);
            $rows[] = [
                $name,
                $definition['label'],
                FeatureFlags::globalActive($name) ? 'enabled' : 'disabled',
                $definition['default'] ? 'true' : 'false',
                $definition['shared_with_frontend'] ? 'yes' : 'no',
                count($overrides),
            ];
        }

        $this->table(
            ['Flag', 'Label', 'Global', 'Default', 'Frontend', 'User Overrides'],
            $rows
        );

        return self::SUCCESS;
    }

    private function showFlag(string $name): int
    {
        $definition = FeatureFlags::definitions()[$name];
        $overrides = FeatureFlags::userOverrides($name);

        $this->info("{$name} — {$definition['label']}");
        if ($definition['description'] !== '') {
            $this->line($definition['description']);
        }
        $this->line('Global state: ' . (FeatureFlags::globalActive($name) ? 'enabled' : 'disabled'));
        $this->line('Config default: ' . ($definition['default'] ? 'true' : 'false'));

        if ($overrides !== []) {
            $this->table(
                ['User ID', 'Name', 'Email', 'State'],
                array_map(
                    static fn (array $row): array => [
                        $row['user_id'],
                        $row['name'],
                        $row['email'] ?? '—',
                        $row['active'] ? 'enabled' : 'disabled',
                    ],
                    $overrides
                )
            );
        }

        return self::SUCCESS;
    }

    private function resolveUser(string $identifier): ?User
    {
        if (ctype_digit($identifier)) {
            return User::find((int) $identifier);
        }

        return User::where('email', $identifier)->first();
    }
}
