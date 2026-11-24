<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DiscordServerConfig extends Model
{
    use HasFactory;

    protected $fillable = [
        'discord_server_id',
        'notification_channel_id',
        'notification_format',
        'custom_template',
        'include_game_description',
        'include_thumbnail',
        'include_ratings',
        'ping_role_id',
        'routing_rules',
        'new_game_embed',
        'update_embed',
        'subscription_mode',
        'approval_channel_id',
        'is_update_approval_required',
        'is_stats_wait_required',
        'is_no_text_update_auto_dismissed',
        'update_cooldown_days',
        'is_update_crosspost_enabled',
        'has_catalog_buttons',
        'edit_request_channel_id',
        'add_request_channel_id',
        'moderator_role_id',
    ];

    public function server(): BelongsTo
    {
        return $this->belongsTo(DiscordServer::class);
    }

    public function getNotificationTemplate(): string
    {
        if ($this->notification_format === 'custom' && $this->custom_template) {
            return $this->custom_template;
        }

        return $this->getDefaultTemplate($this->notification_format);
    }

    /**
     * Format a notification message.
     */
    public function formatNotification(Game $game, string $notificationType = 'update'): string
    {
        $template = $this->getNotificationTemplate();

        $replacements = [
            '{game_name}' => $game->name,
            '{game_url}' => $game->getPrimaryUrl() ?? '',
            '{game_description}' => $this->include_game_description ? mb_substr($game->effective_description ?? $game->description ?? '', 0, 200) : '',
            '{game_rating}' => $this->include_ratings ? round($game->rating_score ?? 0, 1) : '',
            '{notification_type}' => $notificationType,
            '{timestamp}' => now()->format('Y-m-d H:i:s'),
        ];

        return str_replace(array_keys($replacements), array_values($replacements), $template);
    }

    public function isValid(): bool
    {
        return $this->notification_channel_id !== null;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'include_game_description' => 'boolean',
            'include_thumbnail' => 'boolean',
            'include_ratings' => 'boolean',
            'routing_rules' => 'array',
            'new_game_embed' => 'array',
            'update_embed' => 'array',
            'is_update_approval_required' => 'boolean',
            'is_stats_wait_required' => 'boolean',
            'is_no_text_update_auto_dismissed' => 'boolean',
            'update_cooldown_days' => 'integer',
            'is_update_crosspost_enabled' => 'boolean',
            'has_catalog_buttons' => 'boolean',
        ];
    }

    private function getDefaultTemplate(string $format): string
    {
        return match ($format) {
            'compact' => "**{game_name}** has been updated!\n{game_url}",
            'detailed' => "**{game_name}** Update\n\n{game_description}\n\nRating: {game_rating}\n{game_url}",
            default => "**{game_name}** has been updated!\n{game_url}",
        };
    }
}
