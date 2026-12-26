<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property list<array<string, mixed>> $cookies
 */
class ItchSession extends Model
{
    protected $fillable = ['cookies'];

    protected $hidden = ['cookies'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'cookies' => 'encrypted:array',
        ];
    }
}
