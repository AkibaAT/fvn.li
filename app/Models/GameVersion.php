<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Builders\GameVersionBuilder;
use App\Services\RouteGraphService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class GameVersion extends Model
{
    use HasFactory;

    /** @var array<int, string>|null */
    private static ?array $eagerColumns = null;

    public const DEFERRED_COLUMNS = [
        'route_graph_data',
        'route_graph_unreachable_data',
    ];

    protected $fillable = [
        'published_at',
        'game_id',
        'version',
        'devlog',
        'is_windows',
        'is_linux',
        'is_mac',
        'is_android',
        'is_web',
        'is_latest',
    ];

    protected $hidden = [
        'route_graph_data',
        'route_graph_unreachable_data',
        'stats_error',
    ];

    /**
     * The relationships to touch when this model is saved.
     *
     * This ensures that when a GameVersion is updated, the parent Game
     * model's updated_at timestamp is also updated, which triggers
     * Laravel Scout to re-index the Game in Meilisearch.
     */
    protected $touches = ['game'];

    /**
     * @return array<int, string>
     */
    public static function eagerColumns(): array
    {
        return self::$eagerColumns ??= array_values(array_diff(
            Schema::getColumnListing((new self)->getTable()),
            self::DEFERRED_COLUMNS,
        ));
    }

    protected static function booted(): void
    {
        static::saving(function (GameVersion $version) {
            // When setting a version as latest, ensure no other versions are marked as latest
            if ($version->is_latest) {
                $version->game->gameVersions()
                    ->where('id', '!=', $version->id)
                    ->update(['is_latest' => false]);
            }
        });

        // Note: Dialogue text indexing is now handled by GameVersionObserver
        // which reindexes all dialogue texts for the entire game when a version
        // becomes latest, using the GameDialogueText model for per-game deduplication
    }

    public function newEloquentBuilder($query): GameVersionBuilder
    {
        return new GameVersionBuilder($query);
    }

    public function getAttribute($key)
    {
        if ($this->exists && in_array($key, self::DEFERRED_COLUMNS, true) && ! array_key_exists($key, $this->attributes)) {
            $this->attributes[$key] = $this->newQueryWithoutScopes()->toBase()->where($this->getKeyName(), $this->getKey())->value($key);
            $this->syncOriginalAttribute($key);
        }

        return parent::getAttribute($key);
    }

    public function game(): BelongsTo
    {
        return $this->belongsTo(Game::class);
    }

    public function scopeWithCurrentRouteGraph(Builder $query, bool $includeUnreachable = false): Builder
    {
        $revision = (string) RouteGraphService::GRAPH_REVISION;

        return $query
            ->whereRaw("game_versions.route_graph_data->>'graph_revision' = ?", [$revision])
            ->when($includeUnreachable, fn (Builder $query) => $query
                ->whereRaw("game_versions.route_graph_unreachable_data->>'graph_revision' = ?", [$revision]));
    }

    public function scopeDueForStatsExtraction(Builder $query): Builder
    {
        return $query->where('stats_skipped', false)->where('stats_attempts', '<', 5)
            ->where(fn (Builder $query) => $query->whereNull('stats_retry_at')->orWhere('stats_retry_at', '<=', now()))
            ->where(fn (Builder $query) => $query->whereNotNull('stats_error')
                ->orWhere(fn (Builder $query) => $query->whereNull('stats_completed_at')->whereDoesntHave('languageStats')));
    }

    public function recordStatsFailure(string $error, bool $unsupported = false, bool $resetAttempts = false): void
    {
        $attempts = $resetAttempts || $this->stats_skipped ? 1 : min(5, $this->stats_attempts + 1);
        $delayMinutes = [15, 60, 360, 1440];
        $this->forceFill([
            'stats_attempts' => $attempts,
            'stats_retry_at' => ! $unsupported && isset($delayMinutes[$attempts - 1]) ? now()->addMinutes($delayMinutes[$attempts - 1]) : null,
            'stats_error' => $error,
            'stats_skipped' => $unsupported,
        ])->saveQuietly();
    }

    public function characterStatsWithoutPlaceholders(): HasMany
    {
        return $this->hasMany(VersionCharacterStats::class, 'game_version_id', 'id')
            ->where('version_character_stats.iso_code', 'not like', 'q%')
            ->orderBy('version_character_stats.character_id')
            ->orderBy('version_character_stats.iso_code');
    }

    public function characters(): BelongsToMany
    {
        return $this->belongsToMany(Character::class, 'version_character_stats')
            ->withPivot(['iso_code', 'blocks', 'words']);
    }

    public function getStatsForLanguage(string $isoCode)
    {
        return $this->languageStats()
            ->where('iso_code', $isoCode)
            ->first();
    }

    public function languageStats(): HasMany
    {
        return $this->hasMany(VersionLanguageStats::class);
    }

    public function getDialogueLinesForLanguage(
        string $isoCode,
        ?string $character = null,
        int $limit = 100,
        int $offset = 0
    ): Collection {
        $query = $this->dialogueLines()
            ->where('iso_code', $isoCode)
            ->when($character, function ($q) use ($character) {
                return $q->whereHas('character', function ($sq) use ($character) {
                    $sq->where('character_id', $character);
                });
            })
            ->orderBy('file_path')
            ->orderBy('line_number')
            ->skip($offset)
            ->take($limit);

        return $query->get();
    }

    public function dialogueLines(): Builder
    {
        return DialogueLine::query()
            ->where('dialogue_lines.game_id', $this->game_id)
            ->forVersion((int) $this->id);
    }

    /**
     * Count dialogue lines for a specific language.
     */
    public function countDialogueLinesForLanguage(string $isoCode, ?string $character = null): int
    {
        return $this->dialogueLines()
            ->where('iso_code', $isoCode)
            ->when($character, function ($q) use ($character) {
                return $q->whereHas('character', function ($sq) use ($character) {
                    $sq->where('character_id', $character);
                });
            })
            ->count();
    }

    public function getCharacterStatsForLanguage(string $isoCode): Collection
    {
        return $this->characterStats()
            ->where('iso_code', $isoCode)
            ->orderBy('character_id')
            ->get();
    }

    public function characterStats(): HasMany
    {
        return $this->hasMany(VersionCharacterStats::class);
    }

    public function getSupportedLanguageCodes(): array
    {
        return $this->supportedLanguages()
            ->pluck('iso_code')
            ->toArray();
    }

    public function supportedLanguages(): HasMany
    {
        return $this->hasMany(VersionSupportedLanguage::class);
    }

    /**
     * Add a supported language to this version
     * Updated to include is_available parameter
     */
    public function addSupportedLanguage(string $isoCode, bool $isAvailable = true): void
    {
        $this->supportedLanguages()->updateOrCreate(
            ['iso_code' => $isoCode],
            ['is_available' => $isAvailable]
        );
    }

    public function removeSupportedLanguage(string $isoCode): void
    {
        $this->supportedLanguages()
            ->where('iso_code', $isoCode)
            ->delete();
    }

    public function saveFileStats(array $stats): void
    {
        // PostgreSQL bigint maximum value
        $maxBigInt = 9223372036854775807;

        $this->fileCategories()->delete();

        foreach ($stats as $category => $categoryData) {
            if ($category === 'summary') {
                continue;
            }

            $summary = $stats['summary'];
            $totalCount = $summary["total_{$category}"] ?? 0;

            $totalSize = 0;
            foreach ($categoryData as $extension => $data) {
                $size = $data['total_size'] ?? 0;

                if ($size > $maxBigInt || $size < 0) {
                    Log::warning('File size overflow detected in stats', [
                        'game_version_id' => $this->id,
                        'category' => $category,
                        'extension' => $extension,
                        'reported_size' => $size,
                        'capped_to' => $maxBigInt,
                    ]);
                    $size = $maxBigInt;
                }

                if ($totalSize > $maxBigInt - $size) {
                    $totalSize = $maxBigInt;
                } else {
                    $totalSize += $size;
                }
            }

            // Cap total in case the sum overflowed
            if ($totalSize > $maxBigInt || $totalSize < 0) {
                Log::warning('Total size overflow detected in stats', [
                    'game_version_id' => $this->id,
                    'category' => $category,
                    'calculated_size' => $totalSize,
                    'capped_to' => $maxBigInt,
                ]);
                $totalSize = $maxBigInt;
            }

            $categoryModel = $this->fileCategories()->create([
                'category' => $category,
                'total_count' => $totalCount,
                'total_size' => $totalSize,
            ]);

            foreach ($categoryData as $extension => $data) {
                $size = $data['total_size'] ?? 0;
                if ($size > $maxBigInt || $size < 0) {
                    $size = $maxBigInt;
                }

                $categoryModel->fileTypes()->create([
                    'extension' => $extension,
                    'count' => $data['count'],
                    'size' => $size,
                ]);
            }
        }
    }

    public function fileCategories(): HasMany
    {
        return $this->hasMany(VersionFileCategory::class);
    }

    public function routeLabels(): HasMany
    {
        return $this->hasMany(VersionRouteLabel::class);
    }

    public function routeEdges(): HasMany
    {
        return $this->hasMany(VersionRouteEdge::class);
    }

    public function routeMenuChoices(): HasMany
    {
        return $this->hasMany(VersionRouteMenuChoice::class);
    }

    public function routeVariables(): HasMany
    {
        return $this->hasMany(VersionRouteVariable::class);
    }

    public function routeVariableChanges(): HasMany
    {
        return $this->hasMany(VersionRouteVariableChange::class);
    }

    public function routePaths(): HasMany
    {
        return $this->hasMany(VersionRoutePath::class);
    }

    public function isLanguageAvailable(string $isoCode): bool
    {
        $support = $this->supportedLanguages()
            ->where('iso_code', $isoCode)
            ->first();

        return $support && $support->is_available;
    }

    public function setLanguageAvailability(string $isoCode, bool $isAvailable): bool
    {
        $support = $this->supportedLanguages()
            ->where('iso_code', $isoCode)
            ->first();

        if (! $support) {
            return false;
        }

        $support->is_available = $isAvailable;

        return $support->save();
    }

    public function getAvailableLanguages(): Collection
    {
        return $this->supportedLanguages()
            ->where('is_available', true)
            ->with('language')
            ->get()
            ->map(fn ($sl) => [
                'iso_code' => $sl->iso_code,
                'ref_name' => $sl->language->ref_name,
                'flag_code' => $sl->language->flag_code,
            ]);
    }

    /**
     * Copy language availability settings from a previous version
     */
    public function copyLanguageAvailabilityFrom(GameVersion $sourceVersion): void
    {
        $sourceSettings = $sourceVersion->supportedLanguages()
            ->select(['iso_code', 'is_available'])
            ->get();

        foreach ($sourceSettings as $sourceSetting) {
            $targetLanguage = $this->supportedLanguages()
                ->where('iso_code', $sourceSetting->iso_code)
                ->first();

            if ($targetLanguage) {
                $targetLanguage->is_available = $sourceSetting->is_available;
                $targetLanguage->save();
            }
        }
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'published_at' => 'datetime',
            'stats_completed_at' => 'datetime',
            'stats_retry_at' => 'datetime',
            'stats_attempts' => 'integer',
            'stats_skipped' => 'boolean',
            'is_windows' => 'boolean',
            'is_linux' => 'boolean',
            'is_mac' => 'boolean',
            'is_android' => 'boolean',
            'is_web' => 'boolean',
            'is_latest' => 'boolean',
            'route_graph_data' => 'array',
            'route_graph_unreachable_data' => 'array',
        ];
    }
}
