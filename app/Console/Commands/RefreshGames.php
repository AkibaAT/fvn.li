<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Traits\SelectsGames;
use App\Models\Game;
use App\Models\GameVersion;
use App\Models\ProcessedEvent;
use App\Services\GameArchiveService;
use App\Services\GameDataSyncService;
use App\Services\ItchHttpClientService;
use Carbon\Carbon;
use Exception;
use Illuminate\Console\Command;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Throwable;

class RefreshGames extends Command
{
    use SelectsGames;

    protected $signature = 'games:refresh
        {--game-id= : ID of the specific game to refresh}
        {--game-name= : Name (or part of name) of the game(s) to refresh}
        {--all : Refresh all visible games}
        {--sort=updated_at : Sort games by field (id, name, created_at, updated_at)}
        {--update-version : Refresh version information}
        {--update-info : Refresh base game information}
        {--update-metadata : Refresh metadata (tags, ratings, descriptions, screenshots, game jams)}
        {--force : Include abandoned/canceled games and reprocess existing version stats}
        {--max-retries=3 : Maximum number of retries for rate-limited requests}
        {--retry-cooldown=30 : Base cooldown time in seconds between retries (increases with each retry)}';

    protected $description = 'Refresh game information from itch.io for specific games or all visible games';

    public function __construct()
    {
        parent::__construct();
    }

