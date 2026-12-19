<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Game;
use App\Services\GameMergeService;
use Exception;
use Illuminate\Console\Command;

class MergeGames extends Command
{
    protected $signature = 'games:merge
        {target : Surviving (primary) game ID or slug}
        {source : Duplicate game ID or slug to merge into target and delete}
        {--dry-run : Preview what would be merged without modifying the database}
        {--force : Skip interactive confirmation}';

    protected $description = 'Merge a duplicate game record (e.g. itch.io and Steam entries for the same game) into a single linked record';

    public function __construct(
        private readonly GameMergeService $mergeService,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $target = $this->resolveGame((string) $this->argument('target'));
        if (! $target) {
            $this->error('Target game not found: ' . $this->argument('target'));

            return self::FAILURE;
        }

        $source = $this->resolveGame((string) $this->argument('source'));
        if (! $source) {
            $this->error('Source game not found: ' . $this->argument('source'));

            return self::FAILURE;
        }

        if ($target->id === $source->id) {
            $this->error('Target and source refer to the same game.');

            return self::FAILURE;
        }

        $preview = $this->mergeService->preview($target, $source);

        $this->info('Merge plan:');
        $this->table(
            ['Role', 'ID', 'Name', 'Primary Platform', 'itch_id', 'steam_app_id', 'Visible'],
            [
                ['Target (KEEP)', $target->id, $target->name, $target->platform, $target->itch_id ?? '—', $target->steam_app_id ?? '—', $target->is_visible ? 'Yes' : 'No'],
                ['Source (DELETE)', $source->id, $source->name, $source->platform, $source->itch_id ?? '—', $source->steam_app_id ?? '—', $source->is_visible ? 'Yes' : 'No'],
            ]
        );

        $this->table(
            ['Item to Transfer', 'Value / Count'],
            [
                ['itch_id to transfer', $preview['will_transfer_itch_id'] ?? '(none)'],
                ['steam_app_id to transfer', $preview['will_transfer_steam_app_id'] ?? '(none)'],
                ['URLs to add', empty($preview['will_add_urls']) ? '(none)' : json_encode($preview['will_add_urls'])],
                ['Ratings', $preview['counts']['ratings']],
                ['User progress entries', $preview['counts']['user_game_progress']],
                ['VN list entries', $preview['counts']['vn_list_entries']],
                ['Ignored game entries', $preview['counts']['user_ignored_games']],
                ['Addition requests', $preview['counts']['addition_requests']],
                ['Click stats', $preview['counts']['click_stats']],
                ['Tags', $preview['counts']['tags']],
                ['Game jams', $preview['counts']['game_jams']],
                ['Versions', $preview['counts']['game_versions']],
            ]
        );

        if ($this->option('dry-run')) {
            $this->info('Dry run complete — no changes were made.');

            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm("Merge game #{$source->id} (\"{$source->name}\") into #{$target->id} (\"{$target->name}\") and delete #{$source->id}?")) {
            $this->info('Cancelled.');

            return self::SUCCESS;
        }

        try {
            $stats = $this->mergeService->merge($target, $source);

            $this->info("Successfully merged game #{$source->id} into #{$target->id} (\"{$target->name}\").");
            $this->line("  Ratings moved: {$stats['ratings_moved']}");
            $this->line("  List entries moved: {$stats['list_entries_moved']}");
            $this->line("  User progress moved: {$stats['user_progress_moved']}");

            return self::SUCCESS;
        } catch (Exception $e) {
            $this->error('Merge failed: ' . $e->getMessage());

            return self::FAILURE;
        }
    }

    private function resolveGame(string $identifier): ?Game
    {
        if (ctype_digit($identifier)) {
            return Game::find((int) $identifier);
        }

        return Game::where('slug', $identifier)->first();
    }
}
