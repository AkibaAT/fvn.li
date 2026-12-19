<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DiscordServerDeniedUrl extends Model
{
    protected $fillable = [
        'discord_server_id',
        'normalized_url',
        'original_url',
        'external_id',
        'name',
        'reason',
        'denied_by_discord_id',
        'requester_discord_id',
        'denied_at',
    ];

    protected $casts = [
        'denied_at' => 'datetime',
    ];

    public function discordServer(): BelongsTo
    {
        return $this->belongsTo(DiscordServer::class);
    }
}
