<?php

declare(strict_types=1);

namespace App\Services\Discord;

use App\Models\AdditionRequest;
use App\Models\DiscordServer;
use App\Models\DiscordServerCustomEntry;
use App\Models\DiscordServerDeniedUrl;
use App\Models\DiscordServerGameOverride;
use App\Models\DiscordServerGameVote;
use App\Models\Game;
use App\Services\PlatformDetectionService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;
use RuntimeException;

class FvnBotImportService
{
    public const DEFAULT_SOURCE_CHANNEL_CATEGORIES = [
        '1092898848764071966' => 'finished',
        '1092898792136769586' => 'wip',
        '1092898999637381201' => 'undetermined',
        '1092899070332379196' => 'adjacent',
        '1173616838505144331' => 'other',
    ];

    public function __construct(
        private readonly PlatformDetectionService $platformDetection,
        private readonly DiscordRoutingService $routingService,
        private readonly FvnBotGameMatcher $gameMatcher,
    ) {}

    /**
     * Import or dry-run fvn-bot's JSON catalog for a server.
     *
     * @param  array<string, string>  $sourceChannelCategories  Map of fvn-bot source channel_id -> category (wip|finished|undetermined|adjacent|other)
     * @param  array<string, string>  $targetCategoryChannels  Optional map of category -> target Discord channel_id on $server
     * @return array{
     *     dry_run: bool,
     *     total_files: int,
     *     matched_visible: int,
     *     matched_stub: int,
     *     stubs_classified: int,
     *     overrides_created: int,
     *     custom_entries: int,
     *     unmatched_itch_steam_vns: list<array{slug: string, name: string, url: string, platform: string, category: string, likes: int, dislikes: int}>,
     *     matched_stubs_list: list<array{slug: string, name: string, url: string, game_id: int, game_name: string, category: string}>,
     *     custom_entries_list: list<array{slug: string, name: string, url: string, platform: string, category: string}>,
     *     votes_imported: int,
     *     denied_imported: int,
     *     skipped_files: int,
     *     errors: list<string>,
     * }
     */
    public function import(
        string $botRootPath,
        ?DiscordServer $server = null,
        bool $dryRun = true,
        bool $importUnmatchedAsCustom = false,
        array $sourceChannelCategories = [],
        array $targetCategoryChannels = [],
    ): array {
        $vnsDir = rtrim($botRootPath, '/') . '/vns';
        $globalDir = rtrim($botRootPath, '/') . '/vn_global';

        if (! File::isDirectory($vnsDir)) {
            throw new InvalidArgumentException("fvn-bot vns directory not found: {$vnsDir}");
        }

        if (! $dryRun && ! $server) {
            throw new InvalidArgumentException('A target DiscordServer is required when not running in --dry-run mode.');
        }

        $channelCategories = $this->resolveSourceChannelCategories($botRootPath, $sourceChannelCategories);
        $resolvedTargetChannels = $this->resolveTargetCategoryChannels($server, $targetCategoryChannels);

        $entriesData = $this->readJsonFile("{$globalDir}/entries.json") ?? [[], [], []];
        $abbreviationsMap = $this->readJsonFile("{$globalDir}/abbreviations.json") ?? [];
        $tagsMap = $this->readJsonFile("{$globalDir}/tags.json") ?? [];
        $deniedEntries = $this->readJsonFile("{$globalDir}/denied_entries.json") ?? [];

        $messageLocationMap = is_array($entriesData[1] ?? null) ? $entriesData[1] : [];

        $summary = [
            'dry_run' => $dryRun,
            'total_files' => 0,
            'matched_visible' => 0,
            'matched_stub' => 0,
            'stubs_classified' => 0,
            'overrides_created' => 0,
            'custom_entries' => 0,
            'unmatched_itch_steam_vns' => [],
            'matched_stubs_list' => [],
            'custom_entries_list' => [],
            'votes_imported' => 0,
            'denied_imported' => 0,
            'skipped_files' => 0,
            'errors' => [],
        ];

        $parsedFiles = $this->readEntryFiles($vnsDir, $summary);
        $this->gameMatcher->index(array_column($parsedFiles, 'url'));

        $context = [
            'server' => $server,
            'dry_run' => $dryRun,
            'import_unmatched_as_custom' => $importUnmatchedAsCustom,
            'message_locations' => $messageLocationMap,
            'channel_categories' => $channelCategories,
            'target_channels' => $resolvedTargetChannels,
            'abbreviations' => $abbreviationsMap,
            'tags' => $tagsMap,
        ];

        foreach ($parsedFiles as $parsed) {
            try {
                $this->importEntry($parsed, $context, $summary);
            } catch (RuntimeException $exception) {
                $summary['errors'][] = "{$parsed['bot_slug']}: {$exception->getMessage()}";
            }
        }

        if (is_array($deniedEntries)) {
            $summary['denied_imported'] = $this->importDeniedEntries($deniedEntries, $server, $dryRun);
        }

        return $summary;
    }

