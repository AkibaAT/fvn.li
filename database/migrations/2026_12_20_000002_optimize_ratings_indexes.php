<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        // Drop exact duplicate of idx_ratings_visible_reviewed (is_visible, is_reviewed)
        DB::statement('DROP INDEX IF EXISTS ratings_visible_has_review_index');

        // Drop redundant partial index superseded by idx_ratings_rater_visible_rating (rater_id, is_visible, rating DESC)
        DB::statement('DROP INDEX IF EXISTS idx_ratings_visible_only');

        // Drop redundant single-column user_id index covered by the partial composite user_id indexes below
        DB::statement('DROP INDEX IF EXISTS ratings_user_id_index');

        // Replace full user_id unique constraint and indexes with partial indexes (99.998% of user_id values are NULL)
        DB::statement('ALTER TABLE ratings DROP CONSTRAINT IF EXISTS ratings_user_id_game_id_unique');
        DB::statement('DROP INDEX IF EXISTS ratings_user_id_game_id_unique');
        DB::statement(
            'CREATE UNIQUE INDEX ratings_user_id_game_id_unique
             ON ratings (user_id, game_id)
             WHERE user_id IS NOT NULL'
        );

        DB::statement('DROP INDEX IF EXISTS idx_ratings_user_visible_published_at');
        DB::statement(
            'CREATE INDEX idx_ratings_user_visible_published_at
             ON ratings (user_id, is_visible, published_at)
             WHERE user_id IS NOT NULL'
        );

        DB::statement('DROP INDEX IF EXISTS idx_ratings_user_visible_rating');
        DB::statement(
            'CREATE INDEX idx_ratings_user_visible_rating
             ON ratings (user_id, is_visible, rating)
             WHERE user_id IS NOT NULL'
        );
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('DROP INDEX IF EXISTS idx_ratings_user_visible_rating');
        DB::statement('CREATE INDEX idx_ratings_user_visible_rating ON ratings (user_id, is_visible, rating)');

        DB::statement('DROP INDEX IF EXISTS idx_ratings_user_visible_published_at');
        DB::statement('CREATE INDEX idx_ratings_user_visible_published_at ON ratings (user_id, is_visible, published_at)');

        DB::statement('DROP INDEX IF EXISTS ratings_user_id_game_id_unique');
        DB::statement('ALTER TABLE ratings ADD CONSTRAINT ratings_user_id_game_id_unique UNIQUE (user_id, game_id)');

        DB::statement('CREATE INDEX IF NOT EXISTS ratings_user_id_index ON ratings (user_id)');
        DB::statement('CREATE INDEX IF NOT EXISTS idx_ratings_visible_only ON ratings (rater_id, rating) WHERE (is_visible = true)');
        DB::statement('CREATE INDEX IF NOT EXISTS ratings_visible_has_review_index ON ratings (is_visible, is_reviewed)');
    }
};
