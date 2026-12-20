<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Models\User;
use App\Support\FeatureFlags as FeatureFlagRegistry;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

class FeatureFlags extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-flag';

    protected static string|UnitEnum|null $navigationGroup = 'System';

    protected static ?string $navigationLabel = 'Feature Flags';

    protected static ?int $navigationSort = 90;

    protected static ?string $title = 'Feature Flags';

    protected static ?string $slug = 'feature-flags';

    protected string $view = 'filament.pages.feature-flags';

    /** @var array<string, string> */
    public array $userInputs = [];

    /**
     * @return array<int, array{
     *     name: string,
     *     label: string,
     *     description: string,
     *     default: bool,
     *     shared_with_frontend: bool,
     *     global_active: bool,
     *     viewer_active: bool,
     *     overrides: array<int, array{user_id: int, name: string, email: ?string, active: bool}>
     * }>
     */
    public function getFlagsProperty(): array
    {
        /** @var User|null $viewer */
        $viewer = Auth::user();
        $result = [];

        foreach (FeatureFlagRegistry::definitions() as $name => $definition) {
            $result[] = [
                'name' => $name,
                'label' => $definition['label'],
                'description' => $definition['description'],
                'default' => $definition['default'],
                'shared_with_frontend' => $definition['shared_with_frontend'],
                'global_active' => FeatureFlagRegistry::globalActive($name),
                'viewer_active' => FeatureFlagRegistry::active($name, $viewer),
                'overrides' => FeatureFlagRegistry::userOverrides($name),
            ];
        }

        return $result;
    }

    public function toggleGlobal(string $name): void
    {
        if (! FeatureFlagRegistry::exists($name)) {
            return;
        }

        if (FeatureFlagRegistry::globalActive($name)) {
            FeatureFlagRegistry::deactivateGlobally($name);
            $state = 'disabled';
        } else {
            FeatureFlagRegistry::activateGlobally($name);
            $state = 'enabled';
        }

        Notification::make()
            ->title("Feature [{$name}] {$state} globally")
            ->success()
            ->send();
    }

    public function toggleForSelf(string $name): void
    {
        /** @var User|null $viewer */
        $viewer = Auth::user();
        if (! $viewer || ! FeatureFlagRegistry::exists($name)) {
            return;
        }

        if (FeatureFlagRegistry::active($name, $viewer)) {
            FeatureFlagRegistry::deactivateForUser($name, $viewer);
            $state = 'disabled';
        } else {
            FeatureFlagRegistry::activateForUser($name, $viewer);
            $state = 'enabled';
        }

        Notification::make()
            ->title("Feature [{$name}] {$state} for your account")
            ->success()
            ->send();
    }

    public function setUserOverride(string $name, bool $enable): void
    {
        if (! FeatureFlagRegistry::exists($name)) {
            return;
        }

        $identifier = trim((string) ($this->userInputs[$name] ?? ''));
        if ($identifier === '') {
            Notification::make()
                ->title('Enter a user ID or email address')
                ->warning()
                ->send();

            return;
        }

        $user = ctype_digit($identifier)
            ? User::find((int) $identifier)
            : User::where('email', $identifier)->first();

        if (! $user) {
            Notification::make()
                ->title("User [{$identifier}] not found")
                ->danger()
                ->send();

            return;
        }

        if ($enable) {
            FeatureFlagRegistry::activateForUser($name, $user);
        } else {
            FeatureFlagRegistry::deactivateForUser($name, $user);
        }

        $this->userInputs[$name] = '';

        Notification::make()
            ->title('Feature [' . $name . '] ' . ($enable ? 'enabled' : 'disabled') . " for {$user->name}")
            ->success()
            ->send();
    }

    public function forgetUserOverride(string $name, int $userId): void
    {
        if (! FeatureFlagRegistry::exists($name)) {
            return;
        }

        $user = User::find($userId);
        if (! $user) {
            return;
        }

        FeatureFlagRegistry::forgetForUser($name, $user);

        Notification::make()
            ->title("Removed override on [{$name}] for {$user->name}")
            ->success()
            ->send();
    }

    public function purgeFlag(string $name): void
    {
        if (! FeatureFlagRegistry::exists($name)) {
            return;
        }

        FeatureFlagRegistry::purge($name);

        Notification::make()
            ->title("Reset [{$name}] to config default")
            ->success()
            ->send();
    }
}
