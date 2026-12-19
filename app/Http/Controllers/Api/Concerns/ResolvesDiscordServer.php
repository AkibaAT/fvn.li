<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Concerns;

use App\Models\DiscordServer;

trait ResolvesDiscordServer
{
    private function resolveServer(string $discordServerId): DiscordServer
    {
        return DiscordServer::with('config')
            ->where('discord_server_id', $discordServerId)
            ->firstOrFail();
    }
}
