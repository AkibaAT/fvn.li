<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\DiscordServer;
use App\Services\Discord\DiscordCatalogRebuilder;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class RebuildDiscordCatalogJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 600;

    public int $tries = 1;

    public int $uniqueFor = 600;

    public function __construct(
        public int $serverId,
        public ?string $onlyChannelId = null,
    ) {
        $this->onQueue('default');
    }

    public function uniqueId(): string
    {
        return sprintf('discord-catalog-rebuild:%d:%s', $this->serverId, $this->onlyChannelId ?? 'all');
    }

    public function handle(DiscordCatalogRebuilder $rebuilder): void
    {
        $server = DiscordServer::with(['config', 'gameOverrides'])->find($this->serverId);
        if (! $server || ! $server->is_active || ! $server->bot_present) {
            Log::info('Skipping Discord catalog rebuild for inactive or missing server', [
                'server_id' => $this->serverId,
                'channel_id' => $this->onlyChannelId,
            ]);

            return;
        }

        $counts = $rebuilder->rebuild($server, $this->onlyChannelId);

        Log::info('Completed Discord catalog rebuild queuing', [
            'server_id' => $server->id,
            'channel_id' => $this->onlyChannelId,
            'games_queued' => $counts['games_queued'],
            'custom_entries_queued' => $counts['custom_entries_queued'],
        ]);
    }

    public function failed(Throwable $exception): void
    {
        Log::error('RebuildDiscordCatalogJob failed', [
            'server_id' => $this->serverId,
            'channel_id' => $this->onlyChannelId,
            'error' => $exception->getMessage(),
        ]);
    }
}
