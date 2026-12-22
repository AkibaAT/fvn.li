<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Game;
use App\Models\GameJam;
use Dom\HTMLDocument;
use Exception;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

class ItchGameMetadataExtractor
{
    public function __construct(
        private readonly HtmlSanitizerService $sanitizer = new HtmlSanitizerService,
    ) {}

    public function checkForDemo(Game $game, HTMLDocument $doc): void
    {
        $game->has_demo = false;
        if (! $game->is_paid) {
            return;
        }

        $playButton = $doc->querySelector('.play_btn');
        $playInBrowser = $doc->querySelector('a[data-action="play_in_browser"]');
        $hasBrowserPlayable = ($playButton !== null || $playInBrowser !== null);

        $hasFreeDownload = false;
        if (! empty($game->uploads)) {
            foreach ($game->uploads as $uploadData) {
                $filename = strtolower($uploadData['filename'] ?? '');
                $displayName = strtolower($uploadData['display_name'] ?? '');

                $isDemoFile = str_contains($filename, 'demo') ||
                    str_contains($displayName, 'demo') ||
                    str_contains($filename, 'trial') ||
                    str_contains($displayName, 'trial') ||
                    str_contains($filename, 'sample') ||
                    str_contains($displayName, 'sample');

                $isFreeDownload = false;
                $isDemo = false;
                if (isset($uploadData['traits']) && is_array($uploadData['traits'])) {
                    $isFreeDownload = in_array('p_free', $uploadData['traits'], true);
                    $isDemo = in_array('demo', $uploadData['traits'], true);
                }

                if ($isDemoFile || $isFreeDownload || $isDemo) {
                    $hasFreeDownload = true;
                    break;
                }
            }
        }

        $game->has_demo = ($hasBrowserPlayable || $hasFreeDownload);

        Log::info("Demo detection for {$game->name}", [
            'game_id' => $game->id,
            'has_demo' => $game->has_demo,
            'browser_playable' => $hasBrowserPlayable,
            'free_download' => $hasFreeDownload,
            'uploads_count' => count($game->uploads ?? []),
            'uploads' => array_map(function ($upload) {
                $traits = $upload['traits'] ?? [];
                $isDemo = is_array($traits) && in_array('demo', $traits, true);
                $isFree = is_array($traits) && in_array('p_free', $traits, true);

                return [
                    'filename' => $upload['filename'] ?? '',
                    'display_name' => $upload['display_name'] ?? '',
                    'traits' => $traits,
                    'is_demo' => $isDemo,
                    'is_free' => $isFree,
                ];
            }, $game->uploads ?? []),
        ]);
    }

    public function extractFullDescription(Game $game, HTMLDocument $doc, ItchHtmlProcessor $htmlProcessor): void
    {
        $descriptionElement = $doc->querySelector('.formatted_description');
        if ($descriptionElement) {
            $htmlContent = $descriptionElement->innerHTML;
            $processedHtml = $htmlProcessor->process($htmlContent);
            $game->full_description = $this->sanitizer->sanitizeDescription($processedHtml);
            if (empty($game->description)) {
                $game->description = trim(strip_tags($game->full_description ?? ''));
            }
        }
    }

    public function extractScreenshots(Game $game, HTMLDocument $doc): void
    {
        $screenshots = [];
        $existingScreenshotsByUrl = collect($game->screenshots ?? [])
            ->filter(fn ($screenshot) => isset($screenshot['url']))
            ->keyBy('url');

        $carousel = $doc->querySelector('.screenshot_list');
        if ($carousel) {
            $screenshotElements = $carousel->querySelectorAll('a.screenshot_link');
            if (count($screenshotElements) === 0) {
                $screenshotElements = $carousel->querySelectorAll('a[data-image_lightbox="true"]');
            }
            if (count($screenshotElements) === 0) {
                $screenshotElements = $carousel->querySelectorAll('a');
            }
            foreach ($screenshotElements as $element) {
                $imageUrl = $element->getAttribute('href');
                if ($imageUrl) {
                    $thumbnailElement = $element->querySelector('img');
                    $thumbnailUrl = $thumbnailElement ? $thumbnailElement->getAttribute('src') : $imageUrl;
                    if (! preg_match('/\.(jpg|jpeg|png|gif|webp)$/i', $imageUrl)) {
                        continue;
                    }
                    $screenshot = [
                        'url' => $imageUrl,
                        'thumbnail_url' => $thumbnailUrl,
                    ];

                    $existingScreenshot = $existingScreenshotsByUrl->get($imageUrl);
                    if (! empty($existingScreenshot['optimized'])) {
                        $screenshot['optimized'] = $existingScreenshot['optimized'];
                    }

                    $screenshots[] = $screenshot;
                }
            }
        }
        if (! empty($screenshots)) {
            $this->cleanupRemovedScreenshots($game, $screenshots);
            $game->screenshots = $screenshots;
        }
    }

