<?php

declare(strict_types=1);

use App\Models\Character;
use App\Models\DialogueLine;
use App\Models\Game;
use App\Models\GameVersion;
use App\Models\Language;
use App\Models\LanguageMapping;
use App\Services\DialogueSearchService;
use App\Services\GameStatsDialoguePersister;
use App\Services\GameStatsRouteGraphPersister;
use App\Services\GameStatsService;
use App\Services\RenpyStatsLocalExtractor;
use App\Services\RenpyStatsSandboxClient;
use App\Support\Stats\ArrayStatsPayload;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

it('stores a processed archive and removes the temporary source file', function () {
    Storage::fake();

    $tempFile = tempnam(sys_get_temp_dir(), 'stats-archive-');
    file_put_contents($tempFile, 'archive-content');

    app(GameStatsService::class)->storeProcessedFile($tempFile, 'game.zip', 42, 99);

    Storage::assertExists('games/42/99/game.zip');
    expect(File::exists($tempFile))->toBeFalse()
        ->and(Storage::get('games/42/99/game.zip'))->toBe('archive-content');
});

it('throws when the temporary processed file is missing', function () {
    app(GameStatsService::class)->storeProcessedFile('/tmp/fvn-missing-archive.zip', 'game.zip', 42, 99);
})->throws(RuntimeException::class, 'Temporary file no longer exists');

it('rejects unsafe processed archive filenames without deleting the temporary source', function () {
    Storage::fake();

    $tempFile = tempnam(sys_get_temp_dir(), 'stats-archive-');
    file_put_contents($tempFile, 'archive-content');

    try {
        expect(fn () => app(GameStatsService::class)->storeProcessedFile($tempFile, '../target.zip', 42, 99))
            ->toThrow(RuntimeException::class, 'path separators')
            ->and(File::exists($tempFile))->toBeTrue()
            ->and(Storage::exists('games/42/target.zip'))->toBeFalse();
    } finally {
        @unlink($tempFile);
    }
});

it('persists route graph labels edges menu choices variables and variable changes', function () {
    $game = Game::factory()->create();
    $version = GameVersion::factory()->for($game)->create();
    $version->forceFill([
        'route_graph_data' => ['stale' => true],
        'route_graph_unreachable_data' => ['stale' => true],
    ])->save();

    $service = app(GameStatsRouteGraphPersister::class);

    $service->save($version, new ArrayStatsPayload([
        'route_labels' => [
            [
                'name' => 'start',
                'file' => 'script.rpy',
                'line' => 1,
                'returns_to_caller' => true,
            ],
        ],
        'route_edges' => [
            [
                'from_label' => 'start',
                'to_label' => 'good_end',
                'edge_type' => 'jump',
                'condition' => 'points > 3',
                'file' => 'script.rpy',
                'line' => 5,
            ],
        ],
        'route_menu_choices' => [
            [
                'from_label' => 'start',
                'prompt' => 'Choose',
                'prompt_translations' => ['en' => 'Choose'],
                'menu_line' => 6,
                'text' => 'Go',
                'translations' => ['en' => 'Go'],
                'condition' => 'available',
                'enclosing_condition' => 'seen_intro',
                'choice_condition' => 'points > 3',
                'menu_branch' => 'good',
                'menu_condition_stack' => ['seen_intro'],
                'parent_menu_line' => 6,
                'parent_choice_line' => 7,
                'target_label' => 'good_end',
                'edge_type' => 'menu',
                'file' => 'script.rpy',
                'line' => 7,
            ],
        ],
        'route_variables' => [
            ['name' => 'points', 'default_value' => '0', 'type' => 'default', 'file' => 'script.rpy', 'line' => 2],
            ['name' => 'points', 'default_value' => '1', 'type' => 'define', 'file' => 'script.rpy', 'line' => 3],
        ],
        'route_variable_changes' => [
            [
                'label' => 'start',
                'variable' => 'points',
                'operation' => '+=',
                'value' => '1',
                'file' => 'script.rpy',
                'line' => 8,
                'context' => 'choice',
                'condition' => 'available',
                'condition_stack' => ['available'],
            ],
        ],
    ]));

    expect($version->fresh()->route_graph_data)->toBeNull()
        ->and($version->fresh()->route_graph_unreachable_data)->toBeNull()
        ->and(DB::table('version_route_labels')->where('game_version_id', $version->id)->count())->toBe(1)
        ->and(DB::table('version_route_edges')->where('game_version_id', $version->id)->value('condition'))->toBe('points > 3')
        ->and(DB::table('version_route_menu_choices')->where('game_version_id', $version->id)->value('target_label'))->toBe('good_end')
        ->and(DB::table('version_route_variables')->where('game_version_id', $version->id)->count())->toBe(1)
        ->and(DB::table('version_route_variable_changes')->where('game_version_id', $version->id)->value('operation'))->toBe('+=');
});

