<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\DiscordServer;
use App\Models\DiscordServerConfig;
use App\Services\Discord\DiscordCatalogRebuilder;
use Illuminate\Console\Command;

class ConfigureFvnDiscordServer extends Command
{
    protected $signature = 'discord:configure-fvn-server
                            {--server= : Target DiscordServer ID or Discord guild snowflake ID}
                            {--wip-channel= : Catalog channel ID for WIP visual novels}
                            {--finished-channel= : Catalog channel ID for Finished visual novels}
                            {--undetermined-channel= : Catalog channel ID for Undetermined/Hiatus/Canceled visual novels}
                            {--adjacent-channel= : Catalog channel ID for Adjacent games}
                            {--other-channel= : Catalog channel ID for Other novels}
                            {--news-channel= : Announcement channel ID for #vn-news updates}
                            {--approval-channel= : Staff review channel ID for #news-request}
                            {--edit-request-channel= : Staff channel ID for member edit requests}
                            {--add-request-channel= : Staff channel ID for /vn_add requests}
                            {--moderator-role= : Discord role ID allowed to use staff buttons}
                            {--cooldown=28 : Cooldown in days before warning on repeat updates}
                            {--rebuild : Queue a full catalog rebuild immediately after applying configuration}';

    protected $description = 'Configure a DiscordServer with the FVN server routing rules, embed templates, and staff-approved news workflow';

    public function handle(): int
    {
        $serverOption = trim((string) $this->option('server'));
        if ($serverOption === '') {
            $this->error('You must provide --server=<id|guild_id>.');

            return self::FAILURE;
        }

        $server = DiscordServer::query()
            ->where('discord_server_id', $serverOption)
            ->when(ctype_digit($serverOption), fn ($q) => $q->orWhere('id', (int) $serverOption))
            ->first();

        if (! $server) {
            $this->error("DiscordServer not found for --server={$serverOption}");

            return self::FAILURE;
        }

        $wipChannel = $this->nullableOption('wip-channel');
        $finishedChannel = $this->nullableOption('finished-channel');
        $undeterminedChannel = $this->nullableOption('undetermined-channel');
        $adjacentChannel = $this->nullableOption('adjacent-channel');
        $otherChannel = $this->nullableOption('other-channel');
        $newsChannel = $this->nullableOption('news-channel');
        $approvalChannel = $this->nullableOption('approval-channel');
        $editRequestChannel = $this->nullableOption('edit-request-channel');
        $addRequestChannel = $this->nullableOption('add-request-channel');
        $moderatorRole = $this->nullableOption('moderator-role');
        $cooldown = max(0, min(365, (int) $this->option('cooldown')));

        $knownChannels = $server->channelIds();
        $channelsToValidate = array_filter([
            'wip-channel' => $wipChannel,
            'finished-channel' => $finishedChannel,
            'undetermined-channel' => $undeterminedChannel,
            'adjacent-channel' => $adjacentChannel,
            'other-channel' => $otherChannel,
            'news-channel' => $newsChannel,
            'approval-channel' => $approvalChannel,
            'edit-request-channel' => $editRequestChannel,
            'add-request-channel' => $addRequestChannel,
        ]);

        if ($knownChannels !== []) {
            foreach ($channelsToValidate as $optionName => $channelId) {
                if (! in_array($channelId, $knownChannels, true)) {
                    $this->error("Channel {$channelId} (--{$optionName}) is not present in server's synced available_channels.");

                    return self::FAILURE;
                }
            }
        }

        $rules = [
            [
                'id' => 'fvn-ignore-ai',
                'name' => 'Ignore AI-tagged entries',
                'enabled' => true,
                'priority' => 1,
                'conditions' => [
                    ['field' => 'tags', 'operator' => 'contains_any', 'value' => ['ai', 'ai generated', 'ai-generated']],
                ],
                'action' => ['type' => 'ignore'],
            ],
        ];

        if ($newsChannel !== null) {
            $rules[] = [
                'id' => 'fvn-wip-updates',
                'name' => 'Route WIP visual novel updates to #vn-news',
                'enabled' => true,
                'priority' => 10,
                'conditions' => [
                    ['field' => 'notification_type', 'operator' => 'equals', 'value' => 'update'],
                    ['field' => 'content_type', 'operator' => 'equals', 'value' => 'visual_novel'],
                    ['field' => 'status', 'operator' => 'in', 'value' => ['In development', 'Ongoing']],
                ],
                'action' => ['type' => 'route', 'channel_id' => $newsChannel],
            ];
            $rules[] = [
                'id' => 'fvn-ignore-non-vn-updates',
                'name' => 'Ignore non-VN updates',
                'enabled' => true,
                'priority' => 15,
                'conditions' => [
                    ['field' => 'notification_type', 'operator' => 'equals', 'value' => 'update'],
                    ['field' => 'content_type', 'operator' => 'not_equals', 'value' => 'visual_novel'],
                ],
                'action' => ['type' => 'ignore'],
            ];
            $rules[] = [
                'id' => 'fvn-ignore-non-wip-updates',
                'name' => 'Ignore non-WIP updates',
                'enabled' => true,
                'priority' => 16,
                'conditions' => [
                    ['field' => 'notification_type', 'operator' => 'equals', 'value' => 'update'],
                    ['field' => 'status', 'operator' => 'not_in', 'value' => ['In development', 'Ongoing']],
                ],
                'action' => ['type' => 'ignore'],
            ];
        }

        if ($adjacentChannel !== null) {
            $rules[] = [
                'id' => 'fvn-catalog-adjacent',
                'name' => 'Route Adjacent games',
                'enabled' => true,
                'priority' => 20,
                'conditions' => [
                    ['field' => 'notification_type', 'operator' => 'equals', 'value' => 'new_game'],
                    ['field' => 'content_type', 'operator' => 'equals', 'value' => 'adjacent'],
                ],
                'action' => ['type' => 'route', 'channel_id' => $adjacentChannel],
            ];
        }

        if ($otherChannel !== null) {
            $rules[] = [
                'id' => 'fvn-catalog-other',
                'name' => 'Route Other novels',
                'enabled' => true,
                'priority' => 21,
                'conditions' => [
                    ['field' => 'notification_type', 'operator' => 'equals', 'value' => 'new_game'],
                    ['field' => 'content_type', 'operator' => 'equals', 'value' => 'other'],
                ],
                'action' => ['type' => 'route', 'channel_id' => $otherChannel],
            ];
        }

        if ($wipChannel !== null) {
            $rules[] = [
                'id' => 'fvn-catalog-wip',
                'name' => 'Route WIP visual novels',
                'enabled' => true,
                'priority' => 30,
                'conditions' => [
                    ['field' => 'notification_type', 'operator' => 'equals', 'value' => 'new_game'],
                    ['field' => 'content_type', 'operator' => 'equals', 'value' => 'visual_novel'],
                    ['field' => 'status', 'operator' => 'in', 'value' => ['In development', 'Ongoing']],
                ],
                'action' => ['type' => 'route', 'channel_id' => $wipChannel],
            ];
        }

        if ($finishedChannel !== null) {
            $rules[] = [
                'id' => 'fvn-catalog-finished',
                'name' => 'Route Finished visual novels',
                'enabled' => true,
                'priority' => 31,
                'conditions' => [
                    ['field' => 'notification_type', 'operator' => 'equals', 'value' => 'new_game'],
                    ['field' => 'content_type', 'operator' => 'equals', 'value' => 'visual_novel'],
                    ['field' => 'status', 'operator' => 'in', 'value' => ['Completed', 'Finished', 'Released']],
                ],
                'action' => ['type' => 'route', 'channel_id' => $finishedChannel],
            ];
        }

        if ($undeterminedChannel !== null) {
            $rules[] = [
                'id' => 'fvn-catalog-undetermined',
                'name' => 'Route Undetermined/Hiatus/Canceled visual novels',
                'enabled' => true,
                'priority' => 32,
                'conditions' => [
                    ['field' => 'notification_type', 'operator' => 'equals', 'value' => 'new_game'],
                    ['field' => 'content_type', 'operator' => 'equals', 'value' => 'visual_novel'],
                    ['field' => 'status', 'operator' => 'not_in', 'value' => ['In development', 'Ongoing', 'Completed', 'Finished', 'Released']],
                ],
                'action' => ['type' => 'route', 'channel_id' => $undeterminedChannel],
            ];
        }

        $newGameEmbed = [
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
                ['name' => 'FVN.li entry', 'value' => '{game.fvn_li_link_markdown}', 'inline' => true],
            ],
            'image' => ['url' => '{game.thumbnail}'],
            'footer' => ['text' => "Author: {game.developer}\nUse 👍/👎 to rate or ❌ to clear your rating.\nLast Server Update:"],
            'timestamp' => '{game.last_announced_at_iso}',
        ];

        $updateEmbed = [
            'title' => '{game.name} : {version.devlog_title}',
            'url' => '{version.devlog_url}',
            'description' => 'Version **{version.name}** has been released! ({version.word_count_diff} words)',
            'color' => 7506394,
            'fields' => [
                ['name' => 'Current Ratings', 'value' => '👍 {game.discord_likes} - 👎 {game.discord_dislikes}', 'inline' => true],
                ['name' => 'FVN.li entry', 'value' => '{game.fvn_li_link_markdown}', 'inline' => true],
                ['name' => 'Catalog entry', 'value' => '{game.catalog_message_url}', 'inline' => true],
            ],
            'thumbnail' => ['url' => '{game.thumbnail}'],
            'footer' => ['text' => 'Brought to you by Furry Visual Novels server • Powered by fvn.li'],
            'timestamp' => '{version.published_at_iso}',
        ];

        $hasCatalogRules = $wipChannel !== null
            || $finishedChannel !== null
            || $undeterminedChannel !== null
            || $adjacentChannel !== null
            || $otherChannel !== null;

        $config = $server->config ?? DiscordServerConfig::create(['discord_server_id' => $server->id]);
        $config->update([
            'notification_channel_id' => $hasCatalogRules ? null : ($newsChannel ?? $config->notification_channel_id),
            'notification_format' => 'detailed',
            'subscription_mode' => 'all',
            'approval_channel_id' => $approvalChannel,
            'is_update_approval_required' => $approvalChannel !== null,
            'is_stats_wait_required' => true,
            'is_no_text_update_auto_dismissed' => false,
            'update_cooldown_days' => $cooldown,
            'is_update_crosspost_enabled' => $newsChannel !== null,
            'has_catalog_buttons' => true,
            'edit_request_channel_id' => $editRequestChannel,
            'add_request_channel_id' => $addRequestChannel,
            'moderator_role_id' => $moderatorRole,
            'routing_rules' => $rules,
            'new_game_embed' => $newGameEmbed,
            'update_embed' => $updateEmbed,
        ]);

        $this->info("Configured FVN Discord server settings for {$server->discord_server_name} ({$server->discord_server_id}).");
        $this->line('Routing rules configured: ' . count($rules));

        if ($this->option('rebuild')) {
            $counts = app(DiscordCatalogRebuilder::class)->rebuild($server->fresh('config'));
            $this->info("Queued catalog rebuild: {$counts['games_queued']} game(s), {$counts['custom_entries_queued']} custom entry(ies).");
        }

        return self::SUCCESS;
    }

    private function nullableOption(string $name): ?string
    {
        $val = $this->option($name);
        if (! is_string($val)) {
            return null;
        }
        $trimmed = trim($val);

        return $trimmed !== '' ? $trimmed : null;
    }
}
