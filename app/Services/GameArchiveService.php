<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Game;
use App\Models\GameVersion;
use App\Support\Stats\StatsPayload;
use Exception;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Service for handling game archive operations
 */
class GameArchiveService
{
    private ?string $lastProcessingError;

    private ?string $lastArchiveLookupError = null;

    private ?Throwable $lastArchiveLookupFailure = null;

    public function __construct(
        private readonly GameStatsService $statsService
    ) {
        $this->lastProcessingError = null;
    }

    public function getStoredArchive(int $gameId, int $versionId): ?string
    {
        $this->lastArchiveLookupError = null;
        $this->lastArchiveLookupFailure = null;
        $storagePath = $this->getStoragePath($gameId, $versionId);

        $localFiles = array_values(array_filter(
            Storage::files($storagePath),
            fn (string $file): bool => $this->isStoredArchiveFile($file)
        ));

        if (! empty($localFiles)) {
            return Storage::path($localFiles[0]);
        }

        $game = Game::query()->find($gameId);
        $version = GameVersion::query()->where('game_id', $gameId)->find($versionId);

        if ($game && $version) {
            /** @var DenKitStashPersistenceService $stash */
            $stash = app(DenKitStashPersistenceService::class);

            try {
                $restored = $stash->restorePersistedArchive($game, $version, $storagePath);

                if (isset($restored['archive_path'])) {
                    return $restored['archive_path'];
                }

                $this->lastArchiveLookupError = $stash->getLastRestoreDiagnostic();
            } catch (Throwable $throwable) {
                $this->lastArchiveLookupError = $throwable->getMessage();
                $this->lastArchiveLookupFailure = $throwable;
                Log::warning('Failed to restore game version archive from DenKit Stash', [
                    'game_id' => $gameId,
                    'version_id' => $versionId,
                    'error' => $throwable->getMessage(),
                ]);
            }
        }

        $files = array_values(array_filter(
            Storage::files($storagePath),
            fn (string $file): bool => $this->isStoredArchiveFile($file)
        ));

        if (! empty($files)) {
            return Storage::path($files[0]);
        }

        return null;
    }

    public function getLastArchiveLookupError(): ?string
    {
        return $this->lastArchiveLookupError;
    }

    /**
     * The throwable from a stash lookup that errored, as opposed to a lookup
     * that succeeded and simply found no archive. Null on a clean miss or when
     * the stash is not configured.
     */
    public function getLastArchiveLookupFailure(): ?Throwable
    {
        return $this->lastArchiveLookupFailure;
    }

