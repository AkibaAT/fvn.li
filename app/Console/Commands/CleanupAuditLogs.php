<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\ChangeLog;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

class CleanupAuditLogs extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected $signature = 'audit:cleanup
                           {--dry-run : Show what would be deleted without actually deleting}
                           {--force : Skip confirmation prompts}
                           {--sensitive-only : Only clean up sensitive data}
                           {--ip-only : Only clean up IP addresses}
                           {--command-only : Only clean up automated command audit logs}
                           {--excluded-only : Only clean up audit logs for excluded models}
                           {--command-days= : Override retention days for automated command audit logs}
                           {--batch-size=10000 : Number of rows to delete per batch}';

    /**
     * The console command description.
     */
    protected $description = 'Clean up audit logs according to retention policies and privacy regulations';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        if (! Config::get('audit.retention.enabled', true)) {
            $this->info('Audit log retention is disabled in config.');

            return self::SUCCESS;
        }

        $dryRun = (bool) $this->option('dry-run');
        $force = (bool) $this->option('force');
        $sensitiveOnly = (bool) $this->option('sensitive-only');
        $ipOnly = (bool) $this->option('ip-only');
        $commandOnly = (bool) $this->option('command-only');
        $excludedOnly = (bool) $this->option('excluded-only');
        $batchSize = max(100, (int) $this->option('batch-size'));

        $scopedMode = $sensitiveOnly || $ipOnly || $commandOnly || $excludedOnly;

        $this->info('Starting audit log cleanup...');

        if ($dryRun) {
            $this->warn('DRY RUN MODE - No data will be deleted');
        }

        $generalRetentionDays = (int) Config::get('audit.retention.days', 2555);
        $sensitiveRetentionDays = (int) Config::get('audit.retention.sensitive_data_retention_days', 90);
        $ipRetentionDays = (int) Config::get('audit.retention.ip_address_retention_days', 365);
        $commandRetentionDays = $this->option('command-days') !== null
            ? max(0, (int) $this->option('command-days'))
            : (int) Config::get('audit.retention.command_retention_days', 30);

        $totalDeleted = 0;

        // Run deletions before IP anonymization so we don't update rows that are about to be removed.
        // Clean up historical logs for excluded models (e.g. derived stats, import state)
        if (! $scopedMode || $excludedOnly) {
            $excludedCleanupCount = $this->cleanupExcludedModelLogs($dryRun, $force, $batchSize);
            $totalDeleted += $excludedCleanupCount;
        }

        // Clean up automated command audit logs beyond command retention window
        if (! $scopedMode || $commandOnly) {
            $commandCleanupCount = $this->cleanupCommandLogs($commandRetentionDays, $dryRun, $force, $batchSize);
            $totalDeleted += $commandCleanupCount;
        }

        // Clean up sensitive model data
        if (! $scopedMode || $sensitiveOnly) {
            $sensitiveCleanupCount = $this->cleanupSensitiveData($sensitiveRetentionDays, $dryRun, $force, $batchSize);
            $totalDeleted += $sensitiveCleanupCount;
        }

        // Clean up general audit logs (oldest logs)
        if (! $scopedMode) {
            $generalCleanupCount = $this->cleanupGeneralLogs($generalRetentionDays, $dryRun, $force, $batchSize);
            $totalDeleted += $generalCleanupCount;
        }

        // Clean up IP addresses on remaining audit logs that have exceeded IP retention period
        if (! $scopedMode || $ipOnly) {
            $ipCleanupCount = $this->cleanupIpAddresses($ipRetentionDays, $dryRun, $force);
            $totalDeleted += $ipCleanupCount;
        }

        if ($dryRun) {
            $this->info("DRY RUN: Would delete {$totalDeleted} audit log entries/fields.");
        } else {
            $this->info("Successfully cleaned up {$totalDeleted} audit log entries/fields.");
        }

        return self::SUCCESS;
    }

    /**
     * Clean up IP addresses from audit logs after retention period
     */
    private function cleanupIpAddresses(int $retentionDays, bool $dryRun, bool $force): int
    {
        $cutoffDate = Carbon::now()->subDays($retentionDays);

        $this->info("Cleaning up IP addresses older than {$retentionDays} days (before {$cutoffDate->format('Y-m-d')})...");

        // Count affected records
        $affectedCount = ChangeLog::where('timestamp', '<', $cutoffDate)
            ->whereRaw("context->'ip_address' IS NOT NULL")
            ->count();

        if ($affectedCount === 0) {
            $this->info('No IP addresses found that need cleanup.');

            return 0;
        }

        if (! $force && ! $dryRun) {
            if (! $this->confirm("This will anonymize IP addresses in {$affectedCount} audit log entries. Continue?")) {
                $this->info('Operation cancelled.');

                return 0;
            }
        }

        if ($dryRun) {
            $this->warn("DRY RUN: Would anonymize IP addresses in {$affectedCount} entries");

            return $affectedCount;
        }

        $batchSize = 1000;
        $processed = 0;

        $lastId = 0;
        do {
            $logs = ChangeLog::where('timestamp', '<', $cutoffDate)
                ->whereRaw("context->'ip_address' IS NOT NULL")
                ->where('id', '>', $lastId)
                ->orderBy('id', 'asc')
                ->limit($batchSize)
                ->get();

            if ($logs->isEmpty()) {
                break;
            }

            $lastId = (int) $logs->last()->id;
            $ids = $logs->pluck('id')->toArray();

            DB::table('change_logs')
                ->whereIn('id', $ids)
                ->update([
                    'context' => DB::raw("context - 'ip_address'"),
                    'updated_at' => now(),
                ]);

            $processed += count($ids);
            $this->info("Processed {$processed} entries...");
        } while ($logs->count() === $batchSize);

        $this->info("Anonymized IP addresses in {$processed} entries.");

        return $processed;
    }

    /**
     * Clean up audit logs for models marked as sensitive
     */
    private function cleanupSensitiveData(int $retentionDays, bool $dryRun, bool $force, int $batchSize): int
    {
        $cutoffDate = Carbon::now()->subDays($retentionDays);
        $modelSettings = Config::get('audit.model_settings', []);

        $this->info("Cleaning up sensitive model data older than {$retentionDays} days (before {$cutoffDate->format('Y-m-d')})...");

        $sensitiveModels = [];
        foreach ($modelSettings as $modelClass => $settings) {
            if ($settings['sensitive'] ?? false) {
                $sensitiveModels[] = $modelClass;
            }
        }

        if (empty($sensitiveModels)) {
            $this->info('No sensitive models configured for cleanup.');

            return 0;
        }

        $affectedCount = ChangeLog::where('timestamp', '<', $cutoffDate)
            ->whereIn('entity_type', $sensitiveModels)
            ->count();

        if ($affectedCount === 0) {
            $this->info('No sensitive model data found that needs cleanup.');

            return 0;
        }

        if (! $force && ! $dryRun) {
            $modelList = implode(', ', array_map(fn ($model) => class_basename($model), $sensitiveModels));
            if (! $this->confirm("This will delete {$affectedCount} audit log entries for sensitive models ({$modelList}). Continue?")) {
                $this->info('Operation cancelled.');

                return 0;
            }
        }

        if ($dryRun) {
            $this->warn("DRY RUN: Would delete {$affectedCount} sensitive audit log entries");

            return $affectedCount;
        }

        $placeholders = implode(', ', array_fill(0, count($sensitiveModels), '?'));
        $deleted = $this->deleteInBatches(
            "\"timestamp\" < ? AND entity_type IN ({$placeholders})",
            array_merge([$cutoffDate], $sensitiveModels),
            $batchSize
        );

        $this->info("Deleted {$deleted} sensitive audit log entries.");

        return $deleted;
    }

    /**
     * Clean up historical audit logs for models now excluded from auditing
     */
    private function cleanupExcludedModelLogs(bool $dryRun, bool $force, int $batchSize): int
    {
        $excludeModels = array_values(array_filter(
            Config::get('audit.exclude_models', []),
            fn ($model) => is_string($model) && $model !== '' && $model !== ChangeLog::class
        ));

        if (empty($excludeModels)) {
            return 0;
        }

        $this->info('Checking for historical audit logs of excluded models...');

        $affectedCount = ChangeLog::whereIn('entity_type', $excludeModels)->count();

        if ($affectedCount === 0) {
            $this->info('No audit logs found for excluded models.');

            return 0;
        }

        if (! $force && ! $dryRun) {
            if (! $this->confirm("This will delete {$affectedCount} audit log entries for excluded models. Continue?")) {
                $this->info('Operation cancelled.');

                return 0;
            }
        }

        if ($dryRun) {
            $this->warn("DRY RUN: Would delete {$affectedCount} excluded-model audit log entries");

            return $affectedCount;
        }

        $placeholders = implode(', ', array_fill(0, count($excludeModels), '?'));
        $deleted = $this->deleteInBatches(
            "entity_type IN ({$placeholders})",
            $excludeModels,
            $batchSize
        );

        $this->info("Deleted {$deleted} excluded-model audit log entries.");

        return $deleted;
    }

    /**
     * Clean up automated command audit logs after the shorter command retention period
     */
    private function cleanupCommandLogs(int $retentionDays, bool $dryRun, bool $force, int $batchSize): int
    {
        $cutoffDate = Carbon::now()->subDays($retentionDays);

        $this->info("Cleaning up command audit logs older than {$retentionDays} days (before {$cutoffDate->format('Y-m-d')})...");

        $affectedCount = ChangeLog::where('source', ChangeLog::SOURCE_COMMAND)
            ->where('timestamp', '<', $cutoffDate)
            ->count();

        if ($affectedCount === 0) {
            $this->info('No command audit logs found that need cleanup.');

            return 0;
        }

        if (! $force && ! $dryRun) {
            if (! $this->confirm("This will delete {$affectedCount} automated command audit log entries. Continue?")) {
                $this->info('Operation cancelled.');

                return 0;
            }
        }

        if ($dryRun) {
            $this->warn("DRY RUN: Would delete {$affectedCount} command audit log entries");

            return $affectedCount;
        }

        $deleted = $this->deleteInBatches(
            'source = ? AND "timestamp" < ?',
            [ChangeLog::SOURCE_COMMAND, $cutoffDate],
            $batchSize
        );

        $this->info("Deleted {$deleted} command audit log entries.");

        return $deleted;
    }

    /**
     * Clean up general audit logs after retention period
     */
    private function cleanupGeneralLogs(int $retentionDays, bool $dryRun, bool $force, int $batchSize): int
    {
        $cutoffDate = Carbon::now()->subDays($retentionDays);

        $this->info("Cleaning up general audit logs older than {$retentionDays} days (before {$cutoffDate->format('Y-m-d')})...");

        $affectedCount = ChangeLog::where('timestamp', '<', $cutoffDate)->count();

        if ($affectedCount === 0) {
            $this->info('No general audit logs found that need cleanup.');

            return 0;
        }

        if (! $force && ! $dryRun) {
            if (! $this->confirm("This will delete {$affectedCount} audit log entries. Continue?")) {
                $this->info('Operation cancelled.');

                return 0;
            }
        }

        if ($dryRun) {
            $this->warn("DRY RUN: Would delete {$affectedCount} general audit log entries");

            return $affectedCount;
        }

        $droppedRows = $this->dropExpiredPartitions($cutoffDate);
        $deleted = $droppedRows + $this->deleteInBatches('"timestamp" < ?', [$cutoffDate], $batchSize);

        $this->info("Deleted {$deleted} general audit log entries.");

        return $deleted;
    }

    /**
     * Drop entire monthly partitions that ended strictly before the general retention cutoff.
     */
    private function dropExpiredPartitions(Carbon $cutoffDate): int
    {
        if (DB::getDriverName() !== 'pgsql') {
            return 0;
        }

        $partitions = DB::select(
            "SELECT child.relname AS partition_name
             FROM pg_inherits
             JOIN pg_class parent ON pg_inherits.inhparent = parent.oid
             JOIN pg_class child ON pg_inherits.inhrelid = child.oid
             WHERE parent.relname = 'change_logs'
               AND child.relname ~ '^change_logs_y[0-9]{4}m[0-9]{2}$'
             ORDER BY child.relname"
        );

        $droppedRows = 0;

        foreach ($partitions as $partition) {
            $name = (string) $partition->partition_name;
            if (! preg_match('/^change_logs_y(\d{4})m(\d{2})$/', $name, $matches)) {
                continue;
            }

            $partitionEnd = Carbon::create((int) $matches[1], (int) $matches[2], 1, 0, 0, 0, 'UTC')->addMonth();
            if ($partitionEnd->greaterThanOrEqualTo($cutoffDate)) {
                continue;
            }

            $count = (int) (DB::selectOne("SELECT COUNT(*) AS total FROM {$name}")->total ?? 0);
            DB::statement("DROP TABLE IF EXISTS {$name}");
            $droppedRows += $count;
            $this->info("Dropped expired partition {$name} ({$count} rows).");
        }

        return $droppedRows;
    }

    /**
     * Delete rows from partitioned change_logs in PostgreSQL-compatible batches.
     *
     * @param  array<int, mixed>  $bindings
     */
    private function deleteInBatches(string $whereSql, array $bindings, int $batchSize): int
    {
        $deleted = 0;

        do {
            $batchDeleted = DB::affectingStatement(
                "DELETE FROM change_logs
                 WHERE (id, \"timestamp\") IN (
                     SELECT id, \"timestamp\"
                     FROM change_logs
                     WHERE {$whereSql}
                     LIMIT ?
                 )",
                array_merge($bindings, [$batchSize])
            );

            $deleted += $batchDeleted;

            if ($batchDeleted > 0) {
                $this->info("Deleted batch of {$batchDeleted} entries (total: {$deleted})...");
            }
        } while ($batchDeleted > 0);

        return $deleted;
    }
}
