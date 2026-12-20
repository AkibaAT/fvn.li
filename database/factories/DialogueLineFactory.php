<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Character;
use App\Models\DialogueLine;
use App\Models\GameVersion;
use App\Models\UniqueDialogueText;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DialogueLine>
 */
class DialogueLineFactory extends Factory
{
    private static int $sequenceCounter = 1;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $languageCodes = ['eng', 'jpn', 'fra', 'deu', 'spa'];
        $filePaths = [
            'script.rpy',
            'chapter1/intro.rpy',
            'chapter2/main.rpy',
            'characters/dialogue.rpy',
        ];

        $dialogueTexts = [
            'Hello, how are you today?',
            'I never expected to see you here.',
            'The weather is quite nice, isn\'t it?',
            'Let me tell you a story...',
            'This is an important decision.',
            'I understand your feelings.',
            'What do you think we should do?',
        ];

        $lineNumber = self::$sequenceCounter++;

        return [
            'game_id' => null,
            'version_ids' => function (array $attributes): array {
                if (! empty($attributes['game_id'])) {
                    $version = GameVersion::factory()->create(['game_id' => $attributes['game_id']]);

                    return [(int) $version->id];
                }

                $version = GameVersion::factory()->create();

                return [(int) $version->id];
            },
            'character_id' => Character::factory(),
            'iso_code' => fake()->randomElement($languageCodes),
            'file_path' => fake()->randomElement($filePaths),
            'line_number' => $lineNumber,
            'text_id' => function () use ($dialogueTexts) {
                $text = fake()->randomElement($dialogueTexts);

                return UniqueDialogueText::firstOrCreate(
                    ['text_hash' => md5($text)],
                    ['text_content' => $text]
                )->id;
            },
            'context' => fake()->optional()->word(),
            'occurrence' => 1,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (DialogueLine $line): void {
            if (empty($line->game_id) && ! empty($line->version_ids)) {
                $line->game_id = (int) GameVersion::whereKey($line->version_ids[0])->value('game_id');
            }
        });
    }

    /**
     * Attach the dialogue line to one or more specific GameVersions.
     */
    public function forVersion(GameVersion $version, GameVersion ...$additionalVersions): static
    {
        $versionIds = array_map(
            static fn (GameVersion $v): int => (int) $v->id,
            [$version, ...$additionalVersions]
        );

        return $this->state([
            'game_id' => (int) $version->game_id,
            'version_ids' => $versionIds,
        ]);
    }

    /**
     * Create a dialogue line in English.
     */
    public function english(): static
    {
        return $this->state([
            'iso_code' => 'eng',
        ]);
    }

    /**
     * Create a dialogue line in Japanese.
     */
    public function japanese(): static
    {
        return $this->state([
            'iso_code' => 'jpn',
        ]);
    }

    /**
     * Create a dialogue line with specific text content.
     */
    public function withText(string $textContent): static
    {
        return $this->state([
            'text_id' => function () use ($textContent) {
                return UniqueDialogueText::firstOrCreate(
                    ['text_hash' => md5($textContent)],
                    ['text_content' => $textContent]
                )->id;
            },
        ]);
    }

    /**
     * Create a dialogue line in a specific file.
     */
    public function inFile(string $filePath): static
    {
        return $this->state([
            'file_path' => $filePath,
        ]);
    }
}
