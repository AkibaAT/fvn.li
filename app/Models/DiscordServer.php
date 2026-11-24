<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Validation\Rule;

class DiscordServer extends Model
{
    use HasFactory;

    protected $fillable = [
        'discord_server_id',
        'discord_server_name',
        'owner_user_id',
        'is_active',
        'bot_present',
        'bot_joined_at',
        'available_channels',
        'channels_synced_at',
    ];

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    public function channelIds(): array
    {
        return collect($this->available_channels ?? [])->pluck('id')->map(fn ($id) => (string) $id)->all();
    }

    public function channelValidationRules(): array
    {
        return ['nullable', 'string', Rule::in($this->channelIds())];
    }

    public function config(): HasOne
    {
        return $this->hasOne(DiscordServerConfig::class);
    }

    public function gameSubscriptions(): HasMany
    {
        return $this->hasMany(GameDiscordSubscription::class);
    }

    public function activeGameSubscriptions(): HasMany
    {
        return $this->gameSubscriptions()->where('is_active', true);
    }

    public function games()
    {
        return $this->belongsToMany(Game::class, 'game_discord_subscriptions')
            ->withPivot('subscribed_at', 'is_active')
            ->withTimestamps();
    }

    public function tagSubscriptions(): HasMany
    {
        return $this->hasMany(DiscordServerTag::class);
    }

    public function activeTagSubscriptions(): HasMany
    {
        return $this->tagSubscriptions()->where('is_subscribed', true);
    }

    public function members(): HasMany
    {
        return $this->hasMany(DiscordServerMember::class);
    }

    public function gameOverrides(): HasMany
    {
        return $this->hasMany(DiscordServerGameOverride::class);
    }

    public function customEntries(): HasMany
    {
        return $this->hasMany(DiscordServerCustomEntry::class);
    }

    public function gameVotes(): HasMany
    {
        return $this->hasMany(DiscordServerGameVote::class);
    }

    public function deniedUrls(): HasMany
    {
        return $this->hasMany(DiscordServerDeniedUrl::class);
    }

    public function notificationHistory(): HasMany
    {
        return $this->hasMany(DiscordNotificationHistory::class);
    }

    public function recentNotifications(): HasMany
    {
        return $this->notificationHistory()
            ->where('sent_at', '>=', now()->subDays(30))
            ->orderBy('sent_at', 'desc');
    }

    public function getNotificationStats()
    {
        return $this->notificationHistory()
            ->selectRaw('delivery_status, COUNT(*) as count')
            ->groupBy('delivery_status')
            ->get()
            ->keyBy('delivery_status');
    }

    public function resolveNotificationChannelId(): ?string
    {
        $config = $this->config;
        if (! $config) {
            return null;
        }

        if (! empty($config->notification_channel_id)) {
            return (string) $config->notification_channel_id;
        }

        $knownChannels = $this->channelIds();

        $routeRule = collect($config->routing_rules ?? [])
            ->filter(fn (mixed $rule): bool => is_array($rule)
                && ($rule['enabled'] ?? false) === true
                && ($rule['action']['type'] ?? null) === 'route'
                && ! empty($rule['action']['channel_id']))
            ->sortBy(fn (array $rule): int => (int) ($rule['priority'] ?? 100))
            ->first(fn (array $rule): bool => $knownChannels === [] || in_array((string) $rule['action']['channel_id'], $knownChannels, true));

        return is_array($routeRule) ? (string) $routeRule['action']['channel_id'] : null;
    }

    public function isConfigured(): bool
    {
        return $this->resolveNotificationChannelId() !== null;
    }

    public function getSubscriptionCount(): int
    {
        return $this->activeGameSubscriptions()->count();
    }

    public function getTagSubscriptionCount(): int
    {
        return $this->activeTagSubscriptions()->count();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'bot_present' => 'boolean',
            'bot_joined_at' => 'datetime',
            'available_channels' => 'array',
            'channels_synced_at' => 'datetime',

        ];
    }
}
