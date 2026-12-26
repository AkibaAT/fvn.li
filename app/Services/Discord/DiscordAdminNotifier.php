<?php

declare(strict_types=1);

namespace App\Services\Discord;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class DiscordAdminNotifier
{
    /**
     * @return bool Whether Discord accepted the message
     */
    public function send(string $message): bool
    {
        $token = (string) config('services.discord.bot_token');
        $adminId = (string) config('services.discord.admin_id');
        if ($token === '' || $adminId === '') {
            Log::error('Discord admin message not sent: DISCORD_BOT_TOKEN or DISCORD_ADMIN_ID is missing');

            return false;
        }

        try {
            $discord = Http::baseUrl('https://discord.com/api/v10')
                ->withToken($token, 'Bot')
                ->withUserAgent('DiscordBot (' . config('app.url') . ', 1.0)')
                ->timeout(10)
                ->throw();

            $channelId = $discord->post('users/@me/channels', ['recipient_id' => $adminId])->json('id');
            $discord->post("channels/{$channelId}/messages", ['content' => $message]);

            return true;
        } catch (Throwable $exception) {
            Log::error('Discord admin message not sent', ['error' => $exception->getMessage()]);

            return false;
        }
    }
}
