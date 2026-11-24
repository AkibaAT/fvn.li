<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\DB;

class AdditionRequest extends Model
{
    use HasFactory;

    /**
     * Available status values.
     */
    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const MODERATION_REJECTION_REASON = 'Hidden by moderation';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'game_url',
        'normalized_url',
        'platform',
        'status',
        'rejection_reason',
        'game_id',
        'discord_server_id',
        'reviewed_at',
        'reviewed_by',
        'discord_notified_at',
    ];

    /**
     * Get all available status values.
     *
     * @return array<string>
     */
    public static function getStatuses(): array
    {
        return [
            self::STATUS_PENDING,
            self::STATUS_APPROVED,
            self::STATUS_REJECTED,
        ];
    }

    public static function findOrCreateForUrl(string $url, ?string $platform = null): ?array
    {
        // Don't create requests for games that already exist and are visible
        if (self::gameAlreadyExists($url)) {
            return null;
        }

        $normalizedUrl = self::normalizeUrl($url);

        $request = self::where('normalized_url', $normalizedUrl)->first();
        $isNew = $request === null;

        $request ??= self::create([
            'game_url' => $url,
            'normalized_url' => $normalizedUrl,
            'platform' => $platform,
            'status' => self::STATUS_PENDING,
        ]);

        if ($request->isPending() && self::matchingGames($url)?->where('is_moderation_hidden', true)->exists()) {
            $request->reject(null, self::MODERATION_REJECTION_REASON);
        }

        return [$request, $isNew];
    }

    public static function gameAlreadyExists(string $url): bool
    {
        return (bool) self::matchingGames($url)?->where('is_visible', true)->exists();
    }

    public static function rejectPendingForGame(Game $game): void
    {
        $normalizedUrls = array_map(self::normalizeUrl(...), array_values(array_filter((array) $game->url)));

        self::where('status', self::STATUS_PENDING)
            ->whereIn('normalized_url', $normalizedUrls)
            ->get()
            ->each(fn (self $request) => $request->reject(null, self::MODERATION_REJECTION_REASON));
    }

    /**
     * Normalize a URL for deduplication.
     * Removes protocol, www, trailing slashes, and query parameters.
     */
    public static function normalizeUrl(string $url): string
    {
        $normalized = preg_replace('/^https?:\/\/(www\.)?/', '', $url);

        $normalized = rtrim($normalized, '/');

        $normalized = strtok($normalized, '?');
        $normalized = strtok($normalized, '#');

        return strtolower($normalized);
    }

    /**
     * @return Builder<Game>|null
     */
    private static function matchingGames(string $url): ?Builder
    {
        $possibleUrls = self::buildUrlVariants($url, self::normalizeUrl($url));

        if (empty($possibleUrls)) {
            return null;
        }

        $platformKeys = ['itch_io', 'steam', 'other'];

        return Game::where(function ($query) use ($platformKeys, $possibleUrls) {
            $isFirstCondition = true;

            foreach ($platformKeys as $platformKey) {
                $column = DB::raw("url->>'{$platformKey}'");

                if ($isFirstCondition) {
                    $query->whereIn($column, $possibleUrls);
                    $isFirstCondition = false;

                    continue;
                }

                $query->orWhereIn($column, $possibleUrls);
            }
        });
    }

    /**
     * Build the set of URL variants we use for deduplication lookups.
     *
     * @return array<int, string>
     */
    private static function buildUrlVariants(string $originalUrl, string $normalizedUrl): array
    {
        $variants = array_filter([
            $originalUrl,
            $normalizedUrl ? "https://{$normalizedUrl}" : null,
            $normalizedUrl ? "http://{$normalizedUrl}" : null,
            $normalizedUrl ? "https://www.{$normalizedUrl}" : null,
            $normalizedUrl ? "http://www.{$normalizedUrl}" : null,
        ]);

        return array_values(array_unique($variants));
    }

    public function game(): BelongsTo
    {
        return $this->belongsTo(Game::class);
    }

    public function discordServer(): BelongsTo
    {
        return $this->belongsTo(DiscordServer::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /**
     * Add a user to this request if they haven't already requested it.
     */
    public function addUser(User $user): bool
    {
        if ($this->users()->where('user_id', $user->id)->exists()) {
            return false; // User already requested this
        }

        $this->users()->attach($user->id);

        return true;
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'addition_request_users')
            ->withTimestamps()
            ->orderBy('addition_request_users.created_at');
    }

    public function removeUser(User $user): bool
    {
        if (! $this->users()->where('user_id', $user->id)->exists()) {
            return false; // User wasn't associated with this request
        }

        $this->users()->detach($user->id);

        // If no users are left associated with this request and it's still pending,
        // we can delete the entire request
        if ($this->users()->count() === 0 && $this->isPending()) {
            $this->delete();
        }

        return true;
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function canBeCancelledByUser(User $user): bool
    {
        return $this->isPending() && $this->users()->where('user_id', $user->id)->exists();
    }

    public function isApproved(): bool
    {
        return $this->status === self::STATUS_APPROVED;
    }

    public function isRejected(): bool
    {
        return $this->status === self::STATUS_REJECTED;
    }

    /**
     * Mark this request as approved.
     */
    public function approve(User $reviewer, ?Game $game = null): void
    {
        $this->update([
            'status' => self::STATUS_APPROVED,
            'reviewed_at' => now(),
            'reviewed_by' => $reviewer->id,
            'game_id' => $game?->id ?? $this->game_id,
            'rejection_reason' => null,
        ]);
    }

    /**
     * Mark this request as rejected.
     */
    public function reject(?User $reviewer, ?string $adminNotes = null): void
    {
        $this->update([
            'status' => self::STATUS_REJECTED,
            'reviewed_at' => now(),
            'reviewed_by' => $reviewer?->id,
            'rejection_reason' => $adminNotes,
            'game_id' => null,
        ]);
    }

    public function getStatusLabelAttribute(): string
    {
        return match ($this->status) {
            self::STATUS_PENDING => 'Pending Review',
            self::STATUS_APPROVED => 'Approved',
            self::STATUS_REJECTED => 'Rejected',
            default => 'Unknown',
        };
    }

    public function getStatusColorAttribute(): string
    {
        return match ($this->status) {
            self::STATUS_PENDING => 'yellow',
            self::STATUS_APPROVED => 'green',
            self::STATUS_REJECTED => 'red',
            default => 'gray',
        };
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'reviewed_at' => 'datetime',
            'discord_notified_at' => 'datetime',

        ];
    }
}
