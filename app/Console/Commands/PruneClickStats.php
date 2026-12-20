<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PruneClickStats extends Command
{
    protected $signature = 'analytics:prune-click-stats
        {--dry-run : Report how many rows would be pruned or rolled up without modifying data}
        {--bot-days= : Override retention days for bot-classified click stats}
        {--raw-days= : Override retention days for raw human click stats before daily rollup}
        {--bots-only : Only prune old bot-classified rows}
        {--rollup-only : Only roll up and prune old human rows}
        {--chunk=10000 : Batch size for bot row deletion}';

    protected $description = 'Prune expired bot click stats and roll up old human click stats into daily summaries';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $botsOnly = (bool) $this->option('bots-only');
        $rollupOnly = (bool) $this->option('rollup-only');
        $chunkSize = max(100, (int) $this->option('chunk'));

        $botDays = $this->option('bot-days') !== null
            ? max(0, (int) $this->option('bot-days'))
            : max(0, (int) Config::get('analytics.retention.bot_days', 30));

        $rawDays = $this->option('raw-days') !== null
            ? max(0, (int) $this->option('raw-days'))
            : max(0, (int) Config::get('analytics.retention.raw_human_days', 90));

        if ($dryRun) {
            $this->warn('DRY RUN MODE - No data will be modified');
        }

        $botsDeleted = 0;
        $humanRolledUp = 0;
        $daysRolledUp = 0;

        if (! $rollupOnly) {
            $botsDeleted = $this->pruneBotRows($botDays, $chunkSize, $dryRun);
        }

        if (! $botsOnly) {
            [$daysRolledUp, $humanRolledUp] = $this->rollupHumanRows($rawDays, $dryRun);
        }

        if (! $dryRun && ($botsDeleted > 0 || $humanRolledUp > 0)) {
            Log::info('Pruned click stats', [
                'bot_rows_deleted' => $botsDeleted,
                'human_days_rolled_up' => $daysRolledUp,
                'human_rows_rolled_up' => $humanRolledUp,
                'bot_days' => $botDays,
                'raw_human_days' => $rawDays,
            ]);
        }

        return self::SUCCESS;
    }

    private function pruneBotRows(int $botDays, int $chunkSize, bool $dryRun): int
    {
        $cutoff = now()->subDays($botDays);

        $affected = DB::table('click_stats')
            ->whereNotNull('bot_reason')
            ->where('clicked_at', '<', $cutoff)
            ->count();

        if ($affected === 0) {
            $this->info("No bot click stats older than {$botDays} days found.");

            return 0;
        }

        if ($dryRun) {
            $this->warn(sprintf(
                'DRY RUN: Would delete %s bot click stat rows older than %d days (before %s).',
                number_format($affected),
                $botDays,
                $cutoff->toDateTimeString()
            ));

            return $affected;
        }

        $this->info(sprintf(
            'Deleting %s bot click stat rows older than %d days (before %s)...',
            number_format($affected),
            $botDays,
            $cutoff->toDateTimeString()
        ));

        $deleted = 0;
        do {
            $batchDeleted = DB::affectingStatement(
                'DELETE FROM click_stats
                 WHERE id IN (
                     SELECT id
                     FROM click_stats
                     WHERE bot_reason IS NOT NULL
                       AND clicked_at < ?
                     LIMIT ?
                 )',
                [$cutoff, $chunkSize]
            );

            $deleted += $batchDeleted;

            if ($batchDeleted > 0 && ($deleted % ($chunkSize * 10) === 0 || $batchDeleted < $chunkSize)) {
                $this->line(sprintf('Deleted %s/%s bot rows...', number_format($deleted), number_format($affected)));
            }
        } while ($batchDeleted > 0);

        $this->info(sprintf('Deleted %s bot click stat rows.', number_format($deleted)));

        return $deleted;
    }

    /**
     * Roll up complete calendar days of human click stats strictly older than $rawDays.
     *
     * @return array{0: int, 1: int} [daysRolledUp, rowsDeleted]
     */
    private function rollupHumanRows(int $rawDays, bool $dryRun): array
    {
        $cutoff = now()->subDays($rawDays)->startOfDay();

        $days = DB::table('click_stats')
            ->whereNull('bot_reason')
            ->where('clicked_at', '<', $cutoff)
            ->selectRaw('DATE(clicked_at) as day, COUNT(*) as row_count')
            ->groupByRaw('DATE(clicked_at)')
            ->orderBy('day')
            ->get();

        if ($days->isEmpty()) {
            $this->info("No human click stats older than {$rawDays} days found to roll up.");

            return [0, 0];
        }

        $totalRows = (int) $days->sum('row_count');
        $totalDays = $days->count();

        if ($dryRun) {
            $this->warn(sprintf(
                'DRY RUN: Would roll up and delete %s human click stat rows across %d days (before %s).',
                number_format($totalRows),
                $totalDays,
                $cutoff->toDateString()
            ));

            return [$totalDays, $totalRows];
        }

        $this->info(sprintf(
            'Rolling up %s human click stat rows across %d days (before %s)...',
            number_format($totalRows),
            $totalDays,
            $cutoff->toDateString()
        ));

        $daysProcessed = 0;
        $rowsDeleted = 0;

        foreach ($days as $dayRow) {
            $day = (string) $dayRow->day;
            $dayStart = $day . ' 00:00:00';
            $dayEnd = now()->parse($day)->addDay()->format('Y-m-d') . ' 00:00:00';

            $deletedForDay = DB::transaction(function () use ($day, $dayStart, $dayEnd): int {
                DB::statement(
                    "INSERT INTO click_stat_daily_summaries (
                        game_id,
                        date,
                        type,
                        link_id,
                        total_clicks,
                        unique_clicks,
                        first_click_at,
                        last_click_at,
                        created_at,
                        updated_at
                    )
                    SELECT
                        game_id,
                        ?::date AS date,
                        type,
                        COALESCE(link_id, '') AS link_id,
                        COUNT(*)::integer AS total_clicks,
                        COUNT(DISTINCT (COALESCE(ip_address, ''), COALESCE(user_agent, '')))::integer AS unique_clicks,
                        MIN(clicked_at) AS first_click_at,
                        MAX(clicked_at) AS last_click_at,
                        NOW(),
                        NOW()
                    FROM click_stats
                    WHERE bot_reason IS NULL
                      AND clicked_at >= ?
                      AND clicked_at < ?
                    GROUP BY game_id, type, COALESCE(link_id, '')
                    ON CONFLICT (game_id, date, type, link_id) DO UPDATE SET
                        total_clicks = click_stat_daily_summaries.total_clicks + EXCLUDED.total_clicks,
                        unique_clicks = click_stat_daily_summaries.unique_clicks + EXCLUDED.unique_clicks,
                        first_click_at = LEAST(click_stat_daily_summaries.first_click_at, EXCLUDED.first_click_at),
                        last_click_at = GREATEST(click_stat_daily_summaries.last_click_at, EXCLUDED.last_click_at),
                        updated_at = NOW()",
                    [$day, $dayStart, $dayEnd]
                );

                return DB::affectingStatement(
                    'DELETE FROM click_stats
                     WHERE bot_reason IS NULL
                       AND clicked_at >= ?
                       AND clicked_at < ?',
                    [$dayStart, $dayEnd]
                );
            });

            $daysProcessed++;
            $rowsDeleted += $deletedForDay;

            if ($daysProcessed % 30 === 0 || $daysProcessed === $totalDays) {
                $this->line(sprintf(
                    'Rolled up %d/%d days (%s rows)...',
                    $daysProcessed,
                    $totalDays,
                    number_format($rowsDeleted)
                ));
            }
        }

        $this->info(sprintf(
            'Rolled up and pruned %s human click stat rows across %d days.',
            number_format($rowsDeleted),
            $daysProcessed
        ));

        return [$daysProcessed, $rowsDeleted];
    }
}
