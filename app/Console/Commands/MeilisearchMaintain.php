<?php

declare(strict_types=1);

namespace App\Console\Commands;

use DateTimeImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Meilisearch\Client;
use Meilisearch\Contracts\DeleteTasksQuery;
use RuntimeException;
use Throwable;

class MeilisearchMaintain extends Command
{
    private const MIN_COMPACT_INDEX_BYTES = 100 * 1024 * 1024; // 100 MiB

    protected $signature = 'meilisearch:maintain
        {--days=7 : Delete finished tasks older than this many days (0 to skip)}
        {--fragmentation-threshold=0.30 : Compact indexes with unused space ratio at or above this threshold (0-1)}
        {--dry-run : Report planned maintenance actions without executing them}';

    protected $description = 'Prune old Meilisearch tasks and compact fragmented indexes';

    public function handle(Client $client): int
    {
        if (config('scout.driver') !== 'meilisearch') {
            $this->info('Scout driver is not meilisearch; skipping maintenance.');

            return self::SUCCESS;
        }

        $days = max(0, (int) $this->option('days'));
        $threshold = (float) $this->option('fragmentation-threshold');
        $dryRun = (bool) $this->option('dry-run');

        if ($threshold <= 0.0 || $threshold >= 1.0) {
            $this->error('Fragmentation threshold must be between 0 and 1 (exclusive).');

            return self::FAILURE;
        }

        $failed = false;

        if ($days > 0 && ! $this->pruneTasks($client, $days, $dryRun)) {
            $failed = true;
        }

        if (! $this->compactFragmentedIndexes($client, $threshold, $dryRun)) {
            $failed = true;
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function pruneTasks(Client $client, int $days, bool $dryRun): bool
    {
        $cutoff = now()->subDays($days)->utc();
        $cutoffDate = DateTimeImmutable::createFromInterface($cutoff);

        if ($dryRun) {
            $this->info("Dry run: would delete finished Meilisearch tasks before {$cutoff->toIso8601String()}.");

            return true;
        }

        try {
            $query = (new DeleteTasksQuery)
                ->setStatuses(['succeeded', 'failed', 'canceled'])
                ->setBeforeFinishedAt($cutoffDate);

            $task = $client->deleteTasks($query);
            $taskUid = $task['taskUid'] ?? null;

            $this->info("Enqueued Meilisearch task pruning before {$cutoff->toIso8601String()}" . ($taskUid !== null ? " (task #{$taskUid})." : '.'));
            Log::info('Enqueued Meilisearch task pruning', [
                'before_finished_at' => $cutoff->toIso8601String(),
                'task_uid' => $taskUid,
            ]);

            return true;
        } catch (Throwable $e) {
            $this->error("Failed to prune Meilisearch tasks: {$e->getMessage()}");
            Log::error('Meilisearch task pruning failed', ['error' => $e->getMessage()]);

            return false;
        }
    }

    private function compactFragmentedIndexes(Client $client, float $threshold, bool $dryRun): bool
    {
        try {
            $stats = $client->stats();
        } catch (Throwable $e) {
            $this->error("Failed to fetch Meilisearch stats: {$e->getMessage()}");
            Log::error('Meilisearch stats fetch failed during maintenance', ['error' => $e->getMessage()]);

            return false;
        }

        $indexes = $stats['indexes'] ?? [];
        if (! is_array($indexes) || $indexes === []) {
            $this->info('No Meilisearch indexes reported in stats.');

            return true;
        }

        $host = rtrim((string) config('scout.meilisearch.host', ''), '/');
        $key = (string) config('scout.meilisearch.key', '');
        $allOk = true;

        foreach ($indexes as $uid => $indexStats) {
            if (! is_string($uid) || ! is_array($indexStats)) {
                continue;
            }

            $indexSize = (int) ($indexStats['indexSize'] ?? 0);
            $usedSize = (int) ($indexStats['usedIndexSize'] ?? 0);

            if ($indexSize < self::MIN_COMPACT_INDEX_BYTES || $usedSize <= 0) {
                continue;
            }

            $unusedRatio = ($indexSize - $usedSize) / $indexSize;
            if ($unusedRatio < $threshold) {
                $this->line(sprintf(
                    'Index [%s]: %.1f%% unused (%.2f GiB / %.2f GiB) — below threshold, skipping.',
                    $uid,
                    $unusedRatio * 100,
                    $usedSize / 1073741824,
                    $indexSize / 1073741824,
                ));

                continue;
            }

            if ($dryRun) {
                $this->info(sprintf(
                    'Dry run: would compact index [%s] (%.1f%% unused: %.2f GiB used / %.2f GiB allocated).',
                    $uid,
                    $unusedRatio * 100,
                    $usedSize / 1073741824,
                    $indexSize / 1073741824,
                ));

                continue;
            }

            try {
                $request = Http::timeout(30);
                if ($key !== '') {
                    $request = $request->withToken($key);
                }

                $response = $request->post("{$host}/indexes/{$uid}/compact");
                if (! $response->successful()) {
                    throw new RuntimeException("HTTP {$response->status()}: {$response->body()}");
                }

                $taskUid = $response->json('taskUid');
                $this->info(sprintf(
                    'Enqueued compaction for index [%s] (%.1f%% unused, task #%s).',
                    $uid,
                    $unusedRatio * 100,
                    $taskUid !== null ? (string) $taskUid : 'unknown',
                ));
                Log::info('Enqueued Meilisearch index compaction', [
                    'index' => $uid,
                    'index_size_bytes' => $indexSize,
                    'used_size_bytes' => $usedSize,
                    'unused_ratio' => round($unusedRatio, 4),
                    'task_uid' => $taskUid,
                ]);
            } catch (Throwable $e) {
                $allOk = false;
                $this->error("Failed to compact index [{$uid}]: {$e->getMessage()}");
                Log::error('Meilisearch index compaction failed', [
                    'index' => $uid,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $allOk;
    }
}
