<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ResolvesDiscordServer;
use App\Http\Controllers\Controller;
use App\Models\AdditionRequest;
use App\Models\DiscordServerCustomEntry;
use App\Models\DiscordServerDeniedUrl;
use App\Models\SocialAccount;
use App\Services\PlatformDetectionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DiscordBotAdditionRequestController extends Controller
{
    use ResolvesDiscordServer;

    public function submitAdditionRequest(
        string $discordServerId,
        Request $request,
        PlatformDetectionService $platformDetection,
    ): JsonResponse {
        $server = $this->resolveServer($discordServerId);

        $validated = $request->validate([
            'url' => 'required|string|url|max:1000',
            'note' => 'nullable|string|max:1000',
            'requester_discord_id' => ['required', 'string', 'regex:/^\d{1,20}$/'],
            'requester_username' => 'nullable|string|max:255',
        ]);

        $url = trim($validated['url']);
        $normalized = AdditionRequest::normalizeUrl($url);

        $denied = DiscordServerDeniedUrl::query()
            ->where('discord_server_id', $server->id)
            ->where('normalized_url', $normalized)
            ->first();
        if ($denied) {
            return response()->json([
                'status' => 'denied',
                'message' => 'This URL was previously denied on this server.',
                'reason' => $denied->reason,
            ], 409);
        }

        $existsCustom = DiscordServerCustomEntry::query()
            ->where('discord_server_id', $server->id)
            ->where('normalized_url', $normalized)
            ->exists();
        if ($existsCustom || AdditionRequest::gameAlreadyExists($url)) {
            return response()->json([
                'status' => 'already_exists',
                'message' => 'This game is already in the catalog.',
            ], 409);
        }

        $platform = $platformDetection->detectPlatform($url);
        $result = AdditionRequest::findOrCreateForUrl($url, $platform);
        if ($result === null) {
            return response()->json([
                'status' => 'already_exists',
                'message' => 'This game is already in the catalog.',
            ], 409);
        }

        /** @var AdditionRequest $additionRequest */
        [$additionRequest, $wasCreated] = $result;

        if ($wasCreated) {
            $additionRequest->update(['discord_server_id' => $server->id]);
        }

        $linkedAccount = SocialAccount::query()
            ->where('provider_name', 'discord')
            ->where('provider_id', $validated['requester_discord_id'])
            ->with('user')
            ->first();
        if ($linkedAccount?->user) {
            $additionRequest->addUser($linkedAccount->user);
        }

        if (! $wasCreated) {
            return response()->json([
                'status' => 'already_requested',
                'request_id' => $additionRequest->id,
                'message' => 'This game has already been requested.',
            ], 409);
        }

        return response()->json([
            'status' => 'created',
            'request_id' => $additionRequest->id,
            'url' => $additionRequest->game_url,
            'platform' => $additionRequest->platform,
            'note' => $validated['note'] ?? null,
            'add_request_channel_id' => $server->config?->add_request_channel_id,
            'admin_panel_url' => rtrim((string) config('app.url'), '/') . '/admin/addition-requests',
        ], 201);
    }

    public function denyAdditionRequest(
        string $discordServerId,
        AdditionRequest $additionRequest,
        Request $request,
    ): JsonResponse {
        $server = $this->resolveServer($discordServerId);
        abort_unless($additionRequest->discord_server_id === $server->id, 404);

        $validated = $request->validate([
            'reason' => 'required|string|max:1000',
            'denied_by_discord_id' => ['required', 'string', 'regex:/^\d{1,20}$/'],
            'requester_discord_id' => ['nullable', 'string', 'regex:/^\d{1,20}$/'],
        ]);

        DiscordServerDeniedUrl::updateOrCreate(
            [
                'discord_server_id' => $server->id,
                'normalized_url' => $additionRequest->normalized_url,
            ],
            [
                'original_url' => $additionRequest->game_url,
                'reason' => trim($validated['reason']),
                'denied_by_discord_id' => $validated['denied_by_discord_id'],
                'requester_discord_id' => $validated['requester_discord_id'] ?? null,
                'denied_at' => now(),
            ],
        );

        $requesterUserId = ! empty($validated['requester_discord_id'])
            ? SocialAccount::query()
                ->where('provider_name', 'discord')
                ->where('provider_id', $validated['requester_discord_id'])
                ->value('user_id')
            : null;

        $hasOtherSiteRequesters = $additionRequest->users()
            ->when($requesterUserId !== null, fn ($q) => $q->where('users.id', '!=', $requesterUserId))
            ->exists();

        if ($additionRequest->isPending() && ! $hasOtherSiteRequesters) {
            $additionRequest->update([
                'status' => AdditionRequest::STATUS_REJECTED,
                'rejection_reason' => trim($validated['reason']),
                'reviewed_at' => now(),
            ]);
        }

        return response()->json([
            'message' => 'Addition request denied and recorded',
            'request_id' => $additionRequest->id,
        ]);
    }

    public function checkDeniedUrl(string $discordServerId, Request $request): JsonResponse
    {
        $server = $this->resolveServer($discordServerId);
        $validated = $request->validate([
            'url' => 'required|string|max:1000',
        ]);

        $normalized = AdditionRequest::normalizeUrl(trim($validated['url']));
        $denied = DiscordServerDeniedUrl::query()
            ->where('discord_server_id', $server->id)
            ->where('normalized_url', $normalized)
            ->first();

        if (! $denied) {
            return response()->json(['denied' => false]);
        }

        return response()->json([
            'denied' => true,
            'reason' => $denied->reason,
            'denied_at' => $denied->denied_at?->toIso8601String(),
        ]);
    }
}
