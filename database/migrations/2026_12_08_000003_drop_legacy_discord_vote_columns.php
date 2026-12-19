<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['discord_likes' => 1, 'discord_dislikes' => -1] as $column => $vote) {
            DB::statement("
                INSERT INTO discord_server_game_votes (discord_server_id, game_id, discord_user_id, vote, created_at, updated_at)
                SELECT dsg.discord_server_id, dsg.game_id, elem::text, {$vote}, NOW(), NOW()
                FROM discord_server_games dsg
                CROSS JOIN LATERAL jsonb_array_elements_text(dsg.{$column}) AS elem
                WHERE elem <> ''
                ON CONFLICT (discord_server_id, game_id, discord_user_id) WHERE game_id IS NOT NULL DO NOTHING
            ");
        }

        Schema::table('discord_server_games', function (Blueprint $table): void {
            $table->dropColumn(['discord_likes', 'discord_dislikes']);
        });
    }

    public function down(): void
    {
        Schema::table('discord_server_games', function (Blueprint $table): void {
            $table->jsonb('discord_likes')->default('[]');
            $table->jsonb('discord_dislikes')->default('[]');
        });

        DB::statement("
            UPDATE discord_server_games dsg
            SET discord_likes = COALESCE((
                SELECT jsonb_agg(v.discord_user_id ORDER BY v.id)
                FROM discord_server_game_votes v
                WHERE v.discord_server_id = dsg.discord_server_id
                  AND v.game_id = dsg.game_id
                  AND v.vote = 1
            ), '[]'::jsonb),
            discord_dislikes = COALESCE((
                SELECT jsonb_agg(v.discord_user_id ORDER BY v.id)
                FROM discord_server_game_votes v
                WHERE v.discord_server_id = dsg.discord_server_id
                  AND v.game_id = dsg.game_id
                  AND v.vote = -1
            ), '[]'::jsonb)
        ");
    }
};
