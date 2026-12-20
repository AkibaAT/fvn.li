<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\PgIntArray;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

class DialogueLine extends Model
{
    use HasFactory;

    public $timestamps = false;

    protected $table = 'dialogue_lines';

    protected $fillable = [
        'game_id',
        'character_id',
        'iso_code',
        'file_path',
        'line_number',
        'text_id',
        'context',
        'occurrence',
        'occurrence_key',
        'version_ids',
    ];

    public function save(array $options = []): bool
    {
        $this->ensureOccurrenceKey();

        return parent::save($options);
    }

    protected static function booted(): void
    {
        static::saving(function (DialogueLine $line): void {
            $line->ensureOccurrenceKey();
        });
    }

    private function ensureOccurrenceKey(): void
    {
        if ($this->occurrence === null) {
            $this->occurrence = 1;
        }

        if ($this->file_path === null) {
            $this->file_path = '';
        }

        if ($this->line_number === null) {
            $this->line_number = 0;
        }

        if (
            empty($this->occurrence_key)
            || $this->isDirty(['game_id', 'character_id', 'iso_code', 'file_path', 'line_number', 'context', 'text_id', 'occurrence'])
        ) {
            $this->occurrence_key = self::computeOccurrenceKey(
                (int) $this->game_id,
                $this->character_id !== null ? (int) $this->character_id : null,
                (string) $this->iso_code,
                (string) $this->file_path,
                (int) $this->line_number,
                $this->context !== null ? (string) $this->context : null,
                $this->text_id !== null ? (int) $this->text_id : null,
                (int) $this->occurrence
            );
        }
    }