    /**
     * @throws BindingResolutionException
     */
    public function handle(): int
    {
        Config::set('scout.queue', false);

        $force = $this->option('force');
        $refreshAll = $this->option('all');

        if (! $this->option('update-version') && ! $this->option('update-info') && ! $this->option('update-metadata')) {
            $this->error('No refresh options selected. Please use at least one of: --update-version, --update-info, --update-metadata');

            return 1;
        }

        if (! $this->validateGameSelectionOptions()) {
            return 1;
        }

        // Display refresh options
        if ($refreshAll) {
            $this->info('Starting refresh for all visible games');
        } elseif ($this->option('game-id')) {
            $this->info("Starting refresh for game with ID: {$this->option('game-id')}");
        } elseif ($this->option('game-name')) {
            $this->info("Starting refresh for games matching name: \"{$this->option('game-name')}\"");
        }

        $this->info('Force mode: ' . ($force ? 'Yes' : 'No'));
        $this->info('Options selected:');
        $this->info('- Version: ' . ($this->option('update-version') ? 'Yes' : 'No'));
        $this->info('- Base Info: ' . ($this->option('update-info') ? 'Yes' : 'No'));
        $this->info('- Metadata: ' . ($this->option('update-metadata') ? 'Yes' : 'No'));
        $this->info('Retry settings:');
        $this->info('- Max retries: ' . $this->option('max-retries'));
        $this->info('- Base cooldown: ' . $this->option('retry-cooldown') . ' seconds');

        $query = Game::query()
            ->fromItchio()
            ->where('is_visible', true);

        $this->applyGameSelectionFilters($query);
        $query->when($this->option('all'), fn ($query) => $query->whereNull('delisted_at'));

        // Unless forced, exclude abandoned/canceled games
        if (! $force) {
            $query->whereNotIn('status', ['Abandoned', 'Canceled']);
        }

        $sortField = $this->option('sort');
        $allowedSortFields = ['id', 'name', 'created_at', 'updated_at'];

        if (in_array($sortField, $allowedSortFields, true)) {
            $query->orderBy($sortField);
            $this->info("Sorting by {$sortField}");
        } else {
            $this->warn("Invalid sort field: {$sortField}. Using 'updated_at' instead.");
            $query->orderBy('updated_at');
        }

        $this->info('Executing database query...');
        $games = $query->get();

        // Display selected games
        $this->displaySelectedGames($games);

        if ($games->isEmpty()) {
            return 1;
        }

        // Configure the ItchHttpClientService with the command options
        $itchClient = App::make(ItchHttpClientService::class);
        $itchClient->setMaxRetries((int) $this->option('max-retries'));
        $itchClient->setBaseCooldown((int) $this->option('retry-cooldown'));
        $this->info('ItchHttpClientService configured successfully');
        $syncService = App::make(GameDataSyncService::class)
            ->setProgressReporter(fn (string $message) => $this->line($message));

        $hadErrors = false;

        foreach ($games as $game) {
            $this->info("\nProcessing game: {$game->name}");
            try {
                $game->error = null;
                $originalThumbUrl = $game->thumb_url;
                $originalScreenshots = $game->screenshots;
                $previousPageUpdatedAt = $game->itch_page_updated_at?->copy();
                /** @var GameVersion|null $previousLatestVersion */
                $previousLatestVersion = $game->latestVersion;
                $autoTriggeredByPageUpdate = false;
                $pendingPageUpdatedAt = null;

                $needsVersionRefresh = $this->option('update-version');
                if (! $needsVersionRefresh && ($this->option('update-metadata') || $this->option('update-info'))) {
                    // Auto-enable version refresh if game has no latest version
                    if (! $game->latestVersion) {
                        $needsVersionRefresh = true;
                        $this->info('Auto-enabling version refresh (game has no version)');
                    }
                }

                // Refresh base info if requested
                if ($this->option('update-info')) {
                    $this->info('Refreshing base info...');

                    $itchClient->executeWithRetry(
                        function () use ($game, $syncService) {
                            $syncService->refreshBaseInfo($game);
                            $game->save();
                        },
                        'Base info',
                        fn (string $op) => $this->info("  {$op} updated successfully"),
                        fn (string $op, string $error) => $this->error("  Error updating {$op}: {$error}")
                    );

                    $this->info('  Waiting 10 seconds for rate limiting...');
                    Sleep::for(10)->seconds();
                }

                // Refresh metadata if requested
                if ($this->option('update-metadata')) {
                    $this->info('Refreshing metadata (tags, ratings, descriptions, screenshots, game jams)...');

                    $itchClient->executeWithRetry(
                        function () use (
                            $game,
                            $originalThumbUrl,
                            $originalScreenshots,
                            $syncService,
                            $previousPageUpdatedAt,
                            $previousLatestVersion,
                            &$needsVersionRefresh,
                            &$autoTriggeredByPageUpdate,
                            &$pendingPageUpdatedAt
                        ) {
                            $syncService->refreshMetadata($game, $originalThumbUrl, $originalScreenshots);

                            $detectedPageUpdatedAt = $game->itch_page_updated_at?->copy();
                            if (! $needsVersionRefresh && ! $game->delisted_at && $detectedPageUpdatedAt !== null) {
                                if ($detectedPageUpdatedAt->gt(now()->subHours(2))) {
                                    $game->itch_page_updated_at = $previousPageUpdatedAt;
                                } elseif ($this->shouldRefreshVersionForPageUpdate($game, $previousPageUpdatedAt, $detectedPageUpdatedAt, $previousLatestVersion)) {
                                    $needsVersionRefresh = true;
                                    $autoTriggeredByPageUpdate = true;
                                    $pendingPageUpdatedAt = $detectedPageUpdatedAt;
                                    $game->itch_page_updated_at = $previousPageUpdatedAt;
                                }
                            }

                            $game->save();
                        },
                        'Metadata',
                        fn (string $op) => $this->info("  {$op} updated successfully"),
                        fn (string $op, string $error) => $this->error("  Error updating {$op}: {$error}")
                    );

                    if ($autoTriggeredByPageUpdate && $pendingPageUpdatedAt !== null) {
                        $this->info("Auto-enabling version refresh (itch.io page updated at {$pendingPageUpdatedAt->toDateTimeString()} UTC)");
                    }

                    $this->info('  Waiting 10 seconds for rate limiting...');
                    Sleep::for(10)->seconds();
                }

                // Refresh version if requested or auto-enabled
                if ($needsVersionRefresh) {
                    $this->info('Refreshing version information...');

                    $itchClient->executeWithRetry(
                        function () use ($game, $force, $syncService, $autoTriggeredByPageUpdate, $pendingPageUpdatedAt, $previousLatestVersion) {
                            $latestVersion = DB::transaction(function () use ($game, $force, $syncService, $autoTriggeredByPageUpdate, $pendingPageUpdatedAt, $previousLatestVersion) {
                                $syncService->refreshVersion($game, $force);
                                $game->save();

                                $latestVersion = $game->gameVersions()
                                    ->orderBy('published_at', 'desc')
                                    ->first();

                                if ($latestVersion) {
                                    $game->gameVersions()
                                        ->where('id', '!=', $latestVersion->id)
                                        ->update(['is_latest' => false]);
                                    $latestVersion->is_latest = true;
                                    $latestVersion->save();
                                }

                                if ($autoTriggeredByPageUpdate && $pendingPageUpdatedAt !== null) {
                                    $game->itch_page_updated_at = $pendingPageUpdatedAt;

                                    if ($latestVersion && $latestVersion->id !== $previousLatestVersion?->id && ! $game->is_feedless) {
                                        $publishedAt = $latestVersion->published_at;
                                        if ($publishedAt !== null
                                            && $publishedAt->lte(now()->subHours(2))
                                            && ProcessedEvent::query()->where('created_at', '>=', $publishedAt->copy()->addHours(2))->exists()) {
                                            $game->is_feedless = true;
                                            Log::info('Auto-flagged game as feedless after detecting missed update during metadata refresh', [
                                                'game_id' => $game->id,
                                                'game_name' => $game->name,
                                                'version_id' => $latestVersion->id,
                                                'version' => $latestVersion->version,
                                                'published_at' => $publishedAt->toIso8601String(),
                                            ]);
                                        }
                                    }

                                    $game->save();
                                }

                                return $latestVersion;
                            });

                            if ($latestVersion) {
                                // Runs past the commit so the archive the refresh
                                // staged has already been pushed to the stash by the
                                // after-commit persistence before old copies go.
                                App::make(GameArchiveService::class)
                                    ->cleanupOldVersionDownloads($game->id, $latestVersion->id);
                            }
                        },
                        'Version information',
                        fn (string $op) => $this->info("  {$op} updated successfully"),
                        fn (string $op, string $error) => $this->error("  Error updating {$op}: {$error}")
                    );

                    $this->info('  Waiting 10 seconds for rate limiting...');
                    Sleep::for(10)->seconds();
                }

                $this->info("Successfully refreshed {$game->name}");

            } catch (Exception $exception) {
                $hadErrors = true;
                $this->error("× Error refreshing {$game->name}: {$exception->getMessage()}");
                Log::error("Game refresh failed for {$game->name}", [
                    'exception' => $exception,
                    'game_id' => $game->id,
                ]);

                $game->error = $exception->getMessage();
                $game->save();
            } finally {
                $syncService->clearHttpCache($game);
            }
        }

        $this->info("\nRefresh process completed");

        return $hadErrors ? self::FAILURE : self::SUCCESS;
    }

