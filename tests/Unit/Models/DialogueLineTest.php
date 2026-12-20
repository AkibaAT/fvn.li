<?php

declare(strict_types=1);

use App\Models\Character;
use App\Models\DialogueLine;
use App\Models\Game;
use App\Models\GameVersion;
use App\Models\UniqueDialogueText;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->game = Game::factory()->create();
    $this->version = GameVersion::factory()->for($this->game)->create();
    $this->character = Character::factory()->for($this->game)->create();
    $this->uniqueText = UniqueDialogueText::factory()->create([
        'text_content' => 'Hello, this is a test dialogue line.',
        'text_hash' => md5('Hello, this is a test dialogue line.'),
    ]);

    $this->dialogue = DialogueLine::factory()
        ->forVersion($this->version)
        ->for($this->character)
        ->create([
            'text_id' => $this->uniqueText->id,
            'iso_code' => 'eng',
            'file_path' => 'chapter1/intro.rpy',
            'line_number' => 42,
            'context' => 'main_story',
        ]);
});

test('text content accessor returns content from related text', function () {
    expect($this->dialogue->text_content)->toBe('Hello, this is a test dialogue line.');
});

test('text content accessor returns null when no text relation', function () {
    $dialogue = new DialogueLine;

    expect($dialogue->text_content)->toBeNull();
});

test('text content mutator creates unique dialogue text', function () {
    $dialogue = new DialogueLine([
        'game_id' => $this->game->id,
        'version_ids' => [$this->version->id],
        'character_id' => $this->character->id,
        'iso_code' => 'eng',
    ]);

    $textContent = 'This is a new dialogue line for testing.';
    $dialogue->text_content = $textContent;

    expect($dialogue->text_id)->not()->toBeNull();

    // Verify the UniqueDialogueText was created
    $uniqueText = UniqueDialogueText::find($dialogue->text_id);
    expect($uniqueText->text_content)->toBe($textContent)
        ->and($uniqueText->text_hash)->toBe(md5($textContent));
});

test('text content mutator reuses existing unique dialogue text', function () {
    $existingText = UniqueDialogueText::factory()->create([
        'text_content' => 'Reused dialogue text',
        'text_hash' => md5('Reused dialogue text'),
    ]);

    $dialogue = new DialogueLine([
        'game_id' => $this->game->id,
        'version_ids' => [$this->version->id],
        'character_id' => $this->character->id,
        'iso_code' => 'eng',
    ]);

    $dialogue->text_content = 'Reused dialogue text';

    expect($dialogue->text_id)->toBe($existingText->id);
});

test('withTextContent scope includes text content in query', function () {
    $results = DialogueLine::withTextContent()
        ->where('dialogue_lines.id', $this->dialogue->id)
        ->first();

    expect($results->text_content)->toBe('Hello, this is a test dialogue line.');
});

test('deleting a game version strips its id from version_ids and prunes orphaned lines', function () {
    $secondVersion = GameVersion::factory()->for($this->game)->create();

    // Shared line across both versions
    DialogueLine::upsertVersionBatch($this->game->id, $secondVersion->id, [[
        'character_id' => $this->character->id,
        'iso_code' => 'eng',
        'file_path' => 'chapter1/intro.rpy',
        'line_number' => 42,
        'text_id' => $this->uniqueText->id,
        'context' => 'main_story',
        'occurrence' => 1,
    ]]);

    // Line exclusive to second version
    $secondOnly = DialogueLine::factory()
        ->forVersion($secondVersion)
        ->for($this->character)
        ->create([
            'text_id' => $this->uniqueText->id,
            'iso_code' => 'eng',
            'file_path' => 'chapter2/new.rpy',
            'line_number' => 99,
            'context' => 'epilogue',
        ]);

    $this->dialogue->refresh();
    expect($this->dialogue->version_ids)->toContain($this->version->id, $secondVersion->id);

    $secondVersion->delete();

    $this->dialogue->refresh();
    expect($this->dialogue->version_ids)->toBe([$this->version->id])
        ->and(DialogueLine::whereKey($secondOnly->id)->exists())->toBeFalse();
});