it('normalizes ordinary text but strips excessive combining marks', function () {
    $service = app(GameStatsDialoguePersister::class);

    $ordinary = "Cafe\u{0301}";
    $zalgo = "a\u{0301}\u{0302}\u{0303}\u{0304}\u{0305}\u{0306}\u{0307}\u{0308}\u{0309}\u{030A}";

    expect($service->processText($ordinary))->toBe("Caf\u{00E9}")
        ->and($service->isZalgo($ordinary))->toBeFalse()
        ->and($service->isZalgo($zalgo))->toBeTrue()
        ->and($service->processText($zalgo))->toBe('a');
});

it('bounds zalgo detection memory for very long combining mark text', function () {
    $service = app(GameStatsDialoguePersister::class);
    $zalgo = 'a' . str_repeat("\u{0301}", 100000);

    $before = memory_get_usage(true);
    $processed = $service->processText($zalgo);
    $after = memory_get_usage(true);

    expect($processed)->toBe('a')
        ->and($after - $before)->toBeLessThan(8 * 1024 * 1024);
});

it('truncates oversized ordinary dialogue text before storage processing', function () {
    $service = app(GameStatsDialoguePersister::class);
    $text = str_repeat('a', 70000);

    $processed = $service->processText($text);

    expect(strlen($processed))->toBe(65536);
});

it('creates new characters with all relevant display languages and preserves existing names', function () {
    $game = Game::factory()->create();
    $service = app(GameStatsDialoguePersister::class);

    $newCharacter = $service->createCharacter(
        $game->id,
        'akira',
        ['jpn'],
        'deu'
    );

    expect($newCharacter)->toBeInstanceOf(Character::class)
        ->and($newCharacter->display_names)->toMatchArray([
            'jpn' => 'akira',
            'eng' => 'akira',
            'deu' => 'akira',
        ]);

    $newCharacter->forceFill(['display_names' => ['eng' => 'Akira']])->save();

    $existing = $service->createCharacter(
        $game->id,
        'akira',
        ['jpn'],
        'eng'
    );

    expect($existing->id)->toBe($newCharacter->id)
        ->and($existing->display_names)->toMatchArray([
            'eng' => 'Akira',
            'jpn' => 'akira',
        ]);
});

it('imports the source language once when a translation key resolves to the same ISO code', function () {
    Language::withoutEvents(fn () => Language::create([
        'id' => 'eng',
        'part2b' => 'eng',
        'part2t' => 'eng',
        'part1' => 'en',
        'scope' => 'I',
        'type' => 'L',
        'ref_name' => 'English',
        'flag_code' => 'gb',
    ]));
    $game = Game::factory()->create(['source_language_id' => 'eng']);
    $version = GameVersion::factory()->for($game)->create();
    LanguageMapping::updateOrCreate(
        ['game_id' => null, 'game_language_key' => 'duplicateSource'],
        ['iso_code' => 'eng']
    );

    app(GameStatsService::class)->saveVersionStats($version, new ArrayStatsPayload([
        'languages' => [
            'default' => [
                'blocks' => 1,
                'words' => 2,
                'characters' => [
                    'speaker' => ['display_name' => 'Source Speaker', 'blocks' => 1, 'words' => 2],
                ],
            ],
            'duplicateSource' => [
                'blocks' => 1,
                'words' => 2,
                'characters' => [
                    'speaker' => ['display_name' => 'Duplicate Speaker', 'blocks' => 1, 'words' => 2],
                ],
            ],
        ],
        'dialogue_lines' => [
            'default' => [
                ['character' => 'speaker', 'text' => 'source words', 'file' => 'script.rpy', 'line' => 1],
            ],
            'duplicateSource' => [
                ['character' => 'speaker', 'text' => 'duplicate words', 'file' => 'tl/duplicate/script.rpy', 'line' => 1],
            ],
        ],
    ]), 'eng', $game);

    expect(DialogueLine::forVersion($version->id)->count())->toBe(1)
        ->and(DialogueLine::forVersion($version->id)->value('file_path'))->toBe('script.rpy')
        ->and($version->languageStats()->where('iso_code', 'eng')->value('blocks'))->toBe(1)
        ->and($version->languageStats()->where('iso_code', 'eng')->value('words'))->toBe(2)
        ->and($version->characterStats()->where('iso_code', 'eng')->value('blocks'))->toBe(1)
        ->and($version->characterStats()->where('iso_code', 'eng')->value('words'))->toBe(2);
});