    /**
     * Compute the deterministic UUID occurrence key matching the PostgreSQL
     * md5(game_id || chr(31) || ...)::uuid expression.
     */
    public static function computeOccurrenceKey(
        int $gameId,
        ?int $characterId,
        string $isoCode,
        string $filePath,
        int $lineNumber,
        ?string $context,
        ?int $textId,
        int $occurrence = 1
    ): string {
        $raw = md5(implode("\x1f", [
            (string) $gameId,
            $characterId !== null ? (string) $characterId : '',
            $isoCode,
            $filePath,
            (string) $lineNumber,
            $context ?? '',
            $textId !== null ? (string) $textId : '',
            (string) $occurrence,
        ]));

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($raw, 0, 8),
            substr($raw, 8, 4),
            substr($raw, 12, 4),
            substr($raw, 16, 4),
            substr($raw, 20, 12)
        );
    }

    /**
     * Detach a single game version from all dialogue lines and remove any
     * lines that no longer belong to any version.
     */
    public static function detachVersion(int $versionId, ?int $gameId = null): int
    {
        $gameClause = $gameId !== null ? 'game_id = ? AND ' : '';
        $updateBindings = $gameId !== null ? [$versionId, $gameId, $versionId] : [$versionId, $versionId];

        $updated = DB::affectingStatement(
            "UPDATE dialogue_lines
             SET version_ids = array_remove(version_ids, ?::integer)
             WHERE {$gameClause}version_ids @> ARRAY[?::integer]",
            $updateBindings
        );

        if ($updated > 0) {
            $deleteBindings = $gameId !== null ? [$gameId] : [];
            DB::affectingStatement(
                "DELETE FROM dialogue_lines
                 WHERE {$gameClause}cardinality(version_ids) = 0",
                $deleteBindings
            );
        }

        return $updated;
    }

    /**
     * Upsert a batch of dialogue lines for a single game version, appending
     * $versionId into version_ids when an identical line already exists in
     * another version of the same game.
     *
     * @param  array<int, array{character_id: ?int, iso_code: string, file_path: string, line_number: int, text_id: ?int, context: ?string, occurrence: int}>  $rows
     */
    public static function upsertVersionBatch(int $gameId, int $versionId, array $rows): int
    {
        if ($rows === []) {
            return 0;
        }

        $placeholders = [];
        $bindings = [];
        $versionArrayLiteral = '{' . $versionId . '}';

        foreach ($rows as $row) {
            $occurrence = (int) $row['occurrence'];
            $characterId = $row['character_id'] !== null ? (int) $row['character_id'] : null;
            $textId = $row['text_id'] !== null ? (int) $row['text_id'] : null;
            $context = $row['context'] !== null ? (string) $row['context'] : null;
            $filePath = (string) $row['file_path'];
            $lineNumber = (int) $row['line_number'];
            $isoCode = (string) $row['iso_code'];

            $occurrenceKey = self::computeOccurrenceKey(
                $gameId,
                $characterId,
                $isoCode,
                $filePath,
                $lineNumber,
                $context,
                $textId,
                $occurrence
            );

            $placeholders[] = '(?, ?, ?, ?, ?, ?, ?, ?, ?::uuid, ?::integer[])';
            array_push(
                $bindings,
                $gameId,
                $characterId,
                $isoCode,
                $filePath,
                $lineNumber,
                $textId,
                $context,
                $occurrence,
                $occurrenceKey,
                $versionArrayLiteral
            );
        }

        $valuesSql = implode(', ', $placeholders);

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
            VALUES {$valuesSql}
            ON CONFLICT (game_id, occurrence_key) DO UPDATE SET
                version_ids = CASE
                    WHEN dialogue_lines.version_ids @> EXCLUDED.version_ids THEN dialogue_lines.version_ids
                    ELSE ARRAY(
                        SELECT DISTINCT v
                        FROM unnest(dialogue_lines.version_ids || EXCLUDED.version_ids) AS v
                        ORDER BY v
                    )
                END",
            $bindings
        );

        return count($rows);
    }

    /**
     * Reassign a single dialogue line's character within a specific version,
     * updating in place when possible and splitting/merging when shared or colliding.
     */
    public static function reassignCharacterForVersion(int $lineId, int $versionId, int $newCharacterId): void
    {
        DB::transaction(function () use ($lineId, $versionId, $newCharacterId): void {
            $line = DB::table('dialogue_lines')->where('id', $lineId)->first();
            if (! $line) {
                return;
            }

            $versionIds = PgIntArray::parse($line->version_ids);
            if (! in_array($versionId, $versionIds, true)) {
                return;
            }

            $newOccurrenceKey = self::computeOccurrenceKey(
                (int) $line->game_id,
                $newCharacterId,
                (string) $line->iso_code,
                (string) $line->file_path,
                (int) $line->line_number,
                $line->context !== null ? (string) $line->context : null,
                $line->text_id !== null ? (int) $line->text_id : null,
                (int) $line->occurrence
            );

            $remainingVersions = array_values(array_diff($versionIds, [$versionId]));
            $collisionExists = DB::table('dialogue_lines')
                ->where('game_id', $line->game_id)
                ->where('occurrence_key', $newOccurrenceKey)
                ->where('id', '!=', $lineId)
                ->exists();

            if ($remainingVersions === [] && ! $collisionExists) {
                DB::table('dialogue_lines')
                    ->where('id', $lineId)
                    ->update([
                        'character_id' => $newCharacterId,
                        'occurrence_key' => $newOccurrenceKey,
                    ]);

                return;
            }

            if ($remainingVersions === []) {
                DB::table('dialogue_lines')->where('id', $lineId)->delete();
            } else {
                DB::table('dialogue_lines')
                    ->where('id', $lineId)
                    ->update(['version_ids' => PgIntArray::format($remainingVersions)]);
            }

            self::upsertVersionBatch((int) $line->game_id, $versionId, [[
                'character_id' => $newCharacterId,
                'iso_code' => (string) $line->iso_code,
                'file_path' => (string) $line->file_path,
                'line_number' => (int) $line->line_number,
                'text_id' => $line->text_id !== null ? (int) $line->text_id : null,
                'context' => $line->context !== null ? (string) $line->context : null,
                'occurrence' => (int) $line->occurrence,
            ]]);
        });
    }

    /**
     * Reassign all NULL character_id rows for a game to $narratorCharacterId,
     * updating in place when possible and merging cleanly on occurrence_key collisions.
     */
    public static function reassignNullCharactersForGame(int $gameId, int $narratorCharacterId): int
    {
        return DB::transaction(function () use ($gameId, $narratorCharacterId): int {
            $nullRows = DB::table('dialogue_lines')
                ->where('game_id', $gameId)
                ->whereNull('character_id')
                ->get();

            if ($nullRows->isEmpty()) {
                return 0;
            }

            foreach ($nullRows as $row) {
                $occurrenceKey = self::computeOccurrenceKey(
                    $gameId,
                    $narratorCharacterId,
                    (string) $row->iso_code,
                    (string) $row->file_path,
                    (int) $row->line_number,
                    $row->context !== null ? (string) $row->context : null,
                    $row->text_id !== null ? (int) $row->text_id : null,
                    (int) $row->occurrence
                );

                $collisionExists = DB::table('dialogue_lines')
                    ->where('game_id', $gameId)
                    ->where('occurrence_key', $occurrenceKey)
                    ->where('id', '!=', $row->id)
                    ->exists();

                if (! $collisionExists) {
                    DB::table('dialogue_lines')
                        ->where('id', $row->id)
                        ->update([
                            'character_id' => $narratorCharacterId,
                            'occurrence_key' => $occurrenceKey,
                        ]);

                    continue;
                }

                DB::table('dialogue_lines')->where('id', $row->id)->delete();

                DB::statement(
                    'UPDATE dialogue_lines
                     SET version_ids = ARRAY(
                         SELECT DISTINCT v
                         FROM unnest(version_ids || ?::integer[]) AS v
                         ORDER BY v
                     )
                     WHERE game_id = ?
                       AND occurrence_key = ?::uuid',
                    [
                        PgIntArray::format($row->version_ids),
                        $gameId,
                        $occurrenceKey,
                    ]
                );
            }

            return $nullRows->count();
        });
    }

    public function game(): BelongsTo
    {
        return $this->belongsTo(Game::class);
    }

    public function character(): BelongsTo
    {
        return $this->belongsTo(Character::class);
    }

    public function language(): BelongsTo
    {
        return $this->belongsTo(Language::class, 'iso_code', 'id');
    }

    public function text(): BelongsTo
    {
        return $this->belongsTo(UniqueDialogueText::class, 'text_id');
    }

    public function getTextContentAttribute(): ?string
    {
        return $this->text?->text_content;
    }

    public function setTextContentAttribute(string $value): void
    {
        $textHash = md5($value);

        $text = UniqueDialogueText::firstOrCreate(
            ['text_hash' => $textHash],
            ['text_content' => $value]
        );

        $this->attributes['text_id'] = $text->id;
    }

    /**
     * Scope query to lines belonging to a specific game version.
     */
    public function scopeForVersion(Builder $query, int $versionId): Builder
    {
        return $query->whereRaw('dialogue_lines.version_ids @> ARRAY[?::integer]', [$versionId]);
    }

    /**
     * Scope query to lines belonging to any of the given game versions.
     *
     * @param  array<int, int|string>  $versionIds
     */
    public function scopeForVersions(Builder $query, array $versionIds): Builder
    {
        $ids = PgIntArray::parse($versionIds);
        if ($ids === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereRaw('dialogue_lines.version_ids && ?::integer[]', [PgIntArray::format($ids)]);
    }

    /**
     * Scope query to include text content in a single query.
     */
    public function scopeWithTextContent(Builder $query): Builder
    {
        return $query->join('unique_dialogue_texts', 'dialogue_lines.text_id', '=', 'unique_dialogue_texts.id')
            ->addSelect([
                'dialogue_lines.*',
                'unique_dialogue_texts.text_content',
            ]);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'game_id' => 'integer',
            'character_id' => 'integer',
            'line_number' => 'integer',
            'text_id' => 'integer',
            'occurrence' => 'integer',
            'version_ids' => PgIntArray::class,
        ];
    }
}
