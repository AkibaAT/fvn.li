<?php

declare(strict_types=1);

namespace App\Services\Discord;

use App\Models\DiscordServer;
use App\Models\DiscordServerCustomEntry;
use App\Models\Game;
use Illuminate\Support\Facades\DB;

class DiscordCatalogSearchPresenter
{
    public function __construct(private readonly DiscordCatalogVoteService $votes) {}

    /**
     * @return array<string, mixed>
     */
    public function formatGame(DiscordServer $server, Game $game): array
    {
        [$likes, $dislikes] = $this->votes->counts($server->id, $game->id, null);

        $meta = $this->serverGameMeta($server, $game);
        $abbreviations = $meta['abbreviations'];
        $discordTags = $meta['discord_tags'];
        $disableFvnLiLink = $meta['is_fvn_li_link_disabled'];

        $cat = DB::table('discord_catalog_messages')
            ->where('discord_server_id', $server->id)
            ->where('game_id', $game->id)
            ->whereNotNull('discord_message_id')
            ->first();
        $catalogUrl = $cat
            ? "https://discord.com/channels/{$server->discord_server_id}/{$cat->discord_channel_id}/{$cat->discord_message_id}"
            : null;

        $fvnLiUrl = (! $disableFvnLiLink && $game->isPublicContent() && $game->is_visible)
            ? route('games.show', $game->slug)
            : null;
        $primaryUrl = $game->getPrimaryUrl() ?? $fvnLiUrl;
        $android = (bool) ($game->latestVersion?->is_android ?? $game->is_android ?? false);

        $fields = [
            ['name' => 'Current Ratings', 'value' => "👍 {$likes} - 👎 {$dislikes}", 'inline' => true],
            ['name' => 'Project Status', 'value' => $game->status ?: 'Unknown', 'inline' => true],
            ['name' => 'Android Support', 'value' => $android ? 'Yes' : 'No', 'inline' => true],
        ];
        if ($catalogUrl) {
            $fields[] = ['name' => 'Catalog Entry', 'value' => "[Click here]({$catalogUrl})", 'inline' => true];
        }
        if ($fvnLiUrl) {
            $fields[] = ['name' => 'FVN.li Entry', 'value' => "[View on FVN.li]({$fvnLiUrl})", 'inline' => true];
        }
        if ($game->english_word_count) {
            $fields[] = ['name' => 'Word Count', 'value' => number_format($game->english_word_count), 'inline' => true];
        }
        if ($discordTags !== []) {
            array_unshift($fields, ['name' => 'Tags', 'value' => '```' . implode(' | ', $discordTags) . '```', 'inline' => false]);
        }

        $embed = [
            'title' => $game->effective_name ?? $game->name,
            'url' => $primaryUrl,
            'description' => $game->effective_description ? mb_strimwidth(strip_tags($game->effective_description), 0, 200, '...') : null,
            'thumbnail' => ($thumb = $game->optimized_thumbnail_url ?? $game->thumb_url) ? ['url' => $thumb] : null,
            'fields' => $fields,
            'footer' => ['text' => 'Author: ' . trim(strip_tags((string) ($game->developer ?: $game->authors ?: 'Unknown')))],
            'timestamp' => $game->latestVersion?->published_at?->toIso8601String(),
        ];
        $embed = array_filter($embed, fn (mixed $v): bool => $v !== null && $v !== '');

        return [
            'target_type' => 'game',
            'id' => $game->id,
            'name' => $game->effective_name ?? $game->name,
            'slug' => $game->slug,
            'primary_url' => $primaryUrl,
            'fvn_li_url' => $fvnLiUrl,
            'catalog_message_url' => $catalogUrl,
            'status' => $game->status,
            'has_android_support' => $android,
            'english_word_count' => $game->english_word_count,
            'version' => $game->latestVersion?->version,
            'published_at' => $game->latestVersion?->published_at?->timestamp,
            'likes' => $likes,
            'dislikes' => $dislikes,
            'tags' => $discordTags,
            'abbreviations' => $abbreviations,
            'embed' => $embed,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function formatCustomEntry(DiscordServer $server, DiscordServerCustomEntry $entry): array
    {
        [$likes, $dislikes] = $this->votes->counts($server->id, null, $entry->id);
        $catalogUrl = ($entry->channel_id && $entry->discord_message_id)
            ? "https://discord.com/channels/{$server->discord_server_id}/{$entry->channel_id}/{$entry->discord_message_id}"
            : null;

        $fields = [
            ['name' => 'Current Ratings', 'value' => "👍 {$likes} - 👎 {$dislikes}", 'inline' => true],
            ['name' => 'Project Status', 'value' => $entry->status ?: 'Unknown', 'inline' => true],
            ['name' => 'Android Support', 'value' => $entry->has_android_support ? 'Yes' : 'No', 'inline' => true],
        ];
        if ($catalogUrl) {
            $fields[] = ['name' => 'Catalog Entry', 'value' => "[Click here]({$catalogUrl})", 'inline' => true];
        }
        $tags = $entry->discord_tags ?? [];
        if ($tags !== []) {
            array_unshift($fields, ['name' => 'Tags', 'value' => '```' . implode(' | ', $tags) . '```', 'inline' => false]);
        }

        $embed = array_filter([
            'title' => $entry->name,
            'url' => $entry->url,
            'description' => $entry->description ? mb_strimwidth($entry->description, 0, 200, '...') : null,
            'thumbnail' => $entry->thumbnail_url ? ['url' => $entry->thumbnail_url] : null,
            'fields' => $fields,
            'footer' => ['text' => 'Author: ' . ($entry->author_name ?: 'Unknown')],
            'timestamp' => $entry->last_announced_at?->toIso8601String(),
        ], fn (mixed $v): bool => $v !== null && $v !== '');

        return [
            'target_type' => 'custom',
            'id' => $entry->id,
            'name' => $entry->name,
            'slug' => $entry->slug,
            'primary_url' => $entry->url,
            'fvn_li_url' => null,
            'catalog_message_url' => $catalogUrl,
            'status' => $entry->status,
            'has_android_support' => $entry->has_android_support,
            'english_word_count' => null,
            'version' => null,
            'published_at' => $entry->last_announced_at?->timestamp,
            'likes' => $likes,
            'dislikes' => $dislikes,
            'tags' => $tags,
            'abbreviations' => $entry->abbreviations ?? [],
            'embed' => $embed,
        ];
    }

    /**
     * @return array{abbreviations: list<string>, discord_tags: list<string>, is_fvn_li_link_disabled: bool}
     */
    public function serverGameMeta(DiscordServer $server, Game $game): array
    {
        $meta = DB::table('discord_server_games')
            ->where('discord_server_id', $server->id)
            ->where('game_id', $game->id)
            ->first();

        return [
            'abbreviations' => $this->decodeJsonArray($meta?->abbreviations),
            'discord_tags' => $this->decodeJsonArray($meta?->discord_tags),
            'is_fvn_li_link_disabled' => (bool) ($meta?->is_fvn_li_link_disabled ?? false),
        ];
    }

    /**
     * @return list<string>
     */
    private function decodeJsonArray(mixed $value): array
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
}
