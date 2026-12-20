<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DialogueLine extends Model
{
    use HasFactory;

    protected $table = 'version_dialogue_lines';

    protected $fillable = [
        'game_version_id',
        'character_id',
        'iso_code',
        'file_path',
        'line_number',
        'text_id',
        'context',
    ];

    public function gameVersion(): BelongsTo
    {
        return $this->belongsTo(GameVersion::class);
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
     * Scope query to include text content in a single query.
     */
    public function scopeWithTextContent(Builder $query): Builder
    {
        return $query->join('unique_dialogue_texts', 'version_dialogue_lines.text_id', '=', 'unique_dialogue_texts.id')
            ->addSelect([
                'version_dialogue_lines.*',
                'unique_dialogue_texts.text_content',
            ]);
    }
}