it('detects archive formats from file signatures and extracts zip archives', function () {
    $service = app(RenpyStatsLocalExtractor::class);
    $workDir = storage_path('framework/testing/game-stats-' . uniqid());
    File::makeDirectory($workDir, 0755, true);

    try {
        $zipPath = "{$workDir}/game.bin";
        $zip = new ZipArchive;
        expect($zip->open($zipPath, ZipArchive::CREATE))->toBeTrue();
        $zip->addFromString('game/script.rpy', 'label start:');
        $zip->close();

        $extractPath = "{$workDir}/extract";
        File::makeDirectory($extractPath, 0755, true);

        expect($service->detectArchiveFormat($zipPath))->toBe('zip');

        $service->extractArchive($zipPath, $extractPath);

        expect(File::exists("{$extractPath}/game/script.rpy"))->toBeTrue()
            ->and($service->findGameDirectory($extractPath))->toBe($extractPath);

        $unknownPath = "{$workDir}/unknown.dat";
        file_put_contents($unknownPath, 'not-an-archive');
        expect($service->detectArchiveFormat($unknownPath))->toBe('dat');
    } finally {
        File::deleteDirectory($workDir);
    }
});

it('extracts game stats from a zipped RenPy game through the public sandbox workflow', function () {
    $workDir = storage_path('framework/testing/game-stats-public-' . uniqid());
    File::makeDirectory($workDir, 0755, true);

    try {
        $archivePath = "{$workDir}/native-game.zip";
        $markerPath = "{$workDir}/native-executed";
        $zip = new ZipArchive;
        expect($zip->open($archivePath, ZipArchive::CREATE))->toBeTrue();
        $zip->addFromString('RenpyGame/game/script.rpy', 'label start: return');
        $zip->addFromString('RenpyGame/runner.sh', "#!/bin/sh\ntouch " . escapeshellarg($markerPath) . "\n");
        $zip->close();

        $sandboxClient = Mockery::mock(RenpyStatsSandboxClient::class);
        $sandboxClient->shouldReceive('extract')
            ->once()
            ->with($archivePath)
            ->andReturn(new ArrayStatsPayload([
                'languages' => [
                    'eng' => [
                        'blocks' => 7,
                        'words' => 21,
                    ],
                ],
            ]));

        $service = new GameStatsService(sandboxClient: $sandboxClient);

        expect($service->extractGameStats($archivePath)?->languages())->toBe([
            'eng' => ['blocks' => 7, 'words' => 21],
        ])->and(File::exists($markerPath))->toBeFalse();
    } finally {
        File::deleteDirectory($workDir);
    }
});

it('returns null from local trusted archive extraction when no game directory or sdk is available', function () {
    config(['services.renpy.analysis_mode' => 'local_trusted']);

    $service = app(GameStatsService::class);
    $workDir = storage_path('framework/testing/game-stats-public-null-' . uniqid());
    File::makeDirectory($workDir, 0755, true);

    try {
        $emptyArchive = "{$workDir}/empty.zip";
        $zip = new ZipArchive;
        expect($zip->open($emptyArchive, ZipArchive::CREATE))->toBeTrue();
        $zip->addFromString('readme.txt', 'no game here');
        $zip->close();

        expect($service->extractGameStats($emptyArchive))->toBeNull();

        $renpyArchive = "{$workDir}/renpy.zip";
        $zip = new ZipArchive;
        expect($zip->open($renpyArchive, ZipArchive::CREATE))->toBeTrue();
        $zip->addFromString('game/script.rpy', 'label start: return');
        $zip->close();

        config(['services.renpy.sdk_path' => null]);

        expect($service->extractGameStats($renpyArchive))->toBeNull();
    } finally {
        File::deleteDirectory($workDir);
    }
});

