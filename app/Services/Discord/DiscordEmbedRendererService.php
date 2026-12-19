<?php

declare(strict_types=1);

namespace App\Services\Discord;

use App\Models\DiscordNotificationHistory;
use App\Models\DiscordServer;
use App\Models\DiscordServerCustomEntry;
use App\Models\DiscordServerGameVote;
use App\Models\Game;
use App\Models\GameVersion;
use Carbon\Carbon;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class DiscordEmbedRendererService
{
    private const PRESERVED_DISCORD_TOKEN_PREFIX = '__discord_token_';

    public static function validationRules(string $key, string $presence = 'nullable'): array
    {
        $rules = [$key => "{$presence}|array:title,type,description,url,color,timestamp,fields,footer,author,thumbnail,image,video,provider"];
        foreach (['title', 'description', 'url', 'timestamp', 'footer.text', 'footer.icon_url', 'author.name', 'author.url', 'author.icon_url', 'thumbnail.url', 'image.url'] as $field) {
            $rules["{$key}.{$field}"] = 'sometimes|nullable|string';
        }
        $rules["{$key}.color"] = 'sometimes|integer:strict|between:0,16777215';
        foreach (['footer', 'author', 'thumbnail', 'image'] as $field) {
            $rules["{$key}.{$field}"] = 'sometimes|nullable|array';
        }
        $rules["{$key}.fields"] = 'sometimes|array';
        $rules["{$key}.fields.*"] = 'required|array';
        $rules["{$key}.fields.*.name"] = 'present|nullable|string';
        $rules["{$key}.fields.*.value"] = 'present|nullable|string';
        $rules["{$key}.fields.*.inline"] = 'sometimes|boolean:strict';

        return $rules;
    }

    public function renderPayload(DiscordServer $server, Game $game, string $type, ?GameVersion $version = null, ?array $template = null): array
    {
        $config = $server->config;
        $template ??= $type === 'new_game' ? $config?->new_game_embed : $config?->update_embed;
        if ($template === []) {
            $template = null;
        }
        $payload = [];
        if ($config?->notification_format === 'custom') {
            $payload['content'] = $this->renderText($config->formatNotification($game, $type), $game, $type, $version, $server);
        }
        if ($template === null && $config?->notification_format !== 'custom') {
            $template = $type === 'new_game' ? $this->getDefaultNewGameEmbed() : $this->getDefaultUpdateEmbed();
            if ($config && ! $config->include_thumbnail) {
                unset($template['thumbnail']);
            }
            if ($type === 'new_game' && $config && ! $config->include_game_description) {
                unset($template['description']);
            } elseif ($type === 'update' && $config?->include_game_description) {
                $template['description'] .= "\n\n{game.description}";
            }
            if ($config?->notification_format === 'detailed') {
                $template['fields'][] = ['name' => 'Engine', 'value' => '{game.engine}', 'inline' => true];
                $template['fields'][] = ['name' => 'Tags', 'value' => '{game.tags}', 'inline' => false];
            }
            if ($config?->include_ratings) {
                $template['fields'][] = ['name' => 'Rating', 'value' => '{game.rating} ({game.rating_count} ratings)', 'inline' => true];
            }
        }
        if ($template !== null) {
            $payload['embeds'] = [$this->renderEmbed($template, $game, $type, $version, $server)];
        }
        if ($config?->ping_role_id) {
            $payload['content'] = "<@&{$config->ping_role_id}>\n" . ($payload['content'] ?? '');
        }
        if (isset($payload['content'])) {
            $payload['content'] = mb_strimwidth(trim($payload['content']), 0, 2000, '…');
        }
        if (empty($payload['content']) && empty($payload['embeds'])) {
            $payload['content'] = $this->renderText('{game.name}: {game.url}', $game, $type, $version, $server);
        }

        if ($type === 'new_game' && $config?->has_catalog_buttons) {
            $payload['components'] = $this->buildCatalogButtons('game', $game->id);
        }

        return $payload;
    }

    public function renderCustomEntryPayload(
        DiscordServer $server,
        DiscordServerCustomEntry $entry,
        string $type = 'new_game',
        ?array $template = null,
    ): array {
        $config = $server->config;
        $template ??= $type === 'new_game' ? $config?->new_game_embed : $config?->update_embed;
        if ($template === []) {
            $template = null;
        }

        $variables = $this->buildCustomEntryVariables($entry, $type, $server);
        $template ??= $this->getDefaultCustomEntryEmbed();
        $embed = $this->cleanEmbed($this->substituteRecursive($template, $variables));

        $payload = ['embeds' => [$embed]];
        if ($type === 'new_game' && $config?->has_catalog_buttons) {
            $payload['components'] = $this->buildCatalogButtons('custom', $entry->id);
        }

        return $payload;
    }

    /**
     * Build the staff review card for an update candidate.
     *
     * @param  array{status: string, word_diff: ?int, block_diff: ?int, language: ?string, reason: ?string}  $telemetry
     * @param  array<string, mixed>  $previewPayload
     * @return array<string, mixed>
     */
    public function renderUpdateApprovalPayload(
        DiscordServer $server,
        Game $game,
        GameVersion $version,
        DiscordNotificationHistory $notification,
        array $telemetry,
        ?int $daysSinceLastAnnouncement,
        array $previewPayload,
    ): array {
        $textSummary = match ($telemetry['status']) {
            'available' => sprintf(
                '%s%s words (%s%s dialogue blocks) [%s]',
                ($telemetry['word_diff'] ?? 0) > 0 ? '+' : '',
                number_format((int) ($telemetry['word_diff'] ?? 0)),
                ($telemetry['block_diff'] ?? 0) > 0 ? '+' : '',
                number_format((int) ($telemetry['block_diff'] ?? 0)),
                strtoupper((string) ($telemetry['language'] ?? 'eng')),
            ),
            'no_baseline' => 'Stats extracted (first tracked version, no previous baseline)',
            'pending' => 'Stats still extracting (check devlog or wait)',
            default => 'Stats unavailable (' . ($telemetry['reason'] ?? 'unsupported engine / Steam / disabled') . ', check devlog)',
        };

        $warnings = [];
        if ($telemetry['status'] === 'available' && ($telemetry['word_diff'] ?? 0) <= 0 && ($telemetry['block_diff'] ?? 0) <= 0) {
            $warnings[] = '⚠️ No net new text content detected (likely UX/visual/bugfix update)';
        }

        $cooldownDays = (int) ($server->config?->update_cooldown_days ?? 0);
        if ($cooldownDays > 0 && $daysSinceLastAnnouncement !== null && $daysSinceLastAnnouncement < $cooldownDays) {
            $warnings[] = "⚠️ Last announced {$daysSinceLastAnnouncement} day(s) ago (under {$cooldownDays}-day cooldown)";
        }

        $reviewFields = [
            ['name' => 'Version', 'value' => $version->version ?: 'Unknown', 'inline' => true],
            ['name' => 'Text Content Diff', 'value' => $textSummary, 'inline' => true],
            ['name' => 'Store / Devlog', 'value' => $version->devlog ? "[Read devlog]({$version->devlog})" : ($game->getPrimaryUrl() ?: route('games.show', $game->slug)), 'inline' => true],
        ];

        $reviewEmbed = $this->cleanEmbed([
            'title' => "Update Candidate: {$game->effective_name}",
            'url' => route('games.show', $game->slug),
            'description' => $warnings !== [] ? implode("\n", $warnings) : 'New version detected. Review whether this update adds new text content before publishing.',
            'color' => $warnings !== [] ? 15105570 : 5793266,
            'fields' => $reviewFields,
            'footer' => ['text' => "Notification #{$notification->id} • Target channel: #{$notification->channel_id}"],
            'timestamp' => $version->published_at?->toIso8601String() ?? now()->toIso8601String(),
        ]);

        $embeds = [$reviewEmbed];
        if (! empty($previewPayload['embeds'][0]) && is_array($previewPayload['embeds'][0])) {
            $embeds[] = $previewPayload['embeds'][0];
        }

        return [
            'content' => $version->devlog ?: ($game->getPrimaryUrl() ?? route('games.show', $game->slug)),
            'embeds' => $embeds,
            'components' => $this->buildApprovalButtons($notification->id),
        ];
    }

    /**
     * Compute text diff telemetry against the previous version.
     *
     * @return array{status: string, word_diff: ?int, block_diff: ?int, language: ?string, reason: ?string}
     */
    public function computeVersionTextTelemetry(Game $game, GameVersion $version): array
    {
        if ($game->is_stats_extraction_disabled) {
            return ['status' => 'unavailable', 'word_diff' => null, 'block_diff' => null, 'language' => null, 'reason' => 'stats extraction disabled'];
        }

        if ($version->stats_skipped) {
            return ['status' => 'unavailable', 'word_diff' => null, 'block_diff' => null, 'language' => null, 'reason' => 'unsupported engine or platform'];
        }

        $preferredLang = $game->source_language_id ?: 'eng';
        $currentStats = $version->languageStats()->where('iso_code', $preferredLang)->first()
            ?? ($preferredLang !== 'eng' ? $version->languageStats()->where('iso_code', 'eng')->first() : null);

        if (! $currentStats) {
            if ($version->stats_completed_at === null && $version->stats_error === null) {
                return ['status' => 'pending', 'word_diff' => null, 'block_diff' => null, 'language' => null, 'reason' => null];
            }

            return ['status' => 'unavailable', 'word_diff' => null, 'block_diff' => null, 'language' => null, 'reason' => $version->stats_error ?: 'no language stats extracted'];
        }

        $langCode = $currentStats->iso_code;
        $publishedAt = $version->published_at;
        $previous = $game->gameVersions()
            ->where('id', '!=', $version->id)
            ->when($publishedAt !== null, fn ($query) => $query->where(fn ($q) => $q->where('published_at', '<', $publishedAt)
                ->orWhere(fn ($q2) => $q2->where('published_at', $publishedAt)->where('id', '<', $version->id))))
            ->when($publishedAt === null, fn ($query) => $query->where('id', '<', $version->id))
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->first();

        $previousStats = $previous?->languageStats()->where('iso_code', $langCode)->first();
        if (! $previousStats) {
            return ['status' => 'no_baseline', 'word_diff' => null, 'block_diff' => null, 'language' => $langCode, 'reason' => null];
        }

        return [
            'status' => 'available',
            'word_diff' => (int) $currentStats->words - (int) $previousStats->words,
            'block_diff' => (int) $currentStats->blocks - (int) $previousStats->blocks,
            'language' => $langCode,
            'reason' => null,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function buildCatalogButtons(string $targetType, int $targetId): array
    {
        return [[
            'type' => 1,
            'components' => [
                ['type' => 2, 'style' => 2, 'custom_id' => "vn_vote:like:{$targetType}:{$targetId}", 'emoji' => ['name' => '👍']],
                ['type' => 2, 'style' => 2, 'custom_id' => "vn_vote:dislike:{$targetType}:{$targetId}", 'emoji' => ['name' => '👎']],
                ['type' => 2, 'style' => 2, 'custom_id' => "vn_vote:clear:{$targetType}:{$targetId}", 'emoji' => ['name' => '❌']],
                ['type' => 2, 'style' => 2, 'custom_id' => "vn_edit:{$targetType}:{$targetId}", 'emoji' => ['name' => '✏']],
            ],
        ]];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function buildApprovalButtons(int $notificationId): array
    {
        return [[
            'type' => 1,
            'components' => [
                ['type' => 2, 'style' => 3, 'custom_id' => "news_approve:{$notificationId}", 'label' => 'Approve & Publish'],
                ['type' => 2, 'style' => 1, 'custom_id' => "news_edit:{$notificationId}", 'label' => 'Edit & Publish'],
                ['type' => 2, 'style' => 4, 'custom_id' => "news_dismiss:{$notificationId}", 'label' => 'Dismiss'],
            ],
        ]];
    }

    public function renderEmbed(
        array $template,
        Game $game,
        string $notificationType,
        ?GameVersion $gameVersion = null,
        ?DiscordServer $server = null,
    ): array {
        Validator::make(['embed' => $template], self::validationRules('embed'))->validate();
        $variables = $this->buildVariables($game, $notificationType, $gameVersion, $server);

        $embed = $this->substituteRecursive($template, $variables);

        $embed = $this->cleanEmbed($embed);

        return $embed;
    }

    public function renderText(
        string $template,
        Game $game,
        string $notificationType,
        ?GameVersion $gameVersion = null,
        ?DiscordServer $server = null,
    ): string {
        $variables = $this->buildVariables($game, $notificationType, $gameVersion, $server);

        return str_replace(array_keys($variables), array_values($variables), $template);
    }

    public function getDefaultNewGameEmbed(): array
    {
        return [
            'title' => '{game.name}',
            'url' => '{game.url}',
            'description' => '{game.description}',
            'color' => 5763719,
            'fields' => [
                ['name' => 'Status', 'value' => '{game.status}', 'inline' => true],
                ['name' => 'Developer', 'value' => '{game.developer}', 'inline' => true],
                ['name' => 'Price', 'value' => '{game.price}', 'inline' => true],
            ],
            'thumbnail' => ['url' => '{game.thumbnail}'],
            'footer' => ['text' => 'New on fvn.li', 'icon_url' => 'https://fvn.li/favicon.ico'],
            'timestamp' => '{version.published_at_iso}',
        ];
    }

    public function getDefaultUpdateEmbed(): array
    {
        return [
            'title' => '{game.name}',
            'url' => '{game.url}',
            'description' => 'Version **{version.name}** has been released!',
            'color' => 5793266,
            'fields' => [
                ['name' => 'Version', 'value' => '{version.name}', 'inline' => true],
                ['name' => 'Released', 'value' => '{version.published_at_discord}', 'inline' => true],
                ['name' => 'Devlog', 'value' => '{version.devlog_markdown}', 'inline' => true],
            ],
            'thumbnail' => ['url' => '{game.thumbnail}'],
            'footer' => ['text' => 'fvn.li', 'icon_url' => 'https://fvn.li/favicon.ico'],
            'timestamp' => '{version.published_at_iso}',
        ];
    }

    public function buildVariables(
        Game $game,
        string $notificationType,
        ?GameVersion $gameVersion = null,
        ?DiscordServer $server = null,
    ): array {
        $gameUrl = route('games.show', $game->slug);
        $thumbnail = $game->optimized_thumbnail_url ?? $game->thumb_url;
        $developer = $this->resolveDeveloperName($game);
        $screenshot = null;
        if ($game->screenshots && is_array($game->screenshots) && count($game->screenshots) > 0) {
            $first = $game->screenshots[0];
            $screenshot = is_array($first) ? ($first['url'] ?? $first['small'] ?? null) : $first;
        }

        $tags = $game->tags->pluck('name')->implode(', ');

        $platforms = collect(array_filter([
            isset($game->url['itch_io']) ? 'itch.io' : null,
            isset($game->url['steam']) ? 'Steam' : null,
            isset($game->url['other']) ? 'Other' : null,
        ]))->implode(', ');

        $price = 'Free';
        if ($game->is_paid && $game->min_price) {
            $price = $game->formatted_current_price ?? ('$' . number_format($game->min_price, 2));
        }

        $wordCount = $game->english_word_count ? number_format($game->english_word_count) : '';
        $primaryUrl = $game->getPrimaryUrl() ?? '';

        $serverMeta = $server
            ? DB::table('discord_server_games')
                ->where('discord_server_id', $server->id)
                ->where('game_id', $game->id)
                ->first()
            : null;

        $likesCount = 0;
        $dislikesCount = 0;
        if ($server) {
            $voteCounts = DiscordServerGameVote::query()
                ->where('discord_server_id', $server->id)
                ->where('game_id', $game->id)
                ->selectRaw('vote, COUNT(*) as total')
                ->groupBy('vote')
                ->pluck('total', 'vote');
            $likesCount = (int) ($voteCounts[DiscordServerGameVote::LIKE] ?? 0);
            $dislikesCount = (int) ($voteCounts[DiscordServerGameVote::DISLIKE] ?? 0);
        }

        $abbreviations = $this->decodeJsonList($serverMeta?->abbreviations);
        $discordTags = $this->decodeJsonList($serverMeta?->discord_tags);
        $disableFvnLiLink = (bool) ($serverMeta?->is_fvn_li_link_disabled ?? false);
        $lastAnnouncedAt = $serverMeta?->last_announced_at ? Carbon::parse($serverMeta->last_announced_at) : null;

        $catalogRow = $server
            ? DB::table('discord_catalog_messages')
                ->where('discord_server_id', $server->id)
                ->where('game_id', $game->id)
                ->whereNotNull('discord_message_id')
                ->first()
            : null;
        $catalogMessageUrl = ($server && $catalogRow?->discord_channel_id && $catalogRow?->discord_message_id)
            ? "https://discord.com/channels/{$server->discord_server_id}/{$catalogRow->discord_channel_id}/{$catalogRow->discord_message_id}"
            : '';

        $androidSupport = (bool) ($game->latestVersion?->is_android ?? $game->is_android ?? false);

        $variables = [
            '{game.name}' => $game->effective_name ?? $game->name,
            '{game.slug}' => $game->slug,
            '{game.url}' => $gameUrl,
            '{game.primary_url}' => $primaryUrl ?: $gameUrl,
            '{game.fvn_li_link_markdown}' => (! $disableFvnLiLink && $game->isPublicContent()) ? "[View on FVN.li]({$gameUrl})" : '',
            '{game.description}' => $game->effective_description ?? $game->description ?? '',
            '{game.status}' => $game->status ?? '',
            '{game.thumbnail}' => $thumbnail ?? '',
            '{game.screenshot}' => $screenshot ?? '',
            '{game.rating}' => $game->rating_score ? (string) round($game->rating_score, 1) : '',
            '{game.rating_count}' => $game->rating_count ? (string) $game->rating_count : '',
            '{game.developer}' => $developer,
            '{game.engine}' => $game->game_engine ?? '',
            '{game.platform}' => $game->platform ?? '',
            '{game.platforms}' => $platforms,
            '{game.tags}' => $tags,
            '{game.nsfw_label}' => $game->is_nsfw ? 'NSFW' : '',
            '{game.price}' => $price,
            '{game.word_count}' => $wordCount,
            '{game.language}' => $game->sourceLanguage ? $game->sourceLanguage->ref_name : '',
            '{game.has_android_support}' => $androidSupport ? 'Yes' : 'No',
            '{game.discord_likes}' => (string) $likesCount,
            '{game.discord_dislikes}' => (string) $dislikesCount,
            '{game.abbreviations}' => implode(' | ', $abbreviations),
            '{game.discord_tags}' => implode(' | ', $discordTags),
            '{game.last_announced_at_iso}' => $lastAnnouncedAt?->toIso8601String() ?? ($gameVersion?->published_at?->toIso8601String() ?? ''),
            '{game.last_announced_at_discord}' => $lastAnnouncedAt ? '<t:' . $lastAnnouncedAt->timestamp . ':f>' : '',
            '{game.catalog_message_url}' => $catalogMessageUrl,
            '{notification.type}' => $notificationType === 'new_game' ? 'New Game' : 'Update',
            '{server.name}' => $server?->discord_server_name ?? '',
        ];

        if ($gameVersion) {
            $publishedAt = $gameVersion->published_at;
            $engStats = $gameVersion->languageStats()->where('iso_code', 'eng')->first();
            $previous = $game->gameVersions()->where('id', '!=', $gameVersion->id)
                ->where(fn ($query) => $query->where('published_at', '<', $publishedAt)
                    ->orWhere(fn ($query) => $query->where('published_at', $publishedAt)->where('id', '<', $gameVersion->id)))
                ->orderByDesc('published_at')->orderByDesc('id')->first();
            $previousStats = $previous?->languageStats()->where('iso_code', 'eng')->first();
            $wordDiff = $engStats && $previousStats ? $engStats->words - $previousStats->words : null;
            $blockDiff = $engStats && $previousStats ? $engStats->blocks - $previousStats->blocks : null;

            $variables['{version.name}'] = $gameVersion->version ?? '';
            $variables['{version.published_at}'] = $publishedAt?->format('F j, Y') ?? '';
            $variables['{version.published_at_discord}'] = $publishedAt ? '<t:' . $publishedAt->timestamp . ':f>' : '';
            $variables['{version.published_at_iso}'] = $publishedAt?->toIso8601String() ?? '';
            $variables['{version.devlog_url}'] = $gameVersion->devlog ?? '';
            $variables['{version.devlog_markdown}'] = $gameVersion->devlog ? '[Read devlog](' . $gameVersion->devlog . ')' : '';
            $variables['{version.devlog_title}'] = $gameVersion->version ? "Version {$gameVersion->version}" : 'New Update';
            $variables['{version.word_count_diff}'] = $wordDiff === null ? '' : ($wordDiff > 0 ? '+' : '') . number_format($wordDiff);
            $variables['{version.block_count_diff}'] = $blockDiff === null ? '' : ($blockDiff > 0 ? '+' : '') . number_format($blockDiff);
        } else {
            $variables['{version.name}'] = '';
            $variables['{version.published_at}'] = '';
            $variables['{version.published_at_discord}'] = '';
            $variables['{version.published_at_iso}'] = '';
            $variables['{version.devlog_url}'] = '';
            $variables['{version.devlog_markdown}'] = '';
            $variables['{version.devlog_title}'] = '';
            $variables['{version.word_count_diff}'] = '';
            $variables['{version.block_count_diff}'] = '';
        }

        return $variables;
    }

    /**
     * @return array<string, mixed>
     */
    private function getDefaultCustomEntryEmbed(): array
    {
        return [
            'title' => '{game.name}',
            'url' => '{game.primary_url}',
            'description' => '{game.description}',
            'color' => 7506394,
            'fields' => [
                ['name' => 'Current Ratings', 'value' => '👍 {game.discord_likes} - 👎 {game.discord_dislikes}', 'inline' => true],
                ['name' => 'Project Status', 'value' => '{game.status}', 'inline' => true],
                ['name' => 'Android Support', 'value' => '{game.has_android_support}', 'inline' => true],
                ['name' => 'Identifiers', 'value' => '{game.abbreviations}', 'inline' => false],
                ['name' => 'Tags', 'value' => '{game.discord_tags}', 'inline' => false],
            ],
            'image' => ['url' => '{game.thumbnail}'],
            'footer' => ['text' => "Author: {game.developer}\nUse 👍/👎 to rate or ❌ to clear your rating."],
            'timestamp' => '{game.last_announced_at_iso}',
        ];
    }

    /**
     * @return array<string, string>
     */
    private function buildCustomEntryVariables(
        DiscordServerCustomEntry $entry,
        string $notificationType,
        DiscordServer $server,
    ): array {
        $voteCounts = DiscordServerGameVote::query()
            ->where('discord_server_id', $server->id)
            ->where('custom_entry_id', $entry->id)
            ->selectRaw('vote, COUNT(*) as total')
            ->groupBy('vote')
            ->pluck('total', 'vote');

        $likesCount = (int) ($voteCounts[DiscordServerGameVote::LIKE] ?? 0);
        $dislikesCount = (int) ($voteCounts[DiscordServerGameVote::DISLIKE] ?? 0);
        $catalogMessageUrl = ($entry->channel_id && $entry->discord_message_id)
            ? "https://discord.com/channels/{$server->discord_server_id}/{$entry->channel_id}/{$entry->discord_message_id}"
            : '';

        return [
            '{game.name}' => $entry->name,
            '{game.slug}' => $entry->slug,
            '{game.url}' => $entry->url,
            '{game.primary_url}' => $entry->url,
            '{game.fvn_li_link_markdown}' => '',
            '{game.description}' => $entry->description ?? '',
            '{game.status}' => $entry->status ?? '',
            '{game.thumbnail}' => $entry->thumbnail_url ?? '',
            '{game.screenshot}' => '',
            '{game.rating}' => '',
            '{game.rating_count}' => '',
            '{game.developer}' => $entry->author_name ?? '',
            '{game.engine}' => '',
            '{game.platform}' => 'other',
            '{game.platforms}' => 'Other',
            '{game.tags}' => implode(', ', $entry->discord_tags ?? []),
            '{game.nsfw_label}' => '',
            '{game.price}' => '',
            '{game.word_count}' => '',
            '{game.language}' => '',
            '{game.has_android_support}' => $entry->has_android_support ? 'Yes' : 'No',
            '{game.discord_likes}' => (string) $likesCount,
            '{game.discord_dislikes}' => (string) $dislikesCount,
            '{game.abbreviations}' => implode(' | ', $entry->abbreviations ?? []),
            '{game.discord_tags}' => implode(' | ', $entry->discord_tags ?? []),
            '{game.last_announced_at_iso}' => $entry->last_announced_at?->toIso8601String() ?? '',
            '{game.last_announced_at_discord}' => $entry->last_announced_at ? '<t:' . $entry->last_announced_at->timestamp . ':f>' : '',
            '{game.catalog_message_url}' => $catalogMessageUrl,
            '{notification.type}' => $notificationType === 'new_game' ? 'New Game' : 'Update',
            '{server.name}' => $server->discord_server_name ?? '',
            '{version.name}' => '',
            '{version.published_at}' => '',
            '{version.published_at_discord}' => '',
            '{version.published_at_iso}' => '',
            '{version.devlog_url}' => '',
            '{version.devlog_markdown}' => '',
            '{version.devlog_title}' => '',
            '{version.word_count_diff}' => '',
            '{version.block_count_diff}' => '',
        ];
    }

    /**
     * @return list<string>
     */
    private function decodeJsonList(mixed $value): array
    {
        if (is_array($value)) {
            return array_values(array_filter(array_map('strval', $value), fn (string $v): bool => $v !== ''));
        }

        if (is_string($value) && $value !== '') {
            $decoded = json_decode($value, true);
            if (is_array($decoded)) {
                return array_values(array_filter(array_map('strval', $decoded), fn (string $v): bool => $v !== ''));
            }
        }

        return [];
    }

    private function substituteRecursive(array $data, array $variables): array
    {
        $result = [];

        foreach ($data as $key => $value) {
            if (is_string($value)) {
                $result[$key] = str_replace(array_keys($variables), array_values($variables), $value);
            } elseif (is_array($value)) {
                $result[$key] = $this->substituteRecursive($value, $variables);
            } else {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    private function cleanEmbed(array $embed): array
    {
        $embed = $this->sanitizeEmbedTextFields($embed);
        $embed = $this->sanitizeEmbedUrls($embed);
        $embed = $this->removeIncompleteFields($embed);
        $embed = $this->removeEmptyStrings($embed);
        $embed = $this->enforceDiscordLimits($embed);
        foreach (['footer' => 'text', 'author' => 'name', 'image' => 'url', 'thumbnail' => 'url'] as $object => $required) {
            if (empty($embed[$object][$required])) {
                unset($embed[$object]);
            }
        }

        return $embed;
    }

    private function sanitizeEmbedUrls(array $embed): array
    {
        foreach (['url', 'author.url', 'thumbnail.url', 'image.url', 'footer.icon_url', 'author.icon_url'] as $path) {
            $url = data_get($embed, $path);
            $parts = is_string($url) ? parse_url($url) : false;
            if (! is_array($parts)
                || ! in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
                || empty($parts['host'])) {
                Arr::forget($embed, $path);
            }
        }

        return $embed;
    }

    private function removeIncompleteFields(array $embed): array
    {
        if (! isset($embed['fields']) || ! is_array($embed['fields'])) {
            return $embed;
        }

        $embed['fields'] = array_values(array_filter($embed['fields'], function (mixed $field): bool {
            if (! is_array($field)) {
                return false;
            }

            $name = $field['name'] ?? null;
            $value = $field['value'] ?? null;

            return is_string($name) && $name !== '' && is_string($value) && $value !== '';
        }));

        if ($embed['fields'] === []) {
            unset($embed['fields']);
        }

        return $embed;
    }

    private function sanitizeEmbedTextFields(array $embed): array
    {
        if (isset($embed['title']) && is_string($embed['title'])) {
            $embed['title'] = $this->sanitizeDiscordText($embed['title']);
        }

        if (isset($embed['description']) && is_string($embed['description'])) {
            $embed['description'] = $this->sanitizeDiscordText($embed['description']);
        }

        if (isset($embed['author']['name']) && is_string($embed['author']['name'])) {
            $embed['author']['name'] = $this->sanitizeDiscordText($embed['author']['name']);
        }

        if (isset($embed['footer']['text']) && is_string($embed['footer']['text'])) {
            $embed['footer']['text'] = $this->sanitizeDiscordText($embed['footer']['text']);
        }

        if (isset($embed['fields']) && is_array($embed['fields'])) {
            $embed['fields'] = array_map(function (mixed $field): mixed {
                if (! is_array($field)) {
                    return $field;
                }

                if (isset($field['name']) && is_string($field['name'])) {
                    $field['name'] = $this->sanitizeDiscordText($field['name']);
                }

                if (isset($field['value']) && is_string($field['value'])) {
                    $field['value'] = $this->sanitizeDiscordText($field['value']);
                }

                return $field;
            }, $embed['fields']);
        }

        return $embed;
    }

    private function removeEmptyStrings(array $data): array
    {
        $result = [];

        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $cleaned = $this->removeEmptyStrings($value);
                if (! empty($cleaned)) {
                    $result[$key] = $cleaned;
                }
            } elseif ($value !== '') {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    private function enforceDiscordLimits(array $embed): array
    {
        if (isset($embed['title']) && mb_strlen($embed['title']) > 256) {
            $embed['title'] = mb_substr($embed['title'], 0, 253) . '...';
        }

        if (isset($embed['description']) && mb_strlen($embed['description']) > 4096) {
            $embed['description'] = mb_substr($embed['description'], 0, 4093) . '...';
        }

        if (isset($embed['fields']) && is_array($embed['fields'])) {
            $embed['fields'] = array_slice($embed['fields'], 0, 25);
            $embed['fields'] = array_map(function ($field) {
                if (isset($field['name']) && mb_strlen($field['name']) > 256) {
                    $field['name'] = mb_substr($field['name'], 0, 253) . '...';
                }
                if (isset($field['value']) && mb_strlen($field['value']) > 1024) {
                    $field['value'] = mb_substr($field['value'], 0, 1021) . '...';
                }

                return $field;
            }, $embed['fields']);
        }

        if (isset($embed['footer']['text']) && mb_strlen($embed['footer']['text']) > 2048) {
            $embed['footer']['text'] = mb_substr($embed['footer']['text'], 0, 2045) . '...';
        }

        if (isset($embed['author']['name']) && mb_strlen($embed['author']['name']) > 256) {
            $embed['author']['name'] = mb_substr($embed['author']['name'], 0, 253) . '...';
        }

        $embed = $this->trimEmbedToTotalLength($embed, 6000);

        return $embed;
    }

    private function trimEmbedToTotalLength(array $embed, int $maxLength): array
    {
        $remainingOverage = $this->getEmbedTextLength($embed) - $maxLength;

        if ($remainingOverage <= 0) {
            return $embed;
        }

        if (isset($embed['description']) && is_string($embed['description'])) {
            $embed['description'] = $this->truncateByOverage($embed['description'], $remainingOverage);
            $remainingOverage = $this->getEmbedTextLength($embed) - $maxLength;
        }

        if ($remainingOverage > 0 && isset($embed['fields']) && is_array($embed['fields'])) {
            foreach ($embed['fields'] as $index => $field) {
                if ($remainingOverage <= 0 || ! is_array($field)) {
                    continue;
                }

                if (isset($field['value']) && is_string($field['value'])) {
                    $embed['fields'][$index]['value'] = $this->truncateByOverage($field['value'], $remainingOverage);
                    $remainingOverage = $this->getEmbedTextLength($embed) - $maxLength;
                }

                if ($remainingOverage > 0 && isset($field['name']) && is_string($field['name'])) {
                    $embed['fields'][$index]['name'] = $this->truncateByOverage($field['name'], $remainingOverage);
                    $remainingOverage = $this->getEmbedTextLength($embed) - $maxLength;
                }
            }
        }

        if ($remainingOverage > 0 && isset($embed['footer']['text']) && is_string($embed['footer']['text'])) {
            $embed['footer']['text'] = $this->truncateByOverage($embed['footer']['text'], $remainingOverage);
            $remainingOverage = $this->getEmbedTextLength($embed) - $maxLength;
        }

        if ($remainingOverage > 0 && isset($embed['author']['name']) && is_string($embed['author']['name'])) {
            $embed['author']['name'] = $this->truncateByOverage($embed['author']['name'], $remainingOverage);
            $remainingOverage = $this->getEmbedTextLength($embed) - $maxLength;
        }

        if ($remainingOverage > 0 && isset($embed['title']) && is_string($embed['title'])) {
            $embed['title'] = $this->truncateByOverage($embed['title'], $remainingOverage);
        }

        return $embed;
    }

    private function getEmbedTextLength(array $embed): int
    {
        $totalLength = 0;
        $totalLength += mb_strlen($embed['title'] ?? '');
        $totalLength += mb_strlen($embed['description'] ?? '');
        $totalLength += mb_strlen($embed['footer']['text'] ?? '');
        $totalLength += mb_strlen($embed['author']['name'] ?? '');

        foreach ($embed['fields'] ?? [] as $field) {
            $totalLength += mb_strlen($field['name'] ?? '');
            $totalLength += mb_strlen($field['value'] ?? '');
        }

        return $totalLength;
    }

    private function truncateByOverage(string $value, int $overage): string
    {
        if ($overage <= 0) {
            return $value;
        }

        $newLength = max(0, mb_strlen($value) - $overage);

        return mb_substr($value, 0, $newLength);
    }

    private function resolveDeveloperName(Game $game): string
    {
        $developer = $this->sanitizeDiscordText($game->developer ?? '');

        if ($developer !== '') {
            return $developer;
        }

        return $this->sanitizeDiscordText($game->authors ?? '');
    }

    private function sanitizeDiscordText(string $value): string
    {
        if ($value === '') {
            return $value;
        }

        $preservedTokens = [];
        $decoded = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        $protected = preg_replace_callback(
            '/<(?:t:\d+:[tTdDfFR]|@!?\d+|@&\d+|#\d+|a?:[A-Za-z0-9_~]{2,32}:\d+)>/',
            function (array $matches) use (&$preservedTokens): string {
                $placeholder = self::PRESERVED_DISCORD_TOKEN_PREFIX . count($preservedTokens) . '__';
                $preservedTokens[$placeholder] = $matches[0];

                return $placeholder;
            },
            $decoded,
        );

        $sanitized = strip_tags($protected);
        $sanitized = str_replace("\u{00A0}", ' ', $sanitized);
        $sanitized = preg_replace("/\r\n?/", "\n", $sanitized);
        $sanitized = preg_replace('/[ \t]+/', ' ', $sanitized);
        $sanitized = preg_replace("/ *\n */", "\n", $sanitized);
        $sanitized = trim($sanitized);

        return strtr($sanitized, $preservedTokens);
    }
}
