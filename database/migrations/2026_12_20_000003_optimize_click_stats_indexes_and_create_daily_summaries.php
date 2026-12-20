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
        Schema::create('click_stat_daily_summaries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('game_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->string('type', 32);
            $table->string('link_id', 255)->default('');
            $table->unsignedInteger('total_clicks')->default(0);
            $table->unsignedInteger('unique_clicks')->default(0);
            $table->timestamp('first_click_at');
            $table->timestamp('last_click_at');
            $table->timestamps();

            $table->unique(['game_id', 'date', 'type', 'link_id'], 'click_stat_daily_summaries_unique');
            $table->index(['game_id', 'type', 'date'], 'click_stat_daily_summaries_game_type_date_index');
        });

        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        // Drop unused legacy session_id indexes (~1.91 GB)
        DB::statement('DROP INDEX IF EXISTS click_stats_session_id_game_id_type_link_id_index');
        DB::statement('DROP INDEX IF EXISTS click_stats_session_id_index');

        // Drop full duplicates superseded by click_stats_human_* partial indexes (~1.33 GB)
        DB::statement('DROP INDEX IF EXISTS click_stats_game_id_type_clicked_at_index');
        DB::statement('DROP INDEX IF EXISTS click_stats_type_clicked_at_game_id_index');
        DB::statement('DROP INDEX IF EXISTS click_stats_type_index');

        // Replace full indexes on sparse link_id (99.9% NULL) and user_id (99.0% NULL) with partial indexes (~880 MB -> <5 MB)
        DB::statement('DROP INDEX IF EXISTS click_stats_link_id_index');
        DB::statement('DROP INDEX IF EXISTS click_stats_game_id_link_id_clicked_at_index');
        DB::statement(
            'CREATE INDEX click_stats_human_game_link_clicked_at_index
             ON click_stats (game_id, link_id, clicked_at)
             WHERE bot_reason IS NULL AND link_id IS NOT NULL'
        );

        DB::statement('DROP INDEX IF EXISTS click_stats_user_id_clicked_at_index');
        DB::statement(
            'CREATE INDEX click_stats_user_id_clicked_at_index
             ON click_stats (user_id, clicked_at)
             WHERE user_id IS NOT NULL'
        );

        // Partial index to make daily pruning of expired bot rows fast
        DB::statement(
            'CREATE INDEX click_stats_bot_clicked_at_index
             ON click_stats (clicked_at)
             WHERE bot_reason IS NOT NULL'
        );
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS click_stats_bot_clicked_at_index');

            DB::statement('DROP INDEX IF EXISTS click_stats_user_id_clicked_at_index');
            DB::statement('CREATE INDEX click_stats_user_id_clicked_at_index ON click_stats (user_id, clicked_at)');

            DB::statement('DROP INDEX IF EXISTS click_stats_human_game_link_clicked_at_index');
            DB::statement('CREATE INDEX click_stats_game_id_link_id_clicked_at_index ON click_stats (game_id, link_id, clicked_at)');
            DB::statement('CREATE INDEX click_stats_link_id_index ON click_stats (link_id)');

            DB::statement('CREATE INDEX click_stats_type_index ON click_stats (type)');
            DB::statement('CREATE INDEX click_stats_type_clicked_at_game_id_index ON click_stats (type, clicked_at, game_id)');
            DB::statement('CREATE INDEX click_stats_game_id_type_clicked_at_index ON click_stats (game_id, type, clicked_at)');

            DB::statement('CREATE INDEX click_stats_session_id_index ON click_stats (session_id)');
            DB::statement('CREATE INDEX click_stats_session_id_game_id_type_link_id_index ON click_stats (session_id, game_id, type, link_id)');
        }

        Schema::dropIfExists('click_stat_daily_summaries');
    }
};
