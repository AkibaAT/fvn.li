<?php

declare(strict_types=1);

namespace App\Services\Discord;

use App\Models\AdditionRequest;
use App\Models\Game;
use App\Services\PlatformDetectionService;
use Illuminate\Support\Facades\DB;

class FvnBotGameMatcher
{
    /** @var array<string, Game> */
    private array $gamesByNormalizedUrl = [];

    /** @var array<string, Game> */
    private array $gamesBySteamAppId = [];

    /** @var array<string, Game> */
    private array $gamesByItchioId = [];

    public function __construct(private readonly PlatformDetectionService $platformDetection) {}

    public function match(string $url, ?string $platform = null): ?Game
    {
        if (
            $this->gamesByNormalizedUrl === []
            && $this->gamesBySteamAppId === []
            && $this->gamesByItchioId === []
        ) {
            $this->index([$url]);
        }

        $platform ??= $this->platformDetection->detectPlatform($url);

        if ($platform === 'steam') {
            $steamAppId = $this->platformDetection->extractSteamAppId($url);
            if ($steamAppId !== null && isset($this->gamesBySteamAppId[$steamAppId])) {
                return $this->gamesBySteamAppId[$steamAppId];
            }
        }

        $normalized = AdditionRequest::normalizeUrl($url);
        if ($normalized !== '' && isset($this->gamesByNormalizedUrl[$normalized])) {
            return $this->gamesByNormalizedUrl[$normalized];
        }

        if ($platform === 'itch_io') {
            $itchioId = $this->platformDetection->extractItchioId($url);
            if ($itchioId !== null) {
                $key = mb_strtolower($itchioId);
                if (isset($this->gamesByItchioId[$key])) {
                    return $this->gamesByItchioId[$key];
                }
            }
        }

        return null;
    }

    /**
     * Index only candidate games matching the input URLs.
     *
     * @param  list<string>  $urls
     */
    public function index(array $urls = []): void
    {
        $this->gamesByNormalizedUrl = [];
        $this->gamesBySteamAppId = [];
        $this->gamesByItchioId = [];

        if ($urls === []) {
            return;
        }

        $steamAppIds = [];
        $normalizedUrls = [];

        foreach ($urls as $url) {
            $normalized = AdditionRequest::normalizeUrl($url);
            if ($normalized !== '') {
                $normalizedUrls[$normalized] = true;
            }

            $platform = $this->platformDetection->detectPlatform($url);
            if ($platform === 'steam') {
                $appId = $this->platformDetection->extractSteamAppId($url);
                if ($appId !== null && ctype_digit($appId)) {
                    $steamAppIds[(int) $appId] = true;
                }
            } elseif ($platform === 'itch_io') {
                $itchioId = $this->platformDetection->extractItchioId($url);
                if ($itchioId !== null) {
                    [$creator, $gameSlug] = explode('/', mb_strtolower($itchioId), 2);
                    $normalizedUrls["{$creator}.itch.io/{$gameSlug}"] = true;
                }
            }
        }

        $candidateIds = [];

        if ($steamAppIds !== []) {
            foreach (array_chunk(array_keys($steamAppIds), 500) as $chunk) {
                foreach (DB::table('games')->whereIn('steam_app_id', $chunk)->pluck('id') as $id) {
                    $candidateIds[(int) $id] = true;
                }
            }
        }

        if ($normalizedUrls !== []) {
            $normalizeSql = "LOWER(RTRIM(REGEXP_REPLACE(REGEXP_REPLACE(COALESCE(%s, ''), '^https?://(www\\.)?', '', 'i'), '[?#].*$', ''), '/'))";
            $itchExpr = sprintf($normalizeSql, "url->>'itch_io'");
            $steamExpr = sprintf($normalizeSql, "url->>'steam'");
            $otherExpr = sprintf($normalizeSql, "url->>'other'");

            foreach (array_chunk(array_keys($normalizedUrls), 500) as $chunk) {
                $placeholders = implode(', ', array_fill(0, count($chunk), '?'));
                $rows = DB::select(
                    "SELECT id FROM games WHERE {$itchExpr} IN ({$placeholders}) OR {$steamExpr} IN ({$placeholders}) OR {$otherExpr} IN ({$placeholders})",
                    [...$chunk, ...$chunk, ...$chunk],
                );
                foreach ($rows as $row) {
                    $candidateIds[(int) $row->id] = true;
                }
            }
        }

        if ($candidateIds === []) {
            return;
        }

        $games = Game::query()
            ->select(['id', 'name', 'slug', 'platform', 'status', 'is_visible', 'is_nsfw', 'is_paid', 'developer', 'source_language_id', 'content_type', 'steam_app_id', 'url'])
            ->with('tags:id,name')
            ->whereIn('id', array_keys($candidateIds))
            ->orderByDesc('is_visible')
            ->orderBy('id')
            ->get();

        foreach ($games as $game) {
            if ($game->steam_app_id !== null && ! isset($this->gamesBySteamAppId[(string) $game->steam_app_id])) {
                $this->gamesBySteamAppId[(string) $game->steam_app_id] = $game;
            }

            $gameUrls = is_array($game->url) ? $game->url : [];
            foreach ($gameUrls as $platformKey => $rawUrl) {
                if (! is_string($rawUrl) || trim($rawUrl) === '') {
                    continue;
                }

                $normalized = AdditionRequest::normalizeUrl($rawUrl);
                if ($normalized !== '' && ! isset($this->gamesByNormalizedUrl[$normalized])) {
                    $this->gamesByNormalizedUrl[$normalized] = $game;
                }

                if ($platformKey === 'itch_io' || str_contains($rawUrl, 'itch.io')) {
                    $itchioId = $this->platformDetection->extractItchioId($rawUrl);
                    if ($itchioId !== null) {
                        $key = mb_strtolower($itchioId);
                        if (! isset($this->gamesByItchioId[$key])) {
                            $this->gamesByItchioId[$key] = $game;
                        }
                    }
                }

                if ($platformKey === 'steam' || str_contains($rawUrl, 'steampowered.com')) {
                    $steamAppId = $this->platformDetection->extractSteamAppId($rawUrl);
                    if ($steamAppId !== null && ! isset($this->gamesBySteamAppId[$steamAppId])) {
                        $this->gamesBySteamAppId[$steamAppId] = $game;
                    }
                }
            }
        }
    }
}
