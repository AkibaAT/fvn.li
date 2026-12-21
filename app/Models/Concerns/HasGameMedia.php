<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use Illuminate\Support\Facades\Storage;

trait HasGameMedia
{
    public static function screenshotId(array $screenshot): string
    {
        return hash('sha256', (string) ($screenshot['url'] ?? $screenshot['optimized']['large']['path'] ?? ''));
    }

    /**
     * Collect all public-disk paths referenced by a screenshots array.
     *
     * @param  array<int, mixed>|null  $screenshots
     * @return array<int, string>
     */
    public static function screenshotStoragePaths(?array $screenshots): array
    {
        $paths = [];

        foreach ($screenshots ?? [] as $screenshot) {
            if (! is_array($screenshot)) {
                continue;
            }

            if (is_array($screenshot['optimized'] ?? null)) {
                foreach ($screenshot['optimized'] as $variant) {
                    if (is_array($variant) && isset($variant['path']) && is_string($variant['path']) && $variant['path'] !== '') {
                        $paths[] = $variant['path'];
                    }
                }
            }

            foreach (['url', 'thumbnail_url'] as $urlKey) {
                $url = $screenshot[$urlKey] ?? null;
                if (is_string($url) && str_contains($url, '/storage/')) {
                    $paths[] = substr($url, strpos($url, '/storage/') + strlen('/storage/'));
                }
            }
        }

        return array_values(array_unique($paths));
    }

    public function hasThumbnail(): bool
    {
        return ! empty($this->thumb_url) || ! empty($this->screenshots);
    }

    public function getEffectiveThumbnailUrl(): ?string
    {
        return $this->thumb_url ?: ($this->screenshots[0]['url'] ?? null);
    }

    /**
     * Clear all optimized thumbnails
     */
    public function clearOptimizedThumbnails(): void
    {
        if ($this->optimized_thumbnails) {
            foreach ($this->optimized_thumbnails as $variant) {
                if (isset($variant['path'])) {
                    Storage::disk('public')->delete($variant['path']);
                }
            }

            $this->optimized_thumbnails = null;
            if ($this->exists) {
                $this->save();
            }
        }
    }

    /**
     * Clear all optimized screenshots from the screenshots array
     */
    public function clearOptimizedScreenshots(): void
    {
        if (empty($this->screenshots)) {
            return;
        }

        $updatedScreenshots = [];
        $hasOptimized = false;
        $protectedPaths = self::screenshotStoragePaths($this->custom_screenshots);

        foreach ($this->screenshots as $screenshot) {
            if (isset($screenshot['optimized'])) {
                $hasOptimized = true;
                if (is_array($screenshot['optimized'])) {
                    foreach ($screenshot['optimized'] as $variant) {
                        if (
                            is_array($variant)
                            && isset($variant['path'])
                            && ! in_array($variant['path'], $protectedPaths, true)
                        ) {
                            Storage::disk('public')->delete($variant['path']);
                        }
                    }
                }
            }

            // Keep only the original URL, remove optimized data
            $updatedScreenshots[] = ['url' => $screenshot['url']];
        }

        if ($hasOptimized) {
            $this->screenshots = $updatedScreenshots;
            if ($this->exists) {
                $this->save();
            }
        }
    }

    public function getOptimizedThumbnailUrlAttribute(): ?string
    {
        return $this->getThumbnailUrl('default');
    }

    public function getThumbnailUrl(string $variant = 'default'): ?string
    {
        if (! isset($this->optimized_thumbnails[$variant], $this->optimized_thumbnails[$variant]['path'])) {
            return null;
        }

        $path = $this->optimized_thumbnails[$variant]['path'];

        return asset('storage/' . $path);
    }

    public function getFirstScreenshotUrl(string $variant = 'default'): ?string
    {
        if (empty($this->screenshots) || ! isset($this->screenshots[0])) {
            return null;
        }

        $firstScreenshot = $this->screenshots[0];

        // If we have optimized data for this variant, use it
        if (isset($firstScreenshot['optimized'][$variant]['path'])) {
            return asset('storage/' . $firstScreenshot['optimized'][$variant]['path']);
        }

        return null;
    }

    /**
     * Resolve a screenshots array into frontend-ready URLs.
     *
     * @param  array<int, array<string, mixed>>  $screenshots
     * @return array<int, array<string, mixed>>
     */
    public function resolveScreenshots(array $screenshots, string $thumbnailVariant = 'default', string $displayVariant = 'large'): array
    {
        if (empty($screenshots)) {
            return [];
        }

        return array_values(array_filter(array_map(function (array $screenshot) use ($thumbnailVariant, $displayVariant): ?array {
            $displayUrl = $this->getOptimizedScreenshotUrl($screenshot, $displayVariant);
            $thumbnailUrl = $this->getOptimizedScreenshotUrl($screenshot, $thumbnailVariant);

            if (! $displayUrl || ! $thumbnailUrl) {
                return null;
            }

            return [
                'id' => self::screenshotId($screenshot),
                'url' => $displayUrl,
                'thumbnail_url' => $thumbnailUrl,
                'original_url' => $displayUrl,
            ];
        }, $screenshots)));
    }

    /**
     * Get all screenshots
     *
     * @param  string  $variant  The variant of the screenshot to get (small, default, large)
     * @return array The screenshots with optimized URLs if available
     */
    public function getScreenshots(string $variant = 'default'): array
    {
        if (empty($this->screenshots)) {
            return [];
        }

        return $this->resolveScreenshots($this->screenshots, $variant, 'large');
    }

    public function getScreenshotUrl(int $index = 0, string $variant = 'default'): ?string
    {
        if (empty($this->screenshots) || ! isset($this->screenshots[$index])) {
            return null;
        }

        $screenshot = $this->screenshots[$index];

        return $this->getOptimizedScreenshotUrl($screenshot, $variant);
    }

    public function isScreenshotOptimized(int $index = 0): bool
    {
        if (empty($this->screenshots) || ! isset($this->screenshots[$index])) {
            return false;
        }

        return isset($this->screenshots[$index]['optimized']) && ! empty($this->screenshots[$index]['optimized']);
    }

    private function getOptimizedScreenshotUrl(array $screenshot, string $variant): ?string
    {
        if (isset($screenshot['optimized'][$variant]['path'])) {
            return asset('storage/' . $screenshot['optimized'][$variant]['path']);
        }

        return null;
    }
}