it('local trusted archive extraction ignores game-provided launchers and uses the sdk only', function () {
    config(['services.renpy.analysis_mode' => 'local_trusted']);

    $service = app(GameStatsService::class);
    $workDir = storage_path('framework/testing/game-stats-local-sdk-' . uniqid());
    $sdkDir = storage_path('framework/testing/renpy-sdk-' . uniqid());
    File::makeDirectory($workDir, 0755, true);
    File::makeDirectory($sdkDir, 0755, true);

    try {
        $archivePath = "{$workDir}/game.zip";
        $markerPath = "{$workDir}/launcher-executed";
        $zip = new ZipArchive;
        expect($zip->open($archivePath, ZipArchive::CREATE))->toBeTrue();
        $zip->addFromString('RenpyGame/game/script.rpy', 'label start: return');
        $zip->addFromString('RenpyGame/runner.sh', "#!/bin/sh\ntouch " . escapeshellarg($markerPath) . "\n");
        $zip->close();

        $renpy = "{$sdkDir}/renpy.sh";
        file_put_contents($renpy, "#!/bin/sh\ncat > stats.ndjson <<'NDJSON'\n{\"type\":\"meta\",\"schema\":\"fvn.renpy_stats.v1\"}\n{\"type\":\"languages\",\"key\":\"eng\",\"entry\":{\"blocks\":1,\"words\":2}}\nNDJSON\n");
        chmod($renpy, 0755);
        config(['services.renpy.sdk_path' => $sdkDir]);

        expect($service->extractGameStats($archivePath)?->languages())->toBe([
            'eng' => ['blocks' => 1, 'words' => 2, 'characters' => []],
        ])->and(File::exists($markerPath))->toBeFalse();
    } finally {
        File::deleteDirectory($workDir);
        File::deleteDirectory($sdkDir);
    }
});

it('extracts game stats with a configured sdk and reports invalid sdk output', function () {
    $service = app(RenpyStatsLocalExtractor::class);
    $workDir = storage_path('framework/testing/game-stats-sdk-' . uniqid());
    $sdkDir = storage_path('framework/testing/renpy-sdk-' . uniqid());
    File::makeDirectory("{$workDir}/game", 0755, true);
    File::makeDirectory($sdkDir, 0755, true);

    try {
        $renpy = "{$sdkDir}/renpy.sh";
        file_put_contents($renpy, "#!/bin/sh\ncat > stats.ndjson <<'NDJSON'\n{\"type\":\"meta\",\"schema\":\"fvn.renpy_stats.v1\"}\n{\"type\":\"languages\",\"key\":\"eng\",\"entry\":{\"blocks\":3,\"words\":4}}\nNDJSON\n");
        chmod($renpy, 0755);

        expect($service->extractStatsWithSdk($workDir, $sdkDir)?->languages())->toBe([
            'eng' => [
                'blocks' => 3,
                'words' => 4,
                'characters' => [],
            ],
        ]);

        File::delete("{$workDir}/stats.ndjson");
        file_put_contents($renpy, "#!/bin/sh\ncat > stats.ndjson <<'NDJSON'\n{\"type\":\"meta\",\"schema\":\"fvn.renpy_stats.v1\"}\nNDJSON\n");

        $service->extractStatsWithSdk($workDir, $sdkDir);
    } finally {
        File::deleteDirectory($workDir);
        File::deleteDirectory($sdkDir);
    }
})->throws(RuntimeException::class, 'Invalid stats file format');

it('preserves every previous stats section when a replacement payload fails midway', function () {
    $game = Game::factory()->create();
    $version = GameVersion::factory()->for($game)->create();
    $language = Language::withoutEvents(fn () => Language::firstOrCreate(['id' => 'eng'], [
        'part2b' => 'eng', 'part2t' => 'eng', 'part1' => 'en', 'scope' => 'I', 'type' => 'L', 'ref_name' => 'English', 'flag_code' => 'gb',
    ]));
    $version->languageStats()->create(['iso_code' => $language->id, 'words' => 123, 'blocks' => 10]);
    $version->supportedLanguages()->create(['iso_code' => 'eng', 'is_available' => false]);
    $version->forceFill(['route_graph_data' => ['previous' => true]])->saveQuietly();
    $payload = new class(['languages' => ['default' => ['words' => 456, 'blocks' => 20]]]) extends ArrayStatsPayload
    {
        public function section(string $name): iterable
        {
            throw new RuntimeException('Truncated replacement payload');
        }
    };

    expect(fn () => app(GameStatsService::class)->saveVersionStats($version, $payload, 'eng', $game))
        ->toThrow(RuntimeException::class, 'Truncated replacement payload');

    $version->recordStatsFailure('Truncated replacement payload');
    expect($version->languageStats()->sole()->words)->toBe(123)
        ->and($version->supportedLanguages()->sole()->is_available)->toBeFalse()
        ->and($version->refresh()->route_graph_data)->toBe(['previous' => true])
        ->and($version->stats_completed_at)->toBeNull();
});

