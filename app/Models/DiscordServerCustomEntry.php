<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DiscordServerCustomEntry extends Model
{
    use HasFactory;

    protected $fillable = [
        'discord_server_id',
        'slug',
        'name',
        'url',
        'normalized_url',
        'description',
        'author_name',
        'thumbnail_url',
        'status',
        'has_android_support',
        'content_type',
        'channel_id',
        'discord_message_id',
        'discord_payload_hash',
        'abbreviations',
        'discord_tags',
        'last_announced_at',
    ];

    protected $casts = [
        'has_android_support' => 'boolean',
        'abbreviations' => 'array',
        'discord_tags' => 'array',
        'last_announced_at' => 'datetime',
    ];

    public function discordServer(): BelongsTo
    {
        return $this->belongsTo(DiscordServer::class);
    }

    public function votes(): HasMany
    {
        return $this->hasMany(DiscordServerGameVote::class, 'custom_entry_id');
    }

    public function likesCount(): int
    {
        return $this->votes()->where('vote', DiscordServerGameVote::LIKE)->count();
    }

    public function dislikesCount(): int
    {
        return $this->votes()->where('vote', DiscordServerGameVote::DISLIKE)->count();
    }
}
