<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Game;
use App\Services\ItchAuthService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class RetryGameStats extends Command
{
    protected $signature = 'games:retry-stats';

    protected $description = 'Retry incomplete statistics for eligible current itch.io versions';

    public function handle(ItchAuthService $auth): int
    {
        $games = Game::query()->fromItchio()
            ->where('is_visible', true)
            ->where('is_paid', false)
            ->where('is_stats_extraction_disabled', false)
            ->where(fn ($query) => $query->whereNull('game_engine')->orWhereIn('game_engine', ['', 'unknown', "Ren'Py"]))
            ->whereHas('latestVersion', fn ($query) => $query->where('version', '!=', 'Unknown')->dueForStatsExtraction())
            ->with('latestVersion')
            ->orderBy('updated_at')
            ->limit(20)
            ->get();

        if ($games->isEmpty()) {
            return self::SUCCESS;
        }

        // Each failure below uses up one of five attempts.
        try {
            $auth->getClient();
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        foreach ($games as $game) {
            $version = $game->latestVersion;
            try {
                $game->refreshVersion();
                $game->save();
                $version->refresh();
                if ($version->is_latest && $version->newQuery()->whereKey($version->id)->dueForStatsExtraction()->exists()) {
                    $version->recordStatsFailure('The current version has no matching processable upload.');
                }
                if ($version->stats_error) {
                    $this->warn("{$game->name} {$version->version}: {$version->stats_error}");
                }
            } catch (Throwable $exception) {
                $version->refresh()->recordStatsFailure($exception->getMessage());
                Log::warning('Game statistics retry failed', ['game_version_id' => $version->id, 'error' => $exception->getMessage()]);
                $this->warn("{$game->name}: {$exception->getMessage()}");
            }
        }

        return self::SUCCESS;
    }
}
