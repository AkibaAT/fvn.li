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

        DB::statement('DROP INDEX IF EXISTS unique_dialogue_texts_search_vector_gin_index');
        DB::statement('ALTER TABLE unique_dialogue_texts DROP COLUMN IF EXISTS search_vector');
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement(
            "ALTER TABLE unique_dialogue_texts
             ADD COLUMN IF NOT EXISTS search_vector tsvector
             GENERATED ALWAYS AS (to_tsvector('english'::regconfig, text_content)) STORED NOT NULL"
        );
        DB::statement(
            'CREATE INDEX IF NOT EXISTS unique_dialogue_texts_search_vector_gin_index
             ON unique_dialogue_texts USING gin (search_vector)'
        );
    }
};
