<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\SocialAccount;
use App\Services\ItchioGameOwnershipSyncService;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;

class SyncItchioGameOwnership implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public int $timeout = 30;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public SocialAccount $account)
    {
        $this->onQueue('default');
    }

    public function handle(ItchioGameOwnershipSyncService $syncService): void
    {
        try {
            $syncService->sync($this->account);
        } catch (GuzzleException $exception) {
            // Request exceptions contain the access token in their URL.
            throw new RuntimeException('itch.io games request failed.', $exception->getCode());
        }
    }
}