    /**
     * Download, store, and process a game archive
     *
     * @throws GuzzleException
     * @throws RuntimeException
     * @throws BindingResolutionException
     */
    public function downloadAndProcess(
        string $gameUrl,
        string $filename,
        int $uploadId,
        int $gameId,
        int $versionId,
        bool $force = false,
        bool $deleteAfterProcessing = false
    ): array {
        Log::info('GameArchive: Starting download and process', [
            'game_id' => $gameId,
            'version_id' => $versionId,
        ]);

        // Download and store the archive (force parameter is now passed through)
        $archivePath = $this->downloadAndStore($gameUrl, $filename, $uploadId, $gameId, $versionId, $force);

        // Clean up old version downloads for this game
        Log::info('GameArchive: Cleaning up old downloads', ['game_id' => $gameId]);
        $this->cleanupOldVersionDownloads($gameId, $versionId);

        Log::info('GameArchive: Starting archive processing', [
            'game_id' => $gameId,
            'archive_path' => $archivePath,
        ]);
        $stats = $this->processArchive($archivePath);
        Log::info('GameArchive: Archive processing completed', [
            'game_id' => $gameId,
            'has_stats' => $stats !== null,
        ]);

        if ($deleteAfterProcessing && File::exists($archivePath)) {
            try {
                File::delete($archivePath);
                $archivePath = null;
            } catch (Exception $e) {
                Log::warning('Failed to delete archive after processing', [
                    'archive_path' => $archivePath,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return [
            'archive' => $archivePath,
            'stats' => $stats,
        ];
    }

    /**
     * Download and process a game archive to a temporary location
     * This is used when we need to get the stats before creating the version record
     *
     * @return array{temp_path: string, temp_dir: string, stats: StatsPayload|null, filename: string, upload_id: int}
     *
     * @throws GuzzleException
     * @throws RuntimeException
     * @throws BindingResolutionException
     */
    public function downloadAndProcessToTemp(
        string $gameUrl,
        string $filename,
        int $uploadId,
        int $gameId
    ): array {
        Log::info('GameArchive: Starting download to temp', [
            'game_id' => $gameId,
            'upload_id' => $uploadId,
            'filename' => $filename,
        ]);

        $this->sanitizeDownloadFilename($filename);

        $downloadRequest = $this->resolveItchDownloadRequest($gameUrl, $uploadId, $gameId);
        $downloadUrl = $downloadRequest['url'];

        Log::info('GameArchive: Download URL obtained', [
            'game_id' => $gameId,
            'cdn_url' => parse_url($downloadUrl, PHP_URL_HOST),
        ]);

        $tempDir = $this->createDownloadTempDirectory();

        try {
            $tempFile = $this->createDownloadTempFile($tempDir);

            Log::info('GameArchive: Starting download to temp', [
                'game_id' => $gameId,
                'temp_dir' => $tempDir,
                'temp_file' => $tempFile,
                'api_filename' => $filename,
            ]);

            $downloadClient = new Client([
                'timeout' => 600,  // 10 minutes for the full download
                'connect_timeout' => 30,  // 30 seconds to establish connection
                'allow_redirects' => false,
            ]);
            $downloadResponse = $downloadClient->get($downloadUrl, array_replace_recursive($downloadRequest['options'], [
                'sink' => $tempFile,
            ]));
            if ($downloadResponse->getStatusCode() !== 200) {
                throw new RuntimeException("Archive download returned unexpected HTTP status {$downloadResponse->getStatusCode()}");
            }
            $downloadFilename = $this->getDownloadFilename($downloadResponse, $filename);
            $namedTempFile = $this->tempPathForDownloadFilename($tempDir, $downloadFilename);
            File::move($tempFile, $namedTempFile);
            $tempFile = $namedTempFile;

            $fileSize = File::exists($tempFile) ? File::size($tempFile) : 0;
            Log::info('GameArchive: Download to temp completed', [
                'game_id' => $gameId,
                'filename' => $downloadFilename,
                'file_size_mb' => round($fileSize / 1024 / 1024, 2),
            ]);

            Log::info('GameArchive: Starting archive processing from temp', [
                'game_id' => $gameId,
                'archive_path' => $tempFile,
            ]);
            $stats = $this->processArchive($tempFile, checkOptimizationMetadata: false);
            Log::info('GameArchive: Archive processing from temp completed', [
                'game_id' => $gameId,
                'has_stats' => $stats !== null,
            ]);

            return [
                'temp_path' => $tempFile,
                'temp_dir' => $tempDir,  // Return this so we can clean up the whole directory
                'stats' => $stats,
                'filename' => $downloadFilename,
                'upload_id' => $uploadId,
            ];
        } catch (Throwable $throwable) {
            if (File::exists($tempDir)) {
                File::deleteDirectory($tempDir);
            }

            throw $throwable;
        }
    }

    /**
     * Move a downloaded archive from temp to final storage location
     * This is called after the version record is created
     *
     * @throws RuntimeException
     */
    public function moveFromTempToStorage(
        string $tempPath,
        string $filename,
        int $gameId,
        int $versionId,
        bool $deleteTemp = true
    ): string {
        if (! File::exists($tempPath)) {
            throw new RuntimeException("Temp file not found: {$tempPath}");
        }

        $filename = $this->sanitizeDownloadFilename($filename);

        $storagePath = $this->getStoragePath($gameId, $versionId);

        Log::info('GameArchive: Moving file from temp to storage', [
            'game_id' => $gameId,
            'version_id' => $versionId,
            'storage_path' => $storagePath,
        ]);

        $finalPath = $this->storeFileAtomically($storagePath, $tempPath, $filename);
        Log::info('GameArchive: File moved successfully', [
            'game_id' => $gameId,
            'version_id' => $versionId,
            'final_path' => $finalPath,
        ]);

        // Clean up temp file if requested
        if ($deleteTemp && File::exists($tempPath)) {
            File::delete($tempPath);
        }

        return $finalPath;
    }

    /**
     * Download and store a game archive
     *
     * @throws GuzzleException
     * @throws RuntimeException
     * @throws BindingResolutionException
     */
    public function downloadAndStore(
        string $gameUrl,
        string $filename,
        int $uploadId,
        int $gameId,
        int $versionId,
        bool $force = false,
        ?callable $progress = null
    ): string {
        Log::info('GameArchive: Getting download URL', [
            'game_id' => $gameId,
            'version_id' => $versionId,
            'upload_id' => $uploadId,
            'filename' => $filename,
        ]);

        $this->sanitizeDownloadFilename($filename);

        $downloadRequest = $this->resolveItchDownloadRequest($gameUrl, $uploadId, $gameId);
        $downloadUrl = $downloadRequest['url'];

        Log::info('GameArchive: Download URL obtained', [
            'game_id' => $gameId,
            'cdn_url' => parse_url($downloadUrl, PHP_URL_HOST),
        ]);

        $tempFile = tempnam(sys_get_temp_dir(), 'game_');
        if ($tempFile === false) {
            throw new RuntimeException('Could not create temporary file');
        }

        try {
            Log::info('GameArchive: Starting download', [
                'game_id' => $gameId,
                'temp_file' => $tempFile,
            ]);

            // The download URL is typically from a CDN, not itch.io directly
            $downloadClient = new Client([
                'timeout' => 600,  // 10 minutes for the full download
                'connect_timeout' => 30,  // 30 seconds to establish connection
                'allow_redirects' => false,
            ]);
            $downloadResponse = $downloadClient->get($downloadUrl, array_replace_recursive($downloadRequest['options'], [
                'sink' => $tempFile,
                'progress' => $progress,
            ]));
            if ($downloadResponse->getStatusCode() !== 200) {
                throw new RuntimeException("Archive download returned unexpected HTTP status {$downloadResponse->getStatusCode()}");
            }
            $downloadFilename = $this->getDownloadFilename($downloadResponse, $filename);

            $fileSize = File::exists($tempFile) ? File::size($tempFile) : 0;
            Log::info('GameArchive: Download completed', [
                'game_id' => $gameId,
                'filename' => $downloadFilename,
                'file_size_mb' => round($fileSize / 1024 / 1024, 2),
            ]);

            $storagePath = $this->getStoragePath($gameId, $versionId);

            // If force is true or the file exists but with a different name,
            // clear the directory first
            if ($force || ($this->archiveExists($gameId, $versionId) &&
                    ! $this->archiveExists($gameId, $versionId, $downloadFilename))) {
                foreach (Storage::files($storagePath) as $file) {
                    Storage::delete($file);
                }
            }

            Log::info('GameArchive: Storing file', [
                'game_id' => $gameId,
                'storage_path' => $storagePath,
            ]);

            $finalPath = $this->storeFileAtomically($storagePath, $tempFile, $downloadFilename);
            Log::info('GameArchive: File stored successfully', [
                'game_id' => $gameId,
                'final_path' => $finalPath,
            ]);

            return $finalPath;

        } finally {
            // Clean up temp file
            if (File::exists($tempFile)) {
                File::delete($tempFile);
            }
        }
    }

    public function archiveExists(int $gameId, int $versionId, ?string $filename = null): bool
    {
        $storagePath = $this->getStoragePath($gameId, $versionId);

        if ($filename) {
            $filename = $this->sanitizeDownloadFilename($filename);

            return Storage::exists("{$storagePath}/{$filename}");
        }

        // If no specific filename, check if directory has any completed archive files.
        return collect(Storage::files($storagePath))
            ->contains(fn (string $file): bool => $this->isStoredArchiveFile($file));
    }

    /**
     * Clean up old version downloads for a game, keeping only the latest version
     */
    public function cleanupOldVersionDownloads(int $gameId, ?int $latestVersionId = null): void
    {
        // If no specific latest version ID is provided, find the latest version for this game
        if ($latestVersionId === null) {
            $latestVersion = GameVersion::where('game_id', $gameId)
                ->where('is_latest', true)
                ->first();

            if (! $latestVersion) {
                // If no latest version is found, try to get the most recently published version
                $latestVersion = GameVersion::where('game_id', $gameId)
                    ->orderBy('published_at', 'desc')
                    ->first();

                if (! $latestVersion) {
                    // No versions found for this game
                    return;
                }
            }

            $latestVersionId = $latestVersion->id;
        }

        $oldVersionIds = GameVersion::where('game_id', $gameId)
            ->where('id', '!=', $latestVersionId)
            ->pluck('id')
            ->toArray();

        foreach ($oldVersionIds as $versionId) {
            $storagePath = $this->getStoragePath($gameId, $versionId);

            if (Storage::exists($storagePath)) {
                $files = Storage::files($storagePath);

                foreach ($files as $file) {
                    Storage::delete($file);
                    Log::info('Deleted old game version archive', [
                        'game_id' => $gameId,
                        'version_id' => $versionId,
                        'file' => $file,
                    ]);
                }

                if (empty(Storage::files($storagePath))) {
                    Storage::deleteDirectory($storagePath);
                }
            }
        }
    }

    /**
     * Process statistics from an existing archive
     *
     * @return StatsPayload|null Stats reader, or null if extraction failed but shouldn't be treated as an error
     *
     * @throws RuntimeException If the archive file doesn't exist
     */
    public function processArchive(string $archivePath, bool $checkOptimizationMetadata = true): ?StatsPayload
    {
        $this->lastProcessingError = null;
        if (! File::exists($archivePath)) {
            throw new RuntimeException("Archive file not found: {$archivePath}");
        }

        $metadata = $checkOptimizationMetadata ? $this->readArchiveMetadata($archivePath) : null;
        $stats = $this->statsService->extractGameStats($archivePath);

        if ($stats !== null && $metadata !== null && app(ArchiveMetadataReader::class)->isOptimized($metadata)) {
            $stats = $stats->withoutFileStatistics();
            Log::info('GameArchive: Skipping file statistics from optimized archive', [
                'archive_path' => $archivePath,
                'original_archive' => $metadata['original_archive']['filename'] ?? null,
            ]);
        }

        if ($stats === null) {
            $this->lastProcessingError = $this->statsService->getLastExtractionError();
        }

        return $stats;
    }

    public function wasLastProcessingUnsupported(): bool
    {
        return $this->statsService->wasLastExtractionUnsupported();
    }

    public function getLastProcessingError(): ?string
    {
        return $this->lastProcessingError;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function readArchiveMetadata(string $archivePath): ?array
    {
        return app(ArchiveMetadataReader::class)->read($archivePath);
    }

    /**
     * Clean up old version downloads for all games
     */
    public function cleanupAllOldVersionDownloads(): int
    {
        $count = 0;
        $games = Game::has('gameVersions')->get();

        foreach ($games as $game) {
            $this->cleanupOldVersionDownloads($game->id);
            $count++;
        }

        return $count;
    }

    public function storeFileAtomically(string $storagePath, string $sourcePath, string $filename): string
    {
        Storage::makeDirectory($storagePath);

        $partFilename = sprintf('.%s.part.%s', $filename, bin2hex(random_bytes(6)));
        $partStoragePath = "{$storagePath}/{$partFilename}";
        $finalPath = Storage::path("{$storagePath}/{$filename}");

        try {
            Storage::putFileAs($storagePath, $sourcePath, $partFilename);
            File::move(Storage::path($partStoragePath), $finalPath);
        } catch (Throwable $throwable) {
            Storage::delete($partStoragePath);

            throw $throwable;
        }

        return $finalPath;
    }

    /**
     * @return array{url: string, options: array<string, mixed>}
     */
    private function resolveItchDownloadRequest(string $gameUrl, int $uploadId, int $gameId): array
    {
        return app(ItchDownloadUrlResolver::class)->resolveRequest($gameUrl, $uploadId, $gameId);
    }

    private function getStoragePath(int $gameId, int $versionId): string
    {
        return "games/{$gameId}/{$versionId}";
    }

    private function isStoredArchiveFile(string $file): bool
    {
        return ! str_starts_with(basename($file), '.');
    }

    private function createDownloadTempDirectory(): string
    {
        return app(ArchiveDownloadPathService::class)->createTempDirectory();
    }

    private function createDownloadTempFile(string $tempDir): string
    {
        return app(ArchiveDownloadPathService::class)->createTempFile($tempDir);
    }

    private function tempPathForDownloadFilename(string $tempDir, string $filename): string
    {
        return app(ArchiveDownloadPathService::class)->tempPathForFilename($tempDir, $filename);
    }

    private function getDownloadFilename(ResponseInterface $response, string $fallbackFilename): string
    {
        return app(ArchiveDownloadPathService::class)->getDownloadFilename($response, $fallbackFilename);
    }

    private function sanitizeDownloadFilename(string $filename): string
    {
        return app(ArchiveDownloadPathService::class)->sanitizeFilename($filename);
    }
}
