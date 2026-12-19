<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ResolvesDiscordServer;
use App\Http\Controllers\Controller;
use App\Models\DiscordNotificationHistory;
use App\Services\Discord\DiscordUpdateReviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DiscordBotUpdateReviewController extends Controller
{
    use ResolvesDiscordServer;

    public function approveNotification(
        string $discordServerId,
        DiscordNotificationHistory $notification,
        Request $request,
        DiscordUpdateReviewService $reviews,
    ): JsonResponse {
        $server = $this->resolveServer($discordServerId);
        abort_unless($notification->discord_server_id === $server->id, 404);

        $validated = $request->validate([
            'reviewer_discord_id' => ['required', 'string', 'regex:/^\d{1,20}$/'],
            'title' => 'nullable|string|max:256',
            'description' => 'nullable|string|max:4096',
        ]);

        return DB::transaction(function () use ($notification, $validated, $reviews): JsonResponse {
            $locked = DiscordNotificationHistory::whereKey($notification->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isAwaitingApproval()) {
                return response()->json([
                    'error' => 'Notification is not awaiting approval',
                    'delivery_status' => $locked->delivery_status,
                ], 409);
            }

            $updated = $reviews->approve(
                $locked,
                $validated['reviewer_discord_id'],
                $validated['title'] ?? null,
                $validated['description'] ?? null,
            );

            return response()->json([
                'message' => 'Update approved and queued for publishing',
                'notification' => [
                    'id' => $updated->id,
                    'channel_id' => $updated->channel_id,
                    'delivery_status' => $updated->delivery_status,
                    'is_crosspost' => $updated->is_crosspost,
                ],
            ]);
        });
    }

    public function dismissNotification(
        string $discordServerId,
        DiscordNotificationHistory $notification,
        Request $request,
        DiscordUpdateReviewService $reviews,
    ): JsonResponse {
        $server = $this->resolveServer($discordServerId);
        abort_unless($notification->discord_server_id === $server->id, 404);

        $validated = $request->validate([
            'reviewer_discord_id' => ['required', 'string', 'regex:/^\d{1,20}$/'],
        ]);

        return DB::transaction(function () use ($notification, $validated, $reviews): JsonResponse {
            $locked = DiscordNotificationHistory::whereKey($notification->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isAwaitingApproval()) {
                return response()->json([
                    'error' => 'Notification is not awaiting approval',
                    'delivery_status' => $locked->delivery_status,
                ], 409);
            }

            $updated = $reviews->dismiss($locked, $validated['reviewer_discord_id']);

            return response()->json([
                'message' => 'Update candidate dismissed',
                'notification' => [
                    'id' => $updated->id,
                    'delivery_status' => $updated->delivery_status,
                ],
            ]);
        });
    }
}
