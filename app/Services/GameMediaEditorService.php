<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Game;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class GameMediaEditorService
{
    public function __construct(
        private readonly GameMediaOptimizationService $optimizationService,
    ) {}

    public function updateThumbnail(Game $game, User $user, UploadedFile $file): array
    {
        return DB::transaction(function () use ($game, $user, $file): array {
            $game = Game::whereKey($game->id)->lockForUpdate()->firstOrFail();
            Log::info('Thumbnail upload attempt', [
                'game_id' => $game->id,
                'file_size' => $file->getSize(),
                'mime_type' => $file->getMimeType(),
                'original_name' => $file->getClientOriginalName(),
            ]);

            $path = $file->store("games/{$game->id}/thumbnails", 'public');
            $optimizedThumbnails = $this->optimizationService->optimizedThumbnails($file, $game->id);

            $oldVariants = $game->optimized_thumbnails ?? [];
            DB::afterCommit(fn () => $this->deleteOptimizedVariants($oldVariants));

            $game->update([
                'thumb_url' => asset('storage/' . $path),
                'optimized_thumbnails' => $optimizedThumbnails,
                'custom_page_updated_at' => now(),
                'custom_page_updated_by' => $user->id,
            ]);

            return [
                'success' => true,
                'message' => 'Thumbnail updated successfully.',
                'thumbnail_url' => $game->thumb_url,
                'optimized_thumbnails' => $optimizedThumbnails,
            ];
        });
    }

    public function deleteThumbnail(Game $game, User $user): array
    {
        return DB::transaction(function () use ($game, $user): array {
            $game = Game::whereKey($game->id)->lockForUpdate()->firstOrFail();
            $oldVariants = $game->optimized_thumbnails ?? [];
            DB::afterCommit(fn () => $this->deleteOptimizedVariants($oldVariants));

            $game->update([
                'thumb_url' => null,
                'optimized_thumbnails' => null,
                'custom_page_updated_at' => now(),
                'custom_page_updated_by' => $user->id,
            ]);

            return [
                'success' => true,
                'message' => 'Thumbnail deleted successfully.',
            ];
        });
    }

    /**
     * @param  array<int, UploadedFile>  $files
     */
    public function uploadScreenshots(Game $game, User $user, array $files): array
    {
        return DB::transaction(function () use ($game, $user, $files): array {
            $game = Game::whereKey($game->id)->lockForUpdate()->firstOrFail();
            $screenshots = $game->custom_screenshots ?? $game->screenshots ?? [];
            $newScreenshots = [];

            foreach ($files as $index => $file) {
                $path = $file->store("games/{$game->id}/screenshots", 'public');
                $optimized = $this->optimizationService->optimizedScreenshots(
                    $file,
                    $game->id,
                    count($screenshots) + $index
                );

                $newScreenshots[] = [
                    'url' => asset('storage/' . $path),
                    'thumbnail_url' => asset('storage/' . $path),
                    'optimized' => $optimized,
                    'uploaded_at' => now()->toISOString(),
                ];
            }

            $allScreenshots = array_merge($screenshots, $newScreenshots);

            $game->update([
                'custom_screenshots' => $allScreenshots,
                'has_custom_page' => true,
                'custom_page_updated_at' => now(),
                'custom_page_updated_by' => $user->id,
            ]);

            return [
                'success' => true,
                'message' => 'Screenshots uploaded successfully.',
                'screenshots' => $game->resolveScreenshots($allScreenshots),
                'new_screenshots' => $game->resolveScreenshots($newScreenshots),
            ];
        });
    }

    public function deleteScreenshot(Game $game, User $user, int $index, ?string $screenshotId = null): ?array
    {
        return DB::transaction(function () use ($game, $user, $index, $screenshotId): ?array {
            $game = Game::whereKey($game->id)->lockForUpdate()->firstOrFail();
            $screenshots = $game->custom_screenshots ?? $game->screenshots ?? [];

            if ($screenshotId !== null) {
                $index = array_find_key($screenshots, fn (array $screenshot): bool => Game::screenshotId($screenshot) === $screenshotId);
            }

            if ($index === null || ! isset($screenshots[$index])) {
                return null;
            }

            $deletedScreenshot = $screenshots[$index];
            array_splice($screenshots, $index, 1);

            $protectedPaths = array_values(array_unique([
                ...Game::screenshotStoragePaths($game->screenshots),
                ...Game::screenshotStoragePaths($screenshots),
            ]));
            DB::afterCommit(fn () => $this->deleteScreenshotFiles($deletedScreenshot, $protectedPaths));

            $game->update([
                'custom_screenshots' => $screenshots,
                'has_custom_page' => true,
                'custom_page_updated_at' => now(),
                'custom_page_updated_by' => $user->id,
            ]);

            return [
                'success' => true,
                'message' => 'Screenshot deleted successfully.',
                'screenshots' => $game->resolveScreenshots($screenshots),
            ];
        });
    }

    /**
     * @param  array<int, int>  $orderedIndices
     */
    public function reorderScreenshots(Game $game, User $user, array $orderedIndices): array
    {
        return DB::transaction(function () use ($game, $user, $orderedIndices): array {
            $game = Game::whereKey($game->id)->lockForUpdate()->firstOrFail();
            $screenshots = $game->custom_screenshots ?? $game->screenshots ?? [];
            $sortedIndices = $orderedIndices;
            sort($sortedIndices);
            if ($sortedIndices !== array_keys($screenshots)) {
                throw ValidationException::withMessages(['ordered_indices' => 'Screenshots changed. Refresh and try again with every screenshot exactly once.']);
            }
            $reorderedScreenshots = [];

            foreach ($orderedIndices as $index) {
                if (isset($screenshots[$index])) {
                    $reorderedScreenshots[] = $screenshots[$index];
                }
            }

            $game->update([
                'custom_screenshots' => $reorderedScreenshots,
                'has_custom_page' => true,
                'custom_page_updated_at' => now(),
                'custom_page_updated_by' => $user->id,
            ]);

            return [
                'success' => true,
                'message' => 'Screenshots reordered successfully.',
                'screenshots' => $game->resolveScreenshots($reorderedScreenshots),
            ];
        });
    }

    /**
     * @param  array<int, string>  $protectedPaths
     */
    private function deleteScreenshotFiles(array $screenshot, array $protectedPaths = []): void
    {
        $isCustomScreenshot = isset($screenshot['optimized']) || isset($screenshot['uploaded_at']);

        if (! $isCustomScreenshot) {
            return;
        }

        $this->deleteOptimizedVariants($screenshot['optimized'] ?? [], $protectedPaths);
        $this->deleteStorageAsset($screenshot['url'] ?? null, $protectedPaths);

        if (($screenshot['thumbnail_url'] ?? null) !== ($screenshot['url'] ?? null)) {
            $this->deleteStorageAsset($screenshot['thumbnail_url'] ?? null, $protectedPaths);
        }
    }

    /**
     * @param  array<int, string>  $protectedPaths
     */
    private function deleteOptimizedVariants(array $variants, array $protectedPaths = []): void
    {
        foreach ($variants as $variant) {
            if (is_array($variant) && isset($variant['path']) && ! in_array($variant['path'], $protectedPaths, true)) {
                Storage::disk('public')->delete($variant['path']);
            }
        }
    }

    /**
     * @param  array<int, string>  $protectedPaths
     */
    private function deleteStorageAsset(?string $url, array $protectedPaths = []): void
    {
        if (! $url || ! str_contains($url, '/storage/')) {
            return;
        }

        $path = substr($url, strpos($url, '/storage/') + strlen('/storage/'));
        if (! in_array($path, $protectedPaths, true)) {
            Storage::disk('public')->delete($path);
        }
    }
}
