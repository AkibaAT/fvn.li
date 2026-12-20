<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Disable wrapping the entire migration in a single transaction so large
     * production backfills can commit per batch of games without huge WAL/lock holds.
     */
    public $withinTransaction = false;

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        if (! Schema::hasTable('dialogue_lines')) {
            DB::statement(
                'CREATE TABLE dialogue_lines (
                    id bigserial PRIMARY KEY,
                    text_id bigint NULL,
                    occurrence_key uuid NOT NULL,
                    game_id integer NOT NULL REFERENCES games(id) ON DELETE CASCADE,
                    character_id integer NULL REFERENCES characters(id) ON DELETE SET NULL,
                    line_number integer NOT NULL,
                    occurrence smallint NOT NULL DEFAULT 1,
                    iso_code character varying(10) NOT NULL,
                    file_path character varying(255) NOT NULL,
                    context character varying(255) NULL,
                    version_ids integer[] NOT NULL
                )'
            );
        }

        if (Schema::hasTable('version_dialogue_lines')) {
            $gameIds = DB::table('game_versions as gv')
                ->whereExists(function ($query) {
                    $query->select(DB::raw(1))
                        ->from('version_dialogue_lines as vdl')
                        ->whereColumn('vdl.game_version_id', 'gv.id');
                })
                ->distinct()
                ->orderBy('gv.game_id')
                ->pluck('gv.game_id')
                ->map(fn ($id) => (int) $id)
                ->all();

            foreach (array_chunk($gameIds, 25) as $chunk) {
                $pgIds = '{' . implode(',', $chunk) . '}';

                DB::statement(
                    "INSERT INTO dialogue_lines (
                        game_id,
                        character_id,
                        iso_code,
                        file_path,
                        line_number,
                        text_id,
                        context,
                        occurrence,
                        occurrence_key,
                        version_ids
                    )
                    SELECT
                        game_id,
                        character_id,
                        iso_code,
                        file_path,
                        line_number,
                        text_id,
                        context,
                        occurrence,
                        md5(
                            game_id::text || chr(31) ||
                            COALESCE(character_id::text, '') || chr(31) ||
                            iso_code || chr(31) ||
                            file_path || chr(31) ||
                            line_number::text || chr(31) ||
                            COALESCE(context, '') || chr(31) ||
                            COALESCE(text_id::text, '') || chr(31) ||
                            occurrence::text
                        )::uuid AS occurrence_key,
                        ARRAY_AGG(DISTINCT game_version_id::integer ORDER BY game_version_id::integer) AS version_ids
                    FROM (
                        SELECT
                            gv.game_id::integer AS game_id,
                            vdl.game_version_id,
                            vdl.character_id::integer AS character_id,
                            vdl.iso_code,
                            vdl.file_path,
                            vdl.line_number,
                            vdl.text_id,
                            vdl.context,
                            ROW_NUMBER() OVER (
                                PARTITION BY
                                    vdl.game_version_id,
                                    vdl.character_id,
                                    vdl.iso_code,
                                    vdl.file_path,
                                    vdl.line_number,
                                    vdl.context,
                                    vdl.text_id
                                ORDER BY vdl.id
                            )::smallint AS occurrence
                        FROM version_dialogue_lines vdl
                        JOIN game_versions gv ON gv.id = vdl.game_version_id
                        WHERE gv.game_id = ANY(?::bigint[])
                    ) numbered
                    GROUP BY
                        game_id,
                        character_id,
                        iso_code,
                        file_path,
                        line_number,
                        text_id,
                        context,
                        occurrence",
                    [$pgIds]
                );
            }
        }

        // Build indexes after bulk load for speed and compact size
        DB::statement(
            'CREATE UNIQUE INDEX IF NOT EXISTS dialogue_lines_game_id_occurrence_key_unique
             ON dialogue_lines (game_id, occurrence_key)'
        );
        DB::statement(
            'CREATE INDEX IF NOT EXISTS dialogue_lines_version_ids_gin_index
             ON dialogue_lines USING gin (version_ids)'
        );
        DB::statement(
            'CREATE INDEX IF NOT EXISTS dialogue_lines_game_id_iso_code_index
             ON dialogue_lines (game_id, iso_code)'
        );
        DB::statement(
            'CREATE INDEX IF NOT EXISTS dialogue_lines_character_id_index
             ON dialogue_lines (character_id)
             WHERE character_id IS NOT NULL'
        );
        DB::statement(
            'CREATE INDEX IF NOT EXISTS dialogue_lines_text_id_game_id_index
             ON dialogue_lines (text_id, game_id)
             WHERE text_id IS NOT NULL'
        );

        // Keep version_ids clean whenever a single game_version row is deleted
        DB::statement(
            'CREATE OR REPLACE FUNCTION cleanup_dialogue_lines_for_deleted_version()
             RETURNS trigger
             LANGUAGE plpgsql
             AS $$
             BEGIN
                 UPDATE dialogue_lines
                 SET version_ids = array_remove(version_ids, OLD.id::integer)
                 WHERE game_id = OLD.game_id
                   AND version_ids @> ARRAY[OLD.id::integer];

                 DELETE FROM dialogue_lines
                 WHERE game_id = OLD.game_id
                   AND cardinality(version_ids) = 0;

                 RETURN OLD;
             END;
             $$'
        );
        DB::statement('DROP TRIGGER IF EXISTS trg_game_versions_cleanup_dialogue_lines ON game_versions');
        DB::statement(
            'CREATE TRIGGER trg_game_versions_cleanup_dialogue_lines
             AFTER DELETE ON game_versions
             FOR EACH ROW
             EXECUTE FUNCTION cleanup_dialogue_lines_for_deleted_version()'
        );

        Schema::dropIfExists('version_dialogue_lines');
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('DROP TRIGGER IF EXISTS trg_game_versions_cleanup_dialogue_lines ON game_versions');
        DB::statement('DROP FUNCTION IF EXISTS cleanup_dialogue_lines_for_deleted_version()');

        if (! Schema::hasTable('version_dialogue_lines')) {
            DB::statement(
                'CREATE TABLE version_dialogue_lines (
                    id bigserial PRIMARY KEY,
                    created_at timestamp(0) without time zone NULL,
                    updated_at timestamp(0) without time zone NULL,
                    game_version_id bigint NOT NULL REFERENCES game_versions(id) ON DELETE CASCADE,
                    character_id bigint NULL REFERENCES characters(id) ON DELETE SET NULL,
                    iso_code character varying(10) NOT NULL,
                    file_path character varying(255) NOT NULL,
                    line_number integer NOT NULL,
                    text_id bigint NULL,
                    context character varying(255) NULL
                )'
            );
        }

        if (Schema::hasTable('dialogue_lines')) {
            DB::statement(
                'INSERT INTO version_dialogue_lines (
                    game_version_id,
                    character_id,
                    iso_code,
                    file_path,
                    line_number,
                    text_id,
                    context
                )
                SELECT
                    v_id::bigint AS game_version_id,
                    dl.character_id::bigint,
                    dl.iso_code,
                    dl.file_path,
                    dl.line_number,
                    dl.text_id,
                    dl.context
                FROM dialogue_lines dl
                CROSS JOIN LATERAL unnest(dl.version_ids) AS v_id'
            );

            DB::statement(
                'CREATE INDEX IF NOT EXISTS version_dialogue_lines_game_version_id_iso_code_index
                 ON version_dialogue_lines (game_version_id, iso_code)'
            );
            DB::statement(
                'CREATE INDEX IF NOT EXISTS version_dialogue_lines_character_id_index
                 ON version_dialogue_lines (character_id)'
            );
        }

        Schema::dropIfExists('dialogue_lines');
    }
};