    /**
     * @param  array<string, mixed>  $summary
     * @return list<array{bot_slug: string, data: array<string, mixed>, url: string}>
     */
    private function readEntryFiles(string $vnsDir, array &$summary): array
    {
        $files = collect(File::files($vnsDir))
            ->filter(fn ($file) => $file->getExtension() === 'json')
            ->sortBy(fn ($file) => $file->getFilename())
            ->values();

        $parsedFiles = [];
        foreach ($files as $file) {
            $summary['total_files']++;
            $botSlug = $file->getFilenameWithoutExtension();

            try {
                $data = $this->readJsonFile($file->getPathname());
                if (! is_array($data) || empty($data['Page_url']) || empty($data['Name'])) {
                    $summary['skipped_files']++;

                    continue;
                }

                $url = trim((string) $data['Page_url']);
                $parsedFiles[] = [
                    'bot_slug' => $botSlug,
                    'data' => $data,
                    'url' => $url,
                ];
            } catch (RuntimeException $exception) {
                $summary['errors'][] = "{$botSlug}: {$exception->getMessage()}";
            }
        }

        return $parsedFiles;
    }

    /**
     * @param  array{bot_slug: string, data: array<string, mixed>, url: string}  $parsed
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $summary
     */
    private function importEntry(array $parsed, array $context, array &$summary): void
    {
        $botSlug = $parsed['bot_slug'];
        $data = $parsed['data'];
        $url = $parsed['url'];
        [
            'server' => $server,
            'dry_run' => $dryRun,
            'import_unmatched_as_custom' => $importUnmatchedAsCustom,
            'message_locations' => $messageLocationMap,
            'channel_categories' => $channelCategories,
            'target_channels' => $resolvedTargetChannels,
            'abbreviations' => $abbreviationsMap,
            'tags' => $tagsMap,
        ] = $context;

        $name = trim((string) $data['Name']);
        $platform = $this->platformDetection->detectPlatform($url);
        $sourceChannelId = $this->extractSourceChannelId($messageLocationMap[$botSlug] ?? null);
        $category = $this->resolveCategory($sourceChannelId, $channelCategories, (string) ($data['Project_Status'] ?? ''));
        $contentType = $this->categoryToContentType($category);

        $likes = $this->extractSnowflakes($data['Likes'] ?? []);
        $dislikes = $this->extractSnowflakes($data['Dislikes'] ?? []);
        $abbreviations = $this->normalizeAbbreviations($abbreviationsMap[$botSlug] ?? [], $name, $botSlug);
        $tags = $this->normalizeStringList($tagsMap[$botSlug] ?? []);
        $lastAnnouncedAt = $this->parseTimestamp($data['Last_Update_Date'] ?? null);
        $disableFvnLiLink = (bool) ($data['Disable_FVN_Li'] ?? false);

        $matchedGame = $this->gameMatcher->match($url, $platform);

        if ($matchedGame !== null) {
            if ($matchedGame->is_visible) {
                $summary['matched_visible']++;
            } else {
                $summary['matched_stub']++;
                $summary['matched_stubs_list'][] = [
                    'slug' => $botSlug,
                    'name' => $name,
                    'url' => $url,
                    'game_id' => $matchedGame->id,
                    'game_name' => $matchedGame->name,
                    'category' => $category,
                ];
            }

            $voteCount = $this->countUniqueVotes($likes, $dislikes);
            $summary['votes_imported'] += $voteCount;

            $targetChannelId = $resolvedTargetChannels[$category] ?? null;

            if (! $dryRun && $server) {
                $persistResult = $this->persistMatchedGame(
                    server: $server,
                    game: $matchedGame,
                    contentType: $contentType,
                    targetChannelId: $targetChannelId,
                    abbreviations: $abbreviations,
                    tags: $tags,
                    disableFvnLiLink: $disableFvnLiLink,
                    lastAnnouncedAt: $lastAnnouncedAt,
                    likes: $likes,
                    dislikes: $dislikes,
                );
                if ($persistResult['stub_classified']) {
                    $summary['stubs_classified']++;
                }
                if ($persistResult['override_created']) {
                    $summary['overrides_created']++;
                }
            } elseif (! $matchedGame->is_visible && $contentType !== 'visual_novel' && $matchedGame->content_type !== $contentType) {
                $summary['stubs_classified']++;
            }

            return;
        }

        $isCustomCandidate = $platform === 'other'
            || $contentType !== 'visual_novel'
            || $importUnmatchedAsCustom;

        if ($isCustomCandidate) {
            $summary['custom_entries']++;
            $summary['custom_entries_list'][] = [
                'slug' => $botSlug,
                'name' => $name,
                'url' => $url,
                'platform' => $platform,
                'category' => $category,
            ];
            $summary['votes_imported'] += $this->countUniqueVotes($likes, $dislikes);

            if (! $dryRun && $server) {
                $this->persistCustomEntry(
                    server: $server,
                    botSlug: $botSlug,
                    data: $data,
                    url: $url,
                    contentType: $contentType,
                    targetChannelId: $resolvedTargetChannels[$category] ?? null,
                    abbreviations: $abbreviations,
                    tags: $tags,
                    lastAnnouncedAt: $lastAnnouncedAt,
                    likes: $likes,
                    dislikes: $dislikes,
                );
            }
        } else {
            $summary['unmatched_itch_steam_vns'][] = [
                'slug' => $botSlug,
                'name' => $name,
                'url' => $url,
                'platform' => $platform,
                'category' => $category,
                'likes' => count($likes),
                'dislikes' => count($dislikes),
            ];
        }
    }

