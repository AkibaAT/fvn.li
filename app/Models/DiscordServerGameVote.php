<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DiscordServerGameVote extends Model
{
    public const LIKE = 1;

    public const DISLIKE = -1;

    protected $fillable = [
        'discord_server_id',
        'game_id',
        'custom_entry_id',
        'discord_user_id',
        'vote',
    ];

    protected $casts = [
        'vote' => 'integer',
    ];

    public function discordServer(): BelongsTo
    {
        return $this->belongsTo(DiscordServer::class);
    }

    public function game(): BelongsTo
    {
        return $this->belongsTo(Game::class);
    }

    public function customEntry(): BelongsTo
    {
        return $this->belongsTo(DiscordServerCustomEntry::class, 'custom_entry_id');
    }

    public function scopeLikes($query)
    {
        return $query->where('vote', self::LIKE);
    }

    public function scopeDislikes($query)
    {
        return $query->where('vote', self::DISLIKE);
    }
}