    private function shouldRefreshVersionForPageUpdate(
        Game $game,
        ?Carbon $previousPageUpdatedAt,
        Carbon $detectedPageUpdatedAt,
        ?GameVersion $previousLatestVersion
    ): bool {
        if ($previousPageUpdatedAt !== null && ! $detectedPageUpdatedAt->gt($previousPageUpdatedAt)) {
            return false;
        }

        $latestKnownAt = $this->latestKnownUploadTimestamp($game, $previousLatestVersion);
        if ($latestKnownAt === null) {
            return true;
        }

        return $detectedPageUpdatedAt->gt($latestKnownAt->copy()->addMinutes(15));
    }

    private function latestKnownUploadTimestamp(Game $game, ?GameVersion $previousLatestVersion): ?Carbon
    {
        $latestKnownAt = $previousLatestVersion?->published_at?->copy();

        foreach ($game->uploads ?? [] as $upload) {
            if (! is_array($upload) || empty($upload['updated_at'])) {
                continue;
            }

            try {
                $uploadUpdatedAt = Carbon::parse((string) $upload['updated_at'])->utc();
            } catch (Throwable) {
                continue;
            }

            if ($latestKnownAt === null || $uploadUpdatedAt->gt($latestKnownAt)) {
                $latestKnownAt = $uploadUpdatedAt;
            }
        }

        return $latestKnownAt;
    }
}
