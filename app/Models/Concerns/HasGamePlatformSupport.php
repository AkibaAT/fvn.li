<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use InvalidArgumentException;

trait HasGamePlatformSupport
{
    public function scopeByUrl($query, string $url)
    {
        return $query->where(function ($q) use ($url) {
            $q->whereRaw("url->>'itch_io' = ?", [$url])
                ->orWhereRaw("url->>'steam' = ?", [$url])
                ->orWhereRaw("url->>'other' = ?", [$url]);
        });
    }

    public function scopeOrByUrl($query, string $url)
    {
        return $query->orWhere(function ($q) use ($url) {
            $q->whereRaw("url->>'itch_io' = ?", [$url])
                ->orWhereRaw("url->>'steam' = ?", [$url])
                ->orWhereRaw("url->>'other' = ?", [$url]);
        });
    }

    public function scopeByUrlForPlatform($query, string $url, string $platform)
    {
        if (! in_array($platform, ['itch_io', 'steam', 'other'], true)) {
            throw new InvalidArgumentException("Unsupported platform: {$platform}");
        }

        return $query->whereRaw('url->>? = ?', [$platform, $url]);
    }

    public function scopeFromPlatform($query, string $platform)
    {
        return $query->where('platform', $platform);
    }

    public function scopeFromItchio($query)
    {
        return $query->where('platform', 'itch_io');
    }

    public function scopeFromSteam($query)
    {
        return $query->where('platform', 'steam');
    }

    public function scopeFromOther($query)
    {
        return $query->where('platform', 'other');
    }

    public function scopeHasSteam($query)
    {
        return $query->where(function ($q) {
            $q->where('platform', 'steam')
                ->orWhereNotNull('steam_app_id')
                ->orWhereRaw("NULLIF(url->>'steam', '') IS NOT NULL");
        });
    }

    public function scopeHasItchio($query)
    {
        return $query->where(function ($q) {
            $q->where('platform', 'itch_io')
                ->orWhereNotNull('itch_id')
                ->orWhereRaw("NULLIF(url->>'itch_io', '') IS NOT NULL");
        });
    }

    public function scopeOnStorePlatforms($query, array|string $platforms)
    {
        $platforms = array_values(array_unique(array_filter((array) $platforms)));
        if ($platforms === []) {
            return $query;
        }

        return $query->where(function ($q) use ($platforms) {
            foreach ($platforms as $platform) {
                $q->orWhere(function ($branch) use ($platform) {
                    $branch->where('platform', $platform);

                    if ($platform === 'steam') {
                        $branch->orWhereNotNull('steam_app_id')
                            ->orWhereRaw("NULLIF(url->>'steam', '') IS NOT NULL");
                    } elseif ($platform === 'itch_io') {
                        $branch->orWhereNotNull('itch_id')
                            ->orWhereRaw("NULLIF(url->>'itch_io', '') IS NOT NULL");
                    } elseif ($platform === 'other') {
                        $branch->orWhereRaw("NULLIF(url->>'other', '') IS NOT NULL");
                    }
                });
            }
        });
    }

    public function isItchioGame(): bool
    {
        return $this->platform === 'itch_io';
    }

    public function isSteamGame(): bool
    {
        return $this->platform === 'steam';
    }

    public function isOtherGame(): bool
    {
        return $this->platform === 'other';
    }

    public function hasSteam(): bool
    {
        return $this->platform === 'steam'
            || $this->steam_app_id !== null
            || $this->hasUrlForPlatform('steam');
    }

    public function hasItchio(): bool
    {
        return $this->platform === 'itch_io'
            || $this->itch_id !== null
            || $this->hasUrlForPlatform('itch_io');
    }

    public function hasOtherStore(): bool
    {
        return $this->platform === 'other'
            || $this->hasUrlForPlatform('other');
    }

    public function getPlatformName(): string
    {
        return match ($this->platform) {
            'itch_io' => 'itch.io',
            'steam' => 'Steam',
            'other' => 'Other',
            default => 'Unknown',
        };
    }

    /**
     * Ordered list of all store platforms this game is available on (primary first).
     *
     * @return list<string>
     */
    public function getStorePlatforms(): array
    {
        $platforms = [];

        if (in_array($this->platform, ['itch_io', 'steam', 'other'], true)) {
            $platforms[] = $this->platform;
        }

        if ($this->hasItchio() && ! in_array('itch_io', $platforms, true)) {
            $platforms[] = 'itch_io';
        }

        if ($this->hasSteam() && ! in_array('steam', $platforms, true)) {
            $platforms[] = 'steam';
        }

        if ($this->hasOtherStore() && ! in_array('other', $platforms, true)) {
            $platforms[] = 'other';
        }

        return $platforms;
    }

    /**
     * Ordered list of external store links (primary platform first).
     *
     * @return list<array{platform: string, url: string}>
     */
    public function getStoreLinks(): array
    {
        $urls = $this->getAllUrls();
        $orderedPlatforms = [];

        if ($this->platform) {
            $orderedPlatforms[] = $this->platform;
        }

        foreach (['itch_io', 'steam', 'other'] as $platform) {
            if (! in_array($platform, $orderedPlatforms, true)) {
                $orderedPlatforms[] = $platform;
            }
        }

        $links = [];
        foreach ($orderedPlatforms as $platform) {
            $url = $urls[$platform] ?? null;
            if (is_string($url) && trim($url) !== '') {
                $links[] = [
                    'platform' => $platform,
                    'url' => trim($url),
                ];
            }
        }

        return $links;
    }

    public function getUrlForPlatform(string $platform): ?string
    {
        $urls = $this->url ?? [];

        return $urls[$platform] ?? null;
    }

    public function getPrimaryUrl(): ?string
    {
        return $this->platform ? $this->getUrlForPlatform($this->platform) : null;
    }

    public function getAllUrls(): array
    {
        return $this->url ?? [];
    }

    public function hasUrl(string $url): bool
    {
        $target = trim($url);
        if ($target === '') {
            return false;
        }

        foreach ($this->getAllUrls() as $knownUrl) {
            if (is_string($knownUrl) && trim($knownUrl) === $target) {
                return true;
            }
        }

        return false;
    }

    public function setUrlForPlatform(string $platform, string $url): void
    {
        $urls = $this->url ?? [];
        $urls[$platform] = $url;
        $this->url = $urls;
    }

    public function hasUrlForPlatform(string $platform): bool
    {
        $urls = $this->url ?? [];

        return isset($urls[$platform]) && ! empty($urls[$platform]);
    }
}
