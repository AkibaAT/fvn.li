<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\DiscordServer;
use App\Services\Discord\FvnBotImportService;
use Illuminate\Console\Command;
use InvalidArgumentException;

class ImportFvnBotData extends Command
{
    protected $signature = 'discord:import-fvn-bot
                            {--path=/home/akiba/Projects/fvn-bot : Path to fvn-bot root directory}
                            {--server= : Target DiscordServer ID or Discord guild snowflake ID}
                            {--wip-channel= : Target Discord channel ID for WIP entries (defaults to server routing rules)}
                            {--finished-channel= : Target Discord channel ID for Finished entries (defaults to server routing rules)}
                            {--undetermined-channel= : Target Discord channel ID for Undetermined entries (defaults to server routing rules)}
                            {--adjacent-channel= : Target Discord channel ID for Adjacent entries (defaults to server routing rules)}
                            {--other-channel= : Target Discord channel ID for Other novels (defaults to server routing rules)}
                            {--dry-run : Preview matches and report unmatched entries without writing}
                            {--import-unmatched-as-custom : Import unmatched itch.io/Steam VNs as custom entries instead of reporting them}
                            {--json : Output the full report as JSON}';

    protected $description = 'Reconcile and import fvn-bot VN metadata, votes, tags, abbreviations, custom entries, and denied URLs into fvn.li';

    public function handle(FvnBotImportService $importService): int
    {
        $path = (string) $this->option('path');
        $serverOption = $this->option('server');
        $dryRun = (bool) $this->option('dry-run');
        $importUnmatchedAsCustom = (bool) $this->option('import-unmatched-as-custom');
        $asJson = (bool) $this->option('json');

        $server = null;
        if (is_string($serverOption) && trim($serverOption) !== '') {
            $server = DiscordServer::query()
                ->where('discord_server_id', trim($serverOption))
                ->when(ctype_digit(trim($serverOption)), fn ($q) => $q->orWhere('id', (int) trim($serverOption)))
                ->first();

            if (! $server) {
                $this->error("DiscordServer not found for --server={$serverOption}");

                return self::FAILURE;
            }
        } elseif (! $dryRun) {
            $this->error('You must specify --server=<id|guild_id> when not running with --dry-run.');

            return self::FAILURE;
        }

        $targetCategoryChannels = array_filter([
            'wip' => is_string($this->option('wip-channel')) ? trim($this->option('wip-channel')) : '',
            'finished' => is_string($this->option('finished-channel')) ? trim($this->option('finished-channel')) : '',
            'undetermined' => is_string($this->option('undetermined-channel')) ? trim($this->option('undetermined-channel')) : '',
            'adjacent' => is_string($this->option('adjacent-channel')) ? trim($this->option('adjacent-channel')) : '',
            'other' => is_string($this->option('other-channel')) ? trim($this->option('other-channel')) : '',
        ]);

        try {
            $summary = $importService->import(
                botRootPath: $path,
                server: $server,
                dryRun: $dryRun,
                importUnmatchedAsCustom: $importUnmatchedAsCustom,
                targetCategoryChannels: $targetCategoryChannels,
            );
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($asJson) {
            $this->line((string) json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return $summary['errors'] === [] ? self::SUCCESS : self::FAILURE;
        }

        if ($dryRun) {
            $this->warn('DRY RUN MODE - No database changes were saved.');
        }

        $this->table(
            ['Metric', 'Count'],
            [
                ['Total VN JSON files', $summary['total_files']],
                ['Matched visible fvn.li games', $summary['matched_visible']],
                ['Matched hidden fvn.li stubs', $summary['matched_stub']],
                ['Hidden stubs classified (adjacent/other)', $summary['stubs_classified']],
                ['Channel overrides preserved', $summary['overrides_created']],
                ['Server custom entries (non-fvn.li)', $summary['custom_entries']],
                ['Unmatched itch.io/Steam VNs', count($summary['unmatched_itch_steam_vns'])],
                ['Unique user votes imported', $summary['votes_imported']],
                ['Denied URLs imported', $summary['denied_imported']],
                ['Skipped files', $summary['skipped_files']],
                ['Errors', count($summary['errors'])],
            ],
        );

        if ($summary['unmatched_itch_steam_vns'] !== []) {
            $this->newLine();
            $this->warn('Unmatched itch.io / Steam VNs (' . count($summary['unmatched_itch_steam_vns']) . '):');
            $this->table(
                ['Slug', 'Name', 'Platform', 'Category', 'Votes', 'URL'],
                array_map(fn (array $item): array => [
                    $item['slug'],
                    $item['name'],
                    $item['platform'],
                    $item['category'],
                    "{$item['likes']}/{$item['dislikes']}",
                    $item['url'],
                ], array_slice($summary['unmatched_itch_steam_vns'], 0, 50)),
            );

            if (count($summary['unmatched_itch_steam_vns']) > 50) {
                $remaining = count($summary['unmatched_itch_steam_vns']) - 50;
                $this->line("... and {$remaining} more. Re-run with --json to inspect the complete list.");
            }
        }

        if ($summary['errors'] !== []) {
            $this->newLine();
            foreach ($summary['errors'] as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
