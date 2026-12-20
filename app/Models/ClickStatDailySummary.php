<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ClickStatDailySummary extends Model
{
    protected $fillable = [
        'game_id',
        'date',
        'type',
        'link_id',
        'total_clicks',
        'unique_clicks',
        'first_click_at',
        'last_click_at',
    ];

    public function game(): BelongsTo
    {
        return $this->belongsTo(Game::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'date' => 'date',
            'total_clicks' => 'integer',
            'unique_clicks' => 'integer',
            'first_click_at' => 'datetime',
            'last_click_at' => 'datetime',
        ];
    }
}