    public function extractCustomCss(Game $game, string $html, ItchCssProcessor $cssProcessor): void
    {
        $customCss = '';
        if (preg_match('/<style[^>]*id="game_theme"[^>]*>([\s\S]*?)<\/style>/i', $html, $matches)) {
            $customCss .= trim($matches[1]) . "\n\n";
            Log::info('Found game theme CSS', ['css' => $matches[1]]);
        }
        if (preg_match('/<style[^>]*id="custom_css"[^>]*>([\s\S]*?)<\/style>/i', $html, $matches)) {
            $customCss .= trim($matches[1]);
            Log::info('Found custom CSS', ['css' => $matches[1]]);
        }
        if (! empty($customCss)) {
            $processedCss = $cssProcessor->process($customCss);
            if (! empty($processedCss)) {
                $customCss = $processedCss;
                Log::info('Processed and scoped CSS', ['css' => $customCss]);
            } else {
                $customCss = null;
                Log::info('CSS processing resulted in empty CSS');
            }
        } else {
            $customCss = null;
            Log::info('No CSS found in HTML');
        }
        Log::info('Setting custom_css attribute', [
            'game_id' => $game->id,
            'game_name' => $game->name,
            'css_length' => strlen($customCss ?? ''),
            'css_value' => $customCss,
        ]);
        $game->custom_css = $customCss;
    }

    public function extractGameJamInfo(Game $game, HTMLDocument $doc): void
    {
        $candidates = [];
        $seenUrls = [];

        foreach ($doc->querySelectorAll('.game_jam_info a[href*="/jam/"], li.jam_entry a[href*="/jam/"]') as $link) {
            $this->collectJamCandidate($link, $candidates, $seenUrls);
        }

        foreach ($doc->querySelectorAll('a[href*="/jam/"]') as $link) {
            if ($this->isInsideIgnoredJamContainer($link)) {
                continue;
            }

            $href = trim((string) $link->getAttribute('href'));
            $text = trim($link->textContent);

            if (! str_contains($href, '/rate/') && ! str_starts_with($text, 'Submission to ')) {
                continue;
            }

            $this->collectJamCandidate($link, $candidates, $seenUrls);
        }

        if ($candidates === []) {
            return;
        }

        $pendingJams = $game->pendingGameJamId ?? [];

        foreach ($candidates as $candidate) {
            try {
                $safeJamUrl = GameJam::normalizeAndValidateJamUrl($candidate['url']);
                $jamName = $this->resolveJamName($candidate['text'], $safeJamUrl);
                $gameJam = GameJam::findOrCreateFromUrl($safeJamUrl, $jamName);
            } catch (InvalidArgumentException $e) {
                Log::warning('Discarded non-itch game jam URL', [
                    'game_id' => $game->id,
                    'game_name' => $game->name,
                    'jam_url' => $candidate['url'],
                    'error' => $e->getMessage(),
                ]);

                continue;
            }

            if (! in_array($gameJam->id, $pendingJams, true)) {
                $pendingJams[] = $gameJam->id;
            }

            Log::info('Found game jam for game', [
                'game_id' => $game->id,
                'game_name' => $game->name,
                'game_exists' => $game->exists,
                'jam_id' => $gameJam->id,
                'jam_name' => $gameJam->name,
                'pending_association' => true,
            ]);
        }

        $game->pendingGameJamId = $pendingJams;
    }

    /**
     * @param  array<int, array{url: string, text: string}>  $candidates
     * @param  array<string, bool>  $seenUrls
     */
    private function collectJamCandidate(mixed $link, array &$candidates, array &$seenUrls): void
    {
        $href = trim((string) $link->getAttribute('href'));
        if ($href === '') {
            return;
        }

        $url = $this->normalizeRawJamHref($href);
        if (isset($seenUrls[$url])) {
            return;
        }

        $seenUrls[$url] = true;
        $candidates[] = [
            'url' => $url,
            'text' => trim($link->textContent),
        ];
    }

    private function normalizeRawJamHref(string $href): string
    {
        if (preg_match('|(https?://[^/]+/jam/[^/]+)/rate/|', $href, $matches)) {
            return $matches[1];
        }

        if (str_starts_with($href, 'http')) {
            return $href;
        }

        return 'https://itch.io' . (str_starts_with($href, '/') ? $href : '/' . $href);
    }

