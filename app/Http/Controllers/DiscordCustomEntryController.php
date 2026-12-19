<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\AdditionRequest;
use App\Models\DiscordNotificationHistory;
use App\Models\DiscordServer;
use App\Models\DiscordServerCustomEntry;
use App\Services\Discord\DiscordCatalogMessageSyncService;
use App\Services\Discord\DiscordEmbedRendererService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class DiscordCustomEntryController extends Controller
{
    public function index(DiscordServer $server): JsonResponse
    {
        $this->authorize('view', $server);

        $entries = $server->customEntries()
            ->orderBy('name')
            ->get()
            ->map(fn (DiscordServerCustomEntry $entry): array => $this->serializeCustomEntry($entry));

        return response()->json(['custom_entries' => $entries]);
    }

    public function store(DiscordServer $server, Request $request): JsonResponse
    {
        $this->authorize('update', $server);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'url' => 'required|url|max:1000',
            'description' => 'nullable|string|max:4000',
            'author_name' => 'nullable|string|max:255',
            'thumbnail_url' => 'nullable|url|max:1000',
            'status' => 'sometimes|string|max:64',
            'has_android_support' => 'sometimes|boolean',
            'content_type' => 'sometimes|in:visual_novel,adjacent,other',
            'channel_id' => $server->channelValidationRules(),
            'abbreviations' => 'nullable|array|max:30',
            'abbreviations.*' => 'string|max:80',
            'discord_tags' => 'nullable|array|max:30',
            'discord_tags.*' => 'string|max:80',
        ]);

        $baseSlug = Str::slug($validated['name']);
        $baseSlug = $baseSlug !== '' ? $baseSlug : 'custom-entry';
        $slug = $baseSlug;
        $suffix = 2;
        while (
            DiscordServerCustomEntry::query()
                ->where('discord_server_id', $server->id)
                ->where('slug', $slug)
                ->exists()
        ) {
            $slug = "{$baseSlug}-{$suffix}";
            $suffix++;
        }

        $entry = DiscordServerCustomEntry::create([
            'discord_server_id' => $server->id,
            'slug' => $slug,
            'name' => trim($validated['name']),
            'url' => trim($validated['url']),
            'normalized_url' => AdditionRequest::normalizeUrl($validated['url']),
            'description' => isset($validated['description']) ? trim((string) $validated['description']) : null,
            'author_name' => isset($validated['author_name']) ? trim((string) $validated['author_name']) : null,
            'thumbnail_url' => isset($validated['thumbnail_url']) ? trim((string) $validated['thumbnail_url']) : null,
            'status' => $validated['status'] ?? 'In development',
            'has_android_support' => (bool) ($validated['has_android_support'] ?? false),
            'content_type' => $validated['content_type'] ?? 'visual_novel',
            'channel_id' => $validated['channel_id'] ?? null,
            'abbreviations' => $this->normalizeTagValues($validated['abbreviations'] ?? []),
            'discord_tags' => $this->normalizeTagValues($validated['discord_tags'] ?? []),
        ]);

        app(DiscordCatalogMessageSyncService::class)->queueForCustomEntry($entry);

        return response()->json([
            'message' => 'Custom entry created',
            'entry' => $this->serializeCustomEntry($entry->fresh()),
        ], 201);
    }

    public function update(DiscordServer $server, DiscordServerCustomEntry $entry, Request $request): JsonResponse
    {
        $this->authorize('update', $server);
        abort_unless($entry->discord_server_id === $server->id, 404);

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'url' => 'sometimes|required|url|max:1000',
            'description' => 'nullable|string|max:4000',
            'author_name' => 'nullable|string|max:255',
            'thumbnail_url' => 'nullable|url|max:1000',
            'status' => 'sometimes|string|max:64',
            'has_android_support' => 'sometimes|boolean',
            'content_type' => 'sometimes|in:visual_novel,adjacent,other',
            'channel_id' => $server->channelValidationRules(),
            'abbreviations' => 'nullable|array|max:30',
            'abbreviations.*' => 'string|max:80',
            'discord_tags' => 'nullable|array|max:30',
            'discord_tags.*' => 'string|max:80',
        ]);

        $previousChannelId = $entry->channel_id;
        $sync = app(DiscordCatalogMessageSyncService::class);

        $updates = [];
        foreach (['name', 'description', 'author_name', 'thumbnail_url', 'status', 'content_type', 'channel_id'] as $field) {
            if (array_key_exists($field, $validated)) {
                $value = $validated[$field];
                $updates[$field] = is_string($value) ? trim($value) : $value;
            }
        }
        if (array_key_exists('url', $validated)) {
            $updates['url'] = trim($validated['url']);
            $updates['normalized_url'] = AdditionRequest::normalizeUrl($validated['url']);
        }
        if (array_key_exists('has_android_support', $validated)) {
            $updates['has_android_support'] = (bool) $validated['has_android_support'];
        }
        if (array_key_exists('abbreviations', $validated)) {
            $updates['abbreviations'] = $this->normalizeTagValues($validated['abbreviations'] ?? []);
        }
        if (array_key_exists('discord_tags', $validated)) {
            $updates['discord_tags'] = $this->normalizeTagValues($validated['discord_tags'] ?? []);
        }

        $channelChanged = array_key_exists('channel_id', $updates) && $updates['channel_id'] !== $previousChannelId;
        if ($channelChanged && $previousChannelId) {
            $sync->cancelPendingForCustomEntry($server->id, $entry->id, $previousChannelId, 'custom_entry_channel_changed', true);
            if ($entry->discord_message_id) {
                $sync->queueDeleteForCustomEntry($server, $entry, $previousChannelId);
            }
            $updates['discord_message_id'] = null;
            $updates['discord_payload_hash'] = null;
        }

        $entry->update($updates);
        $sync->queueForCustomEntry($entry->fresh());

        return response()->json([
            'message' => 'Custom entry updated',
            'entry' => $this->serializeCustomEntry($entry->fresh()),
        ]);
    }

    public function destroy(DiscordServer $server, DiscordServerCustomEntry $entry): JsonResponse
    {
        $this->authorize('update', $server);
        abort_unless($entry->discord_server_id === $server->id, 404);

        $sync = app(DiscordCatalogMessageSyncService::class);
        $sync->cancelPendingForCustomEntry($server->id, $entry->id, null, 'custom_entry_deleted', false);
        $sync->queueDeleteForCustomEntry($server, $entry);
        $entry->delete();

        return response()->json(['message' => 'Custom entry deleted']);
    }

    public function announce(DiscordServer $server, DiscordServerCustomEntry $entry, Request $request): JsonResponse
    {
        $this->authorize('update', $server);
        abort_unless($entry->discord_server_id === $server->id, 404);

        $validated = $request->validate([
            'channel_id' => ['required', ...$server->channelValidationRules()],
            'title' => 'nullable|string|max:256',
            'description' => 'nullable|string|max:4000',
        ]);

        $server->loadMissing('config');
        $payload = app(DiscordEmbedRendererService::class)->renderCustomEntryPayload($server, $entry, 'update');

        if (! empty($validated['title']) && isset($payload['embeds'][0])) {
            $payload['embeds'][0]['title'] = mb_strimwidth(trim($validated['title']), 0, 256, '…');
        }
        if (! empty($validated['description']) && isset($payload['embeds'][0])) {
            $payload['embeds'][0]['description'] = mb_strimwidth(trim($validated['description']), 0, 4096, '…');
        }

        $hash = hash('sha256', json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        $notification = DiscordNotificationHistory::create([
            'discord_server_id' => $server->id,
            'game_id' => null,
            'custom_entry_id' => $entry->id,
            'notification_type' => 'update',
            'delivery_mode' => 'send',
            'channel_id' => $validated['channel_id'],
            'delivery_status' => 'pending',
            'is_crosspost' => (bool) ($server->config?->is_update_crosspost_enabled ?? false),
            'payload' => $payload,
            'payload_hash' => $hash,
        ]);

        return response()->json([
            'message' => 'Announcement queued',
            'notification' => $notification,
        ], 201);
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeCustomEntry(DiscordServerCustomEntry $entry): array
    {
        return [
            'id' => $entry->id,
            'slug' => $entry->slug,
            'name' => $entry->name,
            'url' => $entry->url,
            'description' => $entry->description,
            'author_name' => $entry->author_name,
            'thumbnail_url' => $entry->thumbnail_url,
            'status' => $entry->status,
            'has_android_support' => $entry->has_android_support,
            'content_type' => $entry->content_type,
            'channel_id' => $entry->channel_id,
            'discord_message_id' => $entry->discord_message_id,
            'abbreviations' => $entry->abbreviations ?? [],
            'discord_tags' => $entry->discord_tags ?? [],
            'likes' => $entry->likesCount(),
            'dislikes' => $entry->dislikesCount(),
            'last_announced_at' => $entry->last_announced_at?->toIso8601String(),
        ];
    }

    /**
     * @param  array<int, mixed>  $values
     * @return list<string>
     */
    private function normalizeTagValues(array $values): array
    {
        $result = [];
        $seen = [];
        foreach ($values as $value) {
            if (! is_string($value)) {
                continue;
            }
            $trimmed = trim($value);
            $key = mb_strtolower($trimmed);
            if ($trimmed === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $result[] = $trimmed;
        }

        return $result;
    }
}