it('invalidates dialogue summaries and both comparison caches after replacing or clearing stats', function () {
    Language::withoutEvents(fn () => Language::firstOrCreate(['id' => 'eng'], [
        'part2b' => 'eng', 'part2t' => 'eng', 'part1' => 'en', 'scope' => 'I', 'type' => 'L', 'ref_name' => 'English', 'flag_code' => 'gb',
    ]));
    $game = Game::factory()->create(['source_language_id' => 'eng', 'is_stats_extraction_disabled' => false]);
    $from = GameVersion::factory()->for($game)->create(['published_at' => now()->subDay()]);
    $to = GameVersion::factory()->for($game)->create(['published_at' => now()]);
    $stats = app(GameStatsService::class);
    $payload = fn (int $words) => ['languages' => ['default' => [
        'words' => $words, 'blocks' => 1, 'characters' => ['hero' => ['display_name' => 'Hero', 'words' => $words, 'blocks' => 1]],
    ]]];
    $stats->saveVersionStats($from, $payload(100), 'eng', $game);
    $stats->saveVersionStats($to, $payload(200), 'eng', $game);
    $url = route('api.games.compare-versions', ['game' => $game->id, 'fromVersionId' => $from->id, 'toVersionId' => $to->id]);
    $dialogue = app(DialogueSearchService::class);
    $this->getJson($url)->assertOk()->assertJsonPath('languageTotals.to.eng', 200);
    expect($dialogue->getVersionStatistics($to)['total_words'])->toBe(200);

    $stats->saveVersionStats($to, $payload(300), 'eng', $game);
    $this->getJson($url)->assertOk()->assertJsonPath('languageTotals.to.eng', 300);
    expect($dialogue->getVersionStatistics($to)['total_words'])->toBe(300);

    $to->forceFill(['route_graph_data' => ['old' => true], 'route_graph_unreachable_data' => ['old_private' => true]])->saveQuietly();
    $game->update(['is_stats_extraction_disabled' => true]);
    expect($to->refresh()->route_graph_data)->toBeNull()
        ->and($to->route_graph_unreachable_data)->toBeNull()
        ->and($dialogue->getVersionStatistics($to)['total_words'])->toBe(0);
    $this->getJson($url)->assertOk()->assertJsonPath('languages', []);
});

it('clears stale word frequencies for the version when saving replacement stats', function () {
    Language::withoutEvents(fn () => Language::firstOrCreate(['id' => 'eng'], [
        'part2b' => 'eng', 'part2t' => 'eng', 'part1' => 'en', 'scope' => 'I', 'type' => 'L', 'ref_name' => 'English', 'flag_code' => 'gb',
    ]));
    Language::withoutEvents(fn () => Language::firstOrCreate(['id' => 'spa'], [
        'part2b' => 'spa', 'part2t' => 'spa', 'part1' => 'es', 'scope' => 'I', 'type' => 'L', 'ref_name' => 'Spanish', 'flag_code' => 'es',
    ]));
    $game = Game::factory()->create(['source_language_id' => 'spa']);
    $version = GameVersion::factory()->for($game)->create();

    DB::table('version_word_frequencies')->insert([
        'game_version_id' => $version->id,
        'iso_code' => 'eng',
        'word_data' => json_encode([['text' => 'hello', 'value' => 10]]),
        'calculated_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    app(GameStatsService::class)->saveVersionStats($version, [
        'languages' => [
            'default' => [
                'words' => 25,
                'blocks' => 3,
            ],
        ],
    ], 'spa', $game);

    expect(DB::table('version_word_frequencies')->where('game_version_id', $version->id)->exists())->toBeFalse()
        ->and($version->supportedLanguages()->pluck('iso_code')->all())->toBe(['spa']);
});
