<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Rater;
use App\Models\Rating;
use App\Models\User;
use App\Services\RatingStatsCacheService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class BanRater extends Command
{
    protected $signature = 'rater:ban
        {rater_id? : The FVN.li rater ID}
        {--itch-id= : Look up external rater by itch.io user ID}
        {--username= : Look up external rater by itch.io username}
        {--steam-id= : Look up external rater by SteamID64}
        {--user= : Look up FVN.li user by ID or email}
        {--unban : Unban the reviewer so future reviews/imports are visible again (previously hidden reviews stay hidden)}
        {--dry-run : Preview what would be changed without modifying the database}';

    protected $description = 'Ban or unban a reviewer (external rater or FVN.li user) and hide all their existing reviews';

    public function handle(): int
    {
        $resolved = $this->resolveTargets();
        if ($resolved === null) {
            return self::FAILURE;
        }

        /** @var Collection<int, Rater> $raters */
        $raters = $resolved['raters'];
        /** @var User|null $user */
        $user = $resolved['user'];

        $unban = (bool) $this->option('unban');
        $dryRun = (bool) $this->option('dry-run');

        $this->displayTargets($raters, $user);

        if ($unban) {
            return $this->handleUnban($raters, $user, $dryRun);
        }

        return $this->handleBan($raters, $user, $dryRun);
    }

    /**
     * @return array{raters: Collection<int, Rater>, user: ?User}|null
     */
    private function resolveTargets(): ?array
    {
        $selectors = array_filter([
            'rater_id' => $this->argument('rater_id'),
            '--itch-id' => $this->option('itch-id'),
            '--username' => $this->option('username'),
            '--steam-id' => $this->option('steam-id'),
            '--user' => $this->option('user'),
        ], static fn (mixed $value): bool => $value !== null && trim((string) $value) !== '');

        if ($selectors === []) {
            $this->error('Provide a rater_id or one of --itch-id, --username, --steam-id, or --user.');

            return null;
        }

        if (count($selectors) > 1) {
            $this->error('Specify only one target selector at a time.');

            return null;
        }

        $selector = array_key_first($selectors);
        $rawValue = trim((string) $selectors[$selector]);

        if ($selector === '--user') {
            $user = ctype_digit($rawValue)
                ? User::find((int) $rawValue)
                : User::whereRaw('LOWER(email) = ?', [mb_strtolower($rawValue)])->first();

            if (! $user) {
                $this->error("User '{$rawValue}' not found.");

                return null;
            }

            $raters = Rater::where('user_id', $user->id)->orderBy('id')->get();

            return ['raters' => $raters, 'user' => $user];
        }

        $rater = match ($selector) {
            'rater_id' => $this->findRaterByIntColumn('id', $rawValue, 'rater_id'),
            '--itch-id' => $this->findRaterByIntColumn('itch_id', $rawValue, '--itch-id'),
            '--steam-id' => $this->findRaterBySteamId($rawValue),
            '--username' => $this->findRaterByUsername($rawValue),
        };

        if (! $rater) {
            return null;
        }

        $user = $rater->user;
        $raters = $user
            ? Rater::where('user_id', $user->id)->orWhere('id', $rater->id)->orderBy('id')->get()
            : collect([$rater]);

        return ['raters' => $raters, 'user' => $user];
    }

    private function findRaterByIntColumn(string $column, string $rawValue, string $label): ?Rater
    {
        if (! ctype_digit($rawValue)) {
            $this->error("Invalid {$label}: '{$rawValue}' must be a positive integer.");

            return null;
        }

        $rater = Rater::with('user')->where($column, (int) $rawValue)->first();
        if (! $rater) {
            $this->error("Rater with {$column} {$rawValue} not found.");

            return null;
        }

        return $rater;
    }

    private function findRaterBySteamId(string $steamId): ?Rater
    {
        $rater = Rater::with('user')->where('steam_id', $steamId)->first();
        if (! $rater) {
            $this->error("Rater with steam_id '{$steamId}' not found.");

            return null;
        }

        return $rater;
    }

    private function findRaterByUsername(string $username): ?Rater
    {
        $matches = Rater::with('user')
            ->whereRaw('LOWER(username) = ?', [mb_strtolower($username)])
            ->orderBy('id')
            ->get();

        if ($matches->isEmpty()) {
            $this->error("Rater with username '{$username}' not found.");

            return null;
        }

        if ($matches->count() > 1) {
            $this->error("Multiple raters matched username '{$username}'. Re-run with a specific rater_id:");
            foreach ($matches as $match) {
                $platform = $match->external_platform ?? 'unknown';
                $this->line("  - rater_id={$match->id} name=\"{$match->name}\" platform={$platform} itch_id={$match->itch_id}");
            }

            return null;
        }

        return $matches->first();
    }

    /**
     * @param  Collection<int, Rater>  $raters
     */
    private function displayTargets(Collection $raters, ?User $user): void
    {
        foreach ($raters as $rater) {
            $platform = $rater->external_platform ?? 'unknown';
            $externalId = $rater->itch_id ? "itch_id={$rater->itch_id}" : ($rater->steam_id ? "steam_id={$rater->steam_id}" : 'no-external-id');
            $username = $rater->username ? " (@{$rater->username})" : '';
            $status = $rater->is_review_banned ? 'banned' : 'active';
            $this->line("Rater #{$rater->id}: {$rater->name}{$username} [{$platform}, {$externalId}, currently {$status}]");
        }

        if ($user) {
            $status = $user->is_review_banned ? 'banned' : 'active';
            $email = $user->email ? " <{$user->email}>" : '';
            $this->line("User #{$user->id}: {$user->name}{$email} [currently {$status}]");
        }
    }

    /**
     * @param  Collection<int, Rater>  $raters
     */
    private function handleBan(Collection $raters, ?User $user, bool $dryRun): int
    {
        $ratingsQuery = $this->unhiddenRatingsQuery($raters, $user);
        $visibleCount = (clone $ratingsQuery)->where('is_visible', true)->count();
        $totalToHide = (clone $ratingsQuery)->count();
        $historicalCount = $totalToHide - $visibleCount;

        if ($dryRun) {
            $this->info("[Dry run] Would ban reviewer and hide {$totalToHide} rating(s) ({$visibleCount} visible, {$historicalCount} historical).");

            return self::SUCCESS;
        }

        foreach ($raters as $rater) {
            if (! $rater->is_review_banned) {
                $rater->is_review_banned = true;
                $rater->save();
            }
        }

        if ($user && ! $user->is_review_banned) {
            $user->is_review_banned = true;
            $user->save();
        }

        $hiddenCount = 0;
        $ratingsQuery->chunkById(100, function (Collection $ratings) use (&$hiddenCount): void {
            /** @var Rating $rating */
            foreach ($ratings as $rating) {
                $rating->update([
                    'is_visible' => false,
                    'is_moderation_hidden' => true,
                ]);
                $hiddenCount++;
            }
        });

        RatingStatsCacheService::clear();

        $this->info("Reviewer banned. Hidden {$hiddenCount} rating(s) ({$visibleCount} visible, {$historicalCount} historical); future reviews/imports will be auto-hidden.");

        return self::SUCCESS;
    }

    /**
     * @param  Collection<int, Rater>  $raters
     */
    private function handleUnban(Collection $raters, ?User $user, bool $dryRun): int
    {
        if ($dryRun) {
            $this->info('[Dry run] Would unban reviewer. Previously hidden reviews would remain hidden.');

            return self::SUCCESS;
        }

        foreach ($raters as $rater) {
            if ($rater->is_review_banned) {
                $rater->is_review_banned = false;
                $rater->save();
            }
        }

        if ($user && $user->is_review_banned) {
            $user->is_review_banned = false;
            $user->save();
        }

        $this->info('Reviewer unbanned. Future reviews/imports will be visible again; previously hidden reviews were not restored.');

        return self::SUCCESS;
    }

    /**
     * @param  Collection<int, Rater>  $raters
     * @return Builder<Rating>
     */
    private function unhiddenRatingsQuery(Collection $raters, ?User $user): Builder
    {
        $raterIds = $raters->pluck('id')->all();
        $userId = $user?->id;

        return Rating::query()
            ->where(function (Builder $query) use ($raterIds, $userId): void {
                if ($userId !== null) {
                    $query->where('user_id', $userId);
                }

                if ($raterIds !== []) {
                    if ($userId !== null) {
                        $query->orWhereIn('rater_id', $raterIds);
                    } else {
                        $query->whereIn('rater_id', $raterIds);
                    }
                }
            })
            ->where(function (Builder $query): void {
                $query->where('is_visible', true)
                    ->orWhere('is_moderation_hidden', false);
            });
    }
}