    private function resolveJamName(string $linkText, string $safeJamUrl): string
    {
        $cleanText = trim((string) preg_replace('/^Submission to\s+/i', '', $linkText));
        $cleanText = trim((string) preg_replace('/\s+/', ' ', $cleanText));

        if ($cleanText !== '' && ! in_array(strtolower($cleanText), ['jam', 'jam page', 'view jam', 'view submission', 'submission', 'rate'], true)) {
            return $cleanText;
        }

        $path = parse_url($safeJamUrl, PHP_URL_PATH) ?: '';
        $parts = explode('/', trim($path, '/'));
        $slug = end($parts) ?: 'unknown-game-jam';

        return ucwords(str_replace('-', ' ', $slug));
    }

    private function isInsideIgnoredJamContainer(mixed $element): bool
    {
        $ignoredClasses = [
            'formatted_description',
            'user_formatted',
            'community_post',
            'post_body',
            'comment',
            'game_comments_widget',
            'jam_banner',
            'promo_banner',
            'header_banner',
        ];

        $current = $element->parentElement ?? null;
        while ($current !== null) {
            $classAttr = (string) $current->getAttribute('class');
            if ($classAttr !== '') {
                $classes = preg_split('/\s+/', trim($classAttr)) ?: [];
                if (array_intersect($classes, $ignoredClasses) !== []) {
                    return true;
                }
            }

            $current = $current->parentElement ?? null;
        }

        return false;
    }

    private function cleanupRemovedScreenshots(Game $game, array $newScreenshots): void
    {
        if (empty($game->screenshots)) {
            return;
        }
        $newUrls = collect($newScreenshots)->pluck('url')->toArray();
        $cleanupScreenshots = [];
        $keptScreenshots = [];
        foreach ($game->screenshots as $currentScreenshot) {
            $shouldCleanup = false;
            if (! in_array($currentScreenshot['url'], $newUrls, true)) {
                $shouldCleanup = true;
            }
            if ($shouldCleanup) {
                $cleanupScreenshots[] = $currentScreenshot;
            } else {
                $keptScreenshots[] = $currentScreenshot;
            }
        }
        foreach ($cleanupScreenshots as $screenshot) {
            if (! empty($screenshot['optimized'])) {
                $this->cleanupScreenshotOptimizedImages($game, $screenshot, $keptScreenshots);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $screenshot
     * @param  array<int, array<string, mixed>>  $keptScreenshots
     */
    private function cleanupScreenshotOptimizedImages(Game $game, array $screenshot, array $keptScreenshots = []): void
    {
        try {
            $preservedPaths = array_values(array_unique([
                ...Game::screenshotStoragePaths($keptScreenshots),
                ...Game::screenshotStoragePaths($game->custom_screenshots),
            ]));

            if (($screenshot['optimized'] ?? null) === true) {
                $preservedPrefixes = [];
                foreach ([...$keptScreenshots, ...($game->custom_screenshots ?? [])] as $kept) {
                    if (is_array($kept) && isset($kept['url']) && is_string($kept['url'])) {
                        $keptUrlHash = substr(md5($kept['url']), 0, 8);
                        $preservedPrefixes[] = "screenshots/{$game->id}_screenshot_{$keptUrlHash}_";
                    }
                }

                foreach (Storage::disk('public')->files('screenshots') as $file) {
                    if (! str_starts_with($file, "screenshots/{$game->id}_screenshot_")) {
                        continue;
                    }
                    if (in_array($file, $preservedPaths, true)) {
                        continue;
                    }
                    foreach ($preservedPrefixes as $prefix) {
                        if (str_starts_with($file, $prefix)) {
                            continue 2;
                        }
                    }
                    Storage::disk('public')->delete($file);
                    Log::info('Cleaned up legacy optimized screenshot', [
                        'game_id' => $game->id,
                        'file' => $file,
                    ]);
                }

                return;
            }

            foreach ($screenshot['optimized'] ?? [] as $variant) {
                if (isset($variant['path']) && ! in_array($variant['path'], $preservedPaths, true)) {
                    Storage::disk('public')->delete($variant['path']);
                    Log::info('Cleaned up optimized screenshot', [
                        'game_id' => $game->id,
                        'file' => $variant['path'],
                    ]);
                }
            }
        } catch (Exception $e) {
            Log::error('Failed to cleanup optimized screenshot images', [
                'game_id' => $game->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
