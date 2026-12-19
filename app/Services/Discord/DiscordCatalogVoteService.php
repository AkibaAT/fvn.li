<?php

declare(strict_types=1);

namespace App\Services\Discord;

use App\Models\DiscordServerGameVote;
use Illuminate\Support\Facades\DB;

class DiscordCatalogVoteService
{
    public function record(int $serverId, ?int $gameId, ?int $customEntryId, string $userId, string $rating): void
    {
        $query = DiscordServerGameVote::query()
            ->where('discord_server_id', $serverId)
            ->where('discord_user_id', $userId)
            ->when($gameId !== null, fn ($q) => $q->where('game_id', $gameId))
            ->when($customEntryId !== null, fn ($q) => $q->where('custom_entry_id', $customEntryId));

        if ($rating === 'clear') {
            $query->delete();

            return;
        }

        $voteValue = $rating === 'like' ? DiscordServerGameVote::LIKE : DiscordServerGameVote::DISLIKE;
        $now = now()->toDateTimeString();

        $conflictClause = $gameId !== null
            ? '(discord_server_id, game_id, discord_user_id) WHERE game_id IS NOT NULL'
            : '(discord_server_id, custom_entry_id, discord_user_id) WHERE custom_entry_id IS NOT NULL';

        DB::statement(
            "INSERT INTO discord_server_game_votes (discord_server_id, game_id, custom_entry_id, discord_user_id, vote, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT {$conflictClause} DO UPDATE SET vote = EXCLUDED.vote, updated_at = EXCLUDED.updated_at",
            [$serverId, $gameId, $customEntryId, $userId, $voteValue, $now, $now],
        );
    }

    /**
     * @return array{0: int, 1: int}
     */
    public function counts(int $serverId, ?int $gameId, ?int $customEntryId): array
    {
        $counts = DiscordServerGameVote::query()
            ->where('discord_server_id', $serverId)
            ->when($gameId !== null, fn ($q) => $q->where('game_id', $gameId))
            ->when($customEntryId !== null, fn ($q) => $q->where('custom_entry_id', $customEntryId))
            ->selectRaw('vote, COUNT(*) as total')
            ->groupBy('vote')
            ->pluck('total', 'vote');

        return [
            (int) ($counts[DiscordServerGameVote::LIKE] ?? 0),
            (int) ($counts[DiscordServerGameVote::DISLIKE] ?? 0),
        ];
    }
}