    /**
     * @param  list<string>  $abbreviations
     * @param  list<string>  $tags
     * @param  list<string>  $likes
     * @param  list<string>  $dislikes
     * @return array{stub_classified: bool, override_created: bool}
     */
    private function persistMatchedGame(
        DiscordServer $server,
        Game $game,
        string $contentType,
        ?string $targetChannelId,
        array $abbreviations,
        array $tags,
        bool $disableFvnLiLink,
        ?Carbon $lastAnnouncedAt,
        array $likes,
        array $dislikes,
    ): array {
        $stubClassified = false;
        $overrideCreated = false;

        DB::transaction(function () use (
            $server,
            $game,
            $contentType,
            $targetChannelId,
            $abbreviations,
            $tags,
            $disableFvnLiLink,
            $lastAnnouncedAt,
            $likes,
            $dislikes,
            &$stubClassified,
            &$overrideCreated,
        ): void {
            $now = now();

            if (! $game->is_visible && $contentType !== 'visual_novel' && $game->content_type !== $contentType) {
                $game->content_type = $contentType;
                $game->saveQuietly();
                $stubClassified = true;
            }

            DB::table('discord_server_games')->upsert(
                [[
                    'discord_server_id' => $server->id,
                    'game_id' => $game->id,
                    'abbreviations' => json_encode($abbreviations, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    'discord_tags' => json_encode($tags, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    'is_fvn_li_link_disabled' => $disableFvnLiLink,
                    'last_announced_at' => $lastAnnouncedAt,
                    'discord_updated_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]],
                ['discord_server_id', 'game_id'],
                ['abbreviations', 'discord_tags', 'is_fvn_li_link_disabled', 'last_announced_at', 'discord_updated_at', 'updated_at'],
            );

            $this->upsertVotes($server->id, $game->id, null, $likes, $dislikes);

            if ($targetChannelId !== null && $server->config !== null) {
                $existingOverride = DiscordServerGameOverride::query()
                    ->where('discord_server_id', $server->id)
                    ->where('game_id', $game->id)
                    ->first();

                if ($existingOverride === null || ! $existingOverride->is_ignored) {
                    $routing = $this->routingService->evaluateRoutes($server, $game, 'new_game');
                    $routedChannelIds = array_keys($routing->targetChannels);

                    if (! $routing->shouldSkip && $routedChannelIds !== [$targetChannelId]) {
                        $channelAllowed = $server->channelIds() === [] || in_array($targetChannelId, $server->channelIds(), true);
                        if ($channelAllowed) {
                            DiscordServerGameOverride::query()->updateOrCreate(
                                [
                                    'discord_server_id' => $server->id,
                                    'game_id' => $game->id,
                                ],
                                [
                                    'is_ignored' => false,
                                    'channel_id' => $targetChannelId,
                                ],
                            );
                            $overrideCreated = true;
                        }
                    }
                }
            }
        });

        return [
            'stub_classified' => $stubClassified,
            'override_created' => $overrideCreated,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $abbreviations
     * @param  list<string>  $tags
     * @param  list<string>  $likes
     * @param  list<string>  $dislikes
     */
    private function persistCustomEntry(
        DiscordServer $server,
        string $botSlug,
        array $data,
        string $url,
        string $contentType,
        ?string $targetChannelId,
        array $abbreviations,
        array $tags,
        ?Carbon $lastAnnouncedAt,
        array $likes,
        array $dislikes,
    ): void {
        DB::transaction(function () use (
            $server,
            $botSlug,
            $data,
            $url,
            $contentType,
            $targetChannelId,
            $abbreviations,
            $tags,
            $lastAnnouncedAt,
            $likes,
            $dislikes,
        ): void {
            $entry = DiscordServerCustomEntry::updateOrCreate(
                [
                    'discord_server_id' => $server->id,
                    'slug' => $botSlug,
                ],
                [
                    'name' => trim((string) $data['Name']),
                    'url' => $url,
                    'normalized_url' => AdditionRequest::normalizeUrl($url),
                    'description' => isset($data['Description']) ? trim((string) $data['Description']) : null,
                    'author_name' => isset($data['Author_Name']) ? trim((string) $data['Author_Name']) : null,
                    'thumbnail_url' => isset($data['Thumbnail_url']) ? trim((string) $data['Thumbnail_url']) : null,
                    'status' => $this->normalizeStatus((string) ($data['Project_Status'] ?? '')),
                    'has_android_support' => $this->parseAndroidSupport($data['Android_Support'] ?? null),
                    'content_type' => $contentType,
                    'channel_id' => $targetChannelId,
                    'abbreviations' => $abbreviations,
                    'discord_tags' => $tags,
                    'last_announced_at' => $lastAnnouncedAt,
                ],
            );

            $this->upsertVotes($server->id, null, $entry->id, $likes, $dislikes);
        });
    }

    /**
     * @param  list<string>  $likes
     * @param  list<string>  $dislikes
     */
    private function upsertVotes(
        int $serverId,
        ?int $gameId,
        ?int $customEntryId,
        array $likes,
        array $dislikes,
    ): void {
        $voteMap = [];
        foreach ($likes as $userId) {
            $voteMap[$userId] = DiscordServerGameVote::LIKE;
        }
        foreach ($dislikes as $userId) {
            $voteMap[$userId] = DiscordServerGameVote::DISLIKE;
        }

        if ($voteMap === []) {
            return;
        }

        $now = now()->toDateTimeString();
        $rows = [];
        foreach ($voteMap as $userId => $vote) {
            $rows[] = [
                'discord_server_id' => $serverId,
                'game_id' => $gameId,
                'custom_entry_id' => $customEntryId,
                'discord_user_id' => $userId,
                'vote' => $vote,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        $conflictClause = $gameId !== null
            ? '(discord_server_id, game_id, discord_user_id) WHERE game_id IS NOT NULL'
            : '(discord_server_id, custom_entry_id, discord_user_id) WHERE custom_entry_id IS NOT NULL';

        foreach (array_chunk($rows, 500) as $chunk) {
            $placeholders = [];
            $bindings = [];
            foreach ($chunk as $row) {
                $placeholders[] = '(?, ?, ?, ?, ?, ?, ?)';
                $bindings[] = $row['discord_server_id'];
                $bindings[] = $row['game_id'];
                $bindings[] = $row['custom_entry_id'];
                $bindings[] = $row['discord_user_id'];
                $bindings[] = $row['vote'];
                $bindings[] = $row['created_at'];
                $bindings[] = $row['updated_at'];
            }

            $sql = 'INSERT INTO discord_server_game_votes '
                . '(discord_server_id, game_id, custom_entry_id, discord_user_id, vote, created_at, updated_at) '
                . 'VALUES ' . implode(', ', $placeholders)
                . " ON CONFLICT {$conflictClause} DO UPDATE SET vote = EXCLUDED.vote, updated_at = EXCLUDED.updated_at";

            DB::statement($sql, $bindings);
        }
    }

    /**
     * @param  array<int, mixed>  $deniedEntries
     */
    private function importDeniedEntries(array $deniedEntries, ?DiscordServer $server, bool $dryRun): int
    {
        $seen = [];
        $count = 0;

        foreach ($deniedEntries as $entry) {
            if (! is_array($entry) || empty($entry['url'])) {
                continue;
            }

            $originalUrl = trim((string) $entry['url']);
            $normalizedUrl = AdditionRequest::normalizeUrl($originalUrl);
            if ($normalizedUrl === '' || isset($seen[$normalizedUrl])) {
                continue;
            }
            $seen[$normalizedUrl] = true;
            $count++;

            if ($dryRun || ! $server) {
                continue;
            }

            $deniedAtRaw = $entry['deniedAt'] ?? null;
            $deniedAt = null;
            if (is_numeric($deniedAtRaw)) {
                $ts = (float) $deniedAtRaw;
                // JS Date.now() is in milliseconds
                $deniedAt = Carbon::createFromTimestamp((int) ($ts > 10_000_000_000 ? $ts / 1000 : $ts));
            }

            DiscordServerDeniedUrl::updateOrCreate(
                [
                    'discord_server_id' => $server->id,
                    'normalized_url' => $normalizedUrl,
                ],
                [
                    'original_url' => $originalUrl,
                    'external_id' => isset($entry['id']) ? (string) $entry['id'] : null,
                    'name' => isset($entry['name']) ? (string) $entry['name'] : null,
                    'reason' => trim((string) ($entry['reason'] ?? 'Denied')),
                    'denied_by_discord_id' => isset($entry['deniedBy']) ? (string) $entry['deniedBy'] : null,
                    'requester_discord_id' => isset($entry['requesterId']) ? (string) $entry['requesterId'] : null,
                    'denied_at' => $deniedAt,
                ],
            );
        }

        return $count;
    }

    /**
     * Map each category to its Discord channel ID.
     *
     * @param  array<string, string>  $overrides
     * @return array<string, string>
     */
    private function resolveTargetCategoryChannels(?DiscordServer $server, array $overrides): array
    {
        $inferred = [];

        $rules = $server?->config?->routing_rules ?? [];
        if (is_array($rules)) {
            $ruleIdToCategory = [
                'fvn-catalog-wip' => 'wip',
                'fvn-catalog-finished' => 'finished',
                'fvn-catalog-undetermined' => 'undetermined',
                'fvn-catalog-adjacent' => 'adjacent',
                'fvn-catalog-other' => 'other',
            ];

            foreach ($rules as $rule) {
                if (! is_array($rule) || ($rule['enabled'] ?? false) !== true) {
                    continue;
                }
                $action = $rule['action'] ?? [];
                if (($action['type'] ?? '') !== 'route' || empty($action['channel_id'])) {
                    continue;
                }

                $ruleId = (string) ($rule['id'] ?? '');
                if (isset($ruleIdToCategory[$ruleId])) {
                    $inferred[$ruleIdToCategory[$ruleId]] = (string) $action['channel_id'];
                }
            }
        }

        return array_filter($overrides, fn ($v) => is_string($v) && trim($v) !== '') + $inferred;
    }

    /**
     * @param  array<string, string>  $overrides
     * @return array<string, string>
     */
    private function resolveSourceChannelCategories(string $botRootPath, array $overrides): array
    {
        $map = self::DEFAULT_SOURCE_CHANNEL_CATEGORIES;

        $config = $this->readJsonFile(rtrim($botRootPath, '/') . '/config.json');
        if (is_array($config['channels'] ?? null)) {
            $configMapping = [
                'vn_wip_id' => 'wip',
                'vn_finished_id' => 'finished',
                'vn_undetermined_id' => 'undetermined',
                'adjacent_games_id' => 'adjacent',
                'other_novels_id' => 'other',
            ];
            foreach ($configMapping as $key => $category) {
                $channelId = $config['channels'][$key] ?? null;
                if (is_string($channelId) && $channelId !== '') {
                    $map[$channelId] = $category;
                }
            }
        }

        return $overrides + $map;
    }

    private function extractSourceChannelId(mixed $location): ?string
    {
        if (! is_string($location) || $location === '') {
            return null;
        }

        $parts = explode('-', $location, 2);

        return $parts[0] !== '' ? $parts[0] : null;
    }

    /**
     * @param  array<string, string>  $channelCategories
     */
    private function resolveCategory(?string $sourceChannelId, array $channelCategories, string $rawStatus): string
    {
        if ($sourceChannelId !== null && isset($channelCategories[$sourceChannelId])) {
            return $channelCategories[$sourceChannelId];
        }

        return match (mb_strtolower(trim($rawStatus))) {
            'finished', 'completed' => 'finished',
            'ongoing', 'in development' => 'wip',
            default => 'undetermined',
        };
    }

    private function categoryToContentType(string $category): string
    {
        return match ($category) {
            'adjacent' => 'adjacent',
            'other' => 'other',
            default => 'visual_novel',
        };
    }

    private function normalizeStatus(string $rawStatus): string
    {
        return match (mb_strtolower(trim($rawStatus))) {
            'finished', 'completed' => 'Completed',
            'ongoing', 'in development' => 'In development',
            'hiatus', 'on hold' => 'On hold',
            'canceled', 'cancelled', 'abandoned' => 'Canceled',
            default => 'Undetermined',
        };
    }

    private function parseAndroidSupport(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return in_array(mb_strtolower(trim((string) $value)), ['yes', 'true', '1'], true);
    }

    private function parseTimestamp(mixed $value): ?Carbon
    {
        if (! is_numeric($value)) {
            return null;
        }

        $ts = (float) $value;
        if ($ts <= 0) {
            return null;
        }

        return Carbon::createFromTimestamp((int) ($ts > 10_000_000_000 ? $ts / 1000 : $ts));
    }

    /**
     * @return list<string>
     */
    private function extractSnowflakes(mixed $values): array
    {
        if (! is_array($values)) {
            return [];
        }

        $result = [];
        foreach ($values as $value) {
            $id = trim((string) $value);
            if ($id !== '' && preg_match('/^\d{1,20}$/', $id) === 1) {
                $result[$id] = true;
            }
        }

        return array_keys($result);
    }

    /**
     * @param  list<string>  $likes
     * @param  list<string>  $dislikes
     */
    private function countUniqueVotes(array $likes, array $dislikes): int
    {
        return count(array_unique(array_merge($likes, $dislikes)));
    }

    /**
     * @return list<string>
     */
    private function normalizeAbbreviations(mixed $values, string $name, string $botSlug): array
    {
        $clean = $this->normalizeStringList($values);
        $excluded = [mb_strtolower($name), mb_strtolower($botSlug)];

        return array_values(array_filter(
            $clean,
            fn (string $abbr): bool => ! in_array(mb_strtolower($abbr), $excluded, true),
        ));
    }

    /**
     * @return list<string>
     */
    private function normalizeStringList(mixed $values): array
    {
        if (! is_array($values)) {
            return [];
        }

        $result = [];
        $seen = [];
        foreach ($values as $value) {
            if (! is_string($value)) {
                continue;
            }
            $trimmed = trim($value);
            $key = mb_strtolower($trimmed);
            if ($trimmed === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $result[] = $trimmed;
        }

        return $result;
    }

    private function readJsonFile(string $path): mixed
    {
        if (! File::exists($path)) {
            return null;
        }

        $contents = File::get($path);
        $decoded = json_decode($contents, true, 512, JSON_BIGINT_AS_STRING);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new RuntimeException("Invalid JSON in {$path}: " . json_last_error_msg());
        }

        return $decoded;
    }
}
