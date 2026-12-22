<?php

declare(strict_types=1);

use App\Models\DialogueLine;
use App\Models\Game;
use App\Models\GameDialogueText;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Meilisearch\Client as MeilisearchClient;
use Meilisearch\Contracts\DocumentsQuery;
use Meilisearch\Contracts\DocumentsResults;
use Meilisearch\Endpoints\Indexes;
use Meilisearch\Exceptions\ApiException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

it('indexes only the current dialogue version and keeps first seen metadata', function () {
    Queue::fake();

    $game = Game::factory()->create();
    $now = now();

    $oldVersionId = DB::table('game_versions')->insertGetId([
        'game_id' => $game->id,
        'version' => '0.1',
        'published_at' => '2024-01-01 00:00:00',
        'is_latest' => false,
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $latestVersionId = DB::table('game_versions')->insertGetId([
        'game_id' => $game->id,
        'version' => '1.0',
        'published_at' => '2024-02-01 00:00:00',
        'is_latest' => true,
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $characterId = DB::table('characters')->insertGetId([
        'game_id' => $game->id,
        'character_id' => 'alice',
        'display_names' => json_encode(['eng' => 'Alice']),
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $sharedTextId = DB::table('unique_dialogue_texts')->insertGetId([
        'text_hash' => md5('This line survived.'),
        'text_content' => 'This line survived.',
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $oldOnlyTextId = DB::table('unique_dialogue_texts')->insertGetId([
        'text_hash' => md5('This old line was removed.'),
        'text_content' => 'This old line was removed.',
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $newTextId = DB::table('unique_dialogue_texts')->insertGetId([
        'text_hash' => md5('This line is new.'),
        'text_content' => 'This line is new.',
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    DialogueLine::upsertVersionBatch($game->id, $oldVersionId, [
        [
            'character_id' => $characterId,
            'iso_code' => 'eng',
            'file_path' => 'script.rpy',
            'line_number' => 10,
            'text_id' => $sharedTextId,
            'context' => null,
            'occurrence' => 1,
        ],
        [
            'character_id' => $characterId,
            'iso_code' => 'eng',
            'file_path' => 'script.rpy',
            'line_number' => 11,
            'text_id' => $oldOnlyTextId,
            'context' => null,
            'occurrence' => 1,
        ],
    ]);
    DialogueLine::upsertVersionBatch($game->id, $latestVersionId, [
        [
            'character_id' => $characterId,
            'iso_code' => 'eng',
            'file_path' => 'script.rpy',
            'line_number' => 20,
            'text_id' => $sharedTextId,
            'context' => null,
            'occurrence' => 1,
        ],
        [
            'character_id' => $characterId,
            'iso_code' => 'eng',
            'file_path' => 'script.rpy',
            'line_number' => 21,
            'text_id' => $newTextId,
            'context' => null,
            'occurrence' => 1,
        ],
    ]);

    $documents = GameDialogueText::getForGame($game->id)
        ->mapWithKeys(fn (GameDialogueText $text) => [$text->text_content => $text->toSearchableArray()]);

    expect($documents->keys()->all())->toEqualCanonicalizing([
        'This line survived.',
        'This line is new.',
    ]);

    expect($documents['This line survived.'])->toBe([
        'id' => $sharedTextId . '_' . $game->id . '_eng',
        'text_id' => $sharedTextId,
        'game_id' => $game->id,
        'text_content' => ['eng' => 'This line survived.'],
        'language' => 'eng',
        'version_ids' => [$latestVersionId],
        'character_ids' => [$characterId],
        'first_seen_version_id' => $oldVersionId,
    ])
        ->and($documents['This line is new.']['first_seen_version_id'])->toBe($latestVersionId)
        ->and($documents)->not->toHaveKey('This old line was removed.');
});

it('excludes hidden games, private-use languages, unavailable languages, and untranslated fallbacks', function () {
    Queue::fake();

    foreach ([
        ['id' => 'eng', 'ref_name' => 'English', 'part1' => 'en', 'flag_code' => 'gb'],
        ['id' => 'ita', 'ref_name' => 'Italian', 'part1' => 'it', 'flag_code' => 'it'],
        ['id' => 'fra', 'ref_name' => 'French', 'part1' => 'fr', 'flag_code' => 'fr'],
        ['id' => 'qbf', 'ref_name' => 'Placeholder', 'part1' => null, 'flag_code' => 'xx'],
    ] as $lang) {
        DB::table('iso_639_3_languages')->insertOrIgnore([
            ...$lang,
            'scope' => 'I',
            'type' => 'L',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    $visibleGame = Game::factory()->create(['is_visible' => true, 'source_language_id' => 'eng']);
    $hiddenGame = Game::factory()->create(['is_visible' => false]);
    $now = now();

    $visibleVersionId = DB::table('game_versions')->insertGetId([
        'game_id' => $visibleGame->id,
        'version' => '1.0',
        'published_at' => '2024-02-01 00:00:00',
        'is_latest' => true,
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $hiddenVersionId = DB::table('game_versions')->insertGetId([
        'game_id' => $hiddenGame->id,
        'version' => '1.0',
        'published_at' => '2024-02-01 00:00:00',
        'is_latest' => true,
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    DB::table('version_supported_languages')->insert([
        ['game_version_id' => $visibleVersionId, 'iso_code' => 'eng', 'is_available' => true, 'created_at' => $now, 'updated_at' => $now],
        ['game_version_id' => $visibleVersionId, 'iso_code' => 'ita', 'is_available' => true, 'created_at' => $now, 'updated_at' => $now],
        ['game_version_id' => $visibleVersionId, 'iso_code' => 'fra', 'is_available' => false, 'created_at' => $now, 'updated_at' => $now],
    ]);

    $englishTextId = DB::table('unique_dialogue_texts')->insertGetId([
        'text_hash' => md5('Where are we?'),
        'text_content' => 'Where are we?',
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $translatedItalianTextId = DB::table('unique_dialogue_texts')->insertGetId([
        'text_hash' => md5('Dove siamo?'),
        'text_content' => 'Dove siamo?',
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $unavailableFrenchTextId = DB::table('unique_dialogue_texts')->insertGetId([
        'text_hash' => md5('Ou sommes-nous?'),
        'text_content' => 'Ou sommes-nous?',
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $privateUseTextId = DB::table('unique_dialogue_texts')->insertGetId([
        'text_hash' => md5('Debug line'),
        'text_content' => 'Debug line',
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $hiddenTextId = DB::table('unique_dialogue_texts')->insertGetId([
        'text_hash' => md5('Hidden game line'),
        'text_content' => 'Hidden game line',
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    DialogueLine::upsertVersionBatch($visibleGame->id, $visibleVersionId, [
        ['character_id' => null, 'iso_code' => 'eng', 'file_path' => 's.rpy', 'line_number' => 1, 'text_id' => $englishTextId, 'context' => null, 'occurrence' => 1],
        // Untranslated English fallback under Italian: must be deduplicated out
        ['character_id' => null, 'iso_code' => 'ita', 'file_path' => 's.rpy', 'line_number' => 2, 'text_id' => $englishTextId, 'context' => null, 'occurrence' => 1],
        // Real Italian translation: must be kept
        ['character_id' => null, 'iso_code' => 'ita', 'file_path' => 's.rpy', 'line_number' => 3, 'text_id' => $translatedItalianTextId, 'context' => null, 'occurrence' => 1],
        // Unavailable language (is_available=false): must be excluded
        ['character_id' => null, 'iso_code' => 'fra', 'file_path' => 's.rpy', 'line_number' => 4, 'text_id' => $unavailableFrenchTextId, 'context' => null, 'occurrence' => 1],
        // Private-use q* code: must be excluded
        ['character_id' => null, 'iso_code' => 'qbf', 'file_path' => 's.rpy', 'line_number' => 5, 'text_id' => $privateUseTextId, 'context' => null, 'occurrence' => 1],
    ]);

    DialogueLine::upsertVersionBatch($hiddenGame->id, $hiddenVersionId, [
        ['character_id' => null, 'iso_code' => 'eng', 'file_path' => 's.rpy', 'line_number' => 1, 'text_id' => $hiddenTextId, 'context' => null, 'occurrence' => 1],
    ]);

    $visibleDocs = GameDialogueText::getForGame($visibleGame->id);
    expect($visibleDocs->pluck('id')->all())->toEqualCanonicalizing([
        "{$englishTextId}_{$visibleGame->id}_eng",
        "{$translatedItalianTextId}_{$visibleGame->id}_ita",
    ]);

    expect(GameDialogueText::getForGame($hiddenGame->id))->toBeEmpty()
        ->and(GameDialogueText::indexableGameIds()->all())->toBe([$visibleGame->id])
        ->and(GameDialogueText::getAllGameDialogueTexts()->pluck('id')->all())->toEqualCanonicalizing([
            "{$englishTextId}_{$visibleGame->id}_eng",
            "{$translatedItalianTextId}_{$visibleGame->id}_ita",
        ]);
});

it('syncs a newly indexed game without sending any deletion task to Meilisearch', function () {
    Queue::fake();

    $game = Game::factory()->create();
    $now = now();

    $versionId = DB::table('game_versions')->insertGetId([
        'game_id' => $game->id,
        'version' => '1.0',
        'published_at' => '2024-02-01 00:00:00',
        'is_latest' => true,
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $textId = DB::table('unique_dialogue_texts')->insertGetId([
        'text_hash' => md5('Brand new line.'),
        'text_content' => 'Brand new line.',
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    DialogueLine::upsertVersionBatch($game->id, $versionId, [[
        'character_id' => null,
        'iso_code' => 'eng',
        'file_path' => 'script.rpy',
        'line_number' => 1,
        'text_id' => $textId,
        'context' => null,
        'occurrence' => 1,
    ]]);

    $index = Mockery::mock(Indexes::class);
    $index->shouldReceive('getDocuments')
        ->once()
        ->with(Mockery::on(function (DocumentsQuery $query) use ($game): bool {
            return $query->toArray() === [
                'offset' => 0,
                'limit' => 1000,
                'fields' => ['id'],
                'filter' => ['game_id = ' . $game->id],
            ];
        }))
        ->andReturn(new DocumentsResults([
            'results' => [],
            'offset' => 0,
            'limit' => 1000,
            'total' => 0,
        ]));
    $index->shouldNotReceive('deleteDocuments');

    $client = Mockery::mock(MeilisearchClient::class);
    $client->shouldReceive('index')->once()->with('game_dialogue_texts')->andReturn($index);
    app()->instance(MeilisearchClient::class, $client);

    $indexed = GameDialogueText::syncSearchDocumentsForGame($game->id);

    expect($indexed)->toBe(1);
});

it('deletes only stale dialogue document IDs by primary key instead of delete-by-filter', function () {
    Queue::fake();

    $game = Game::factory()->create();
    $now = now();

    $oldVersionId = DB::table('game_versions')->insertGetId([
        'game_id' => $game->id,
        'version' => '0.1',
        'published_at' => '2024-01-01 00:00:00',
        'is_latest' => false,
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $latestVersionId = DB::table('game_versions')->insertGetId([
        'game_id' => $game->id,
        'version' => '1.0',
        'published_at' => '2024-02-01 00:00:00',
        'is_latest' => true,
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $sharedTextId = DB::table('unique_dialogue_texts')->insertGetId([
        'text_hash' => md5('Surviving line.'),
        'text_content' => 'Surviving line.',
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $removedTextId = DB::table('unique_dialogue_texts')->insertGetId([
        'text_hash' => md5('Removed line.'),
        'text_content' => 'Removed line.',
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    DialogueLine::upsertVersionBatch($game->id, $oldVersionId, [
        [
            'character_id' => null,
            'iso_code' => 'eng',
            'file_path' => 'script.rpy',
            'line_number' => 1,
            'text_id' => $sharedTextId,
            'context' => null,
            'occurrence' => 1,
        ],
        [
            'character_id' => null,
            'iso_code' => 'eng',
            'file_path' => 'script.rpy',
            'line_number' => 2,
            'text_id' => $removedTextId,
            'context' => null,
            'occurrence' => 1,
        ],
    ]);
    DialogueLine::upsertVersionBatch($game->id, $latestVersionId, [[
        'character_id' => null,
        'iso_code' => 'eng',
        'file_path' => 'script.rpy',
        'line_number' => 1,
        'text_id' => $sharedTextId,
        'context' => null,
        'occurrence' => 1,
    ]]);

    $survivingDocId = $sharedTextId . '_' . $game->id . '_eng';
    $removedDocId = $removedTextId . '_' . $game->id . '_eng';
    $orphanMeiliDocId = '999999_' . $game->id . '_eng';

    $deletedPayloads = [];
    $index = Mockery::mock(Indexes::class);
    $index->shouldReceive('getDocuments')
        ->once()
        ->andReturn(new DocumentsResults([
            'results' => [
                ['id' => $survivingDocId],
                ['id' => $removedDocId],
                ['id' => $orphanMeiliDocId],
            ],
            'offset' => 0,
            'limit' => 1000,
            'total' => 3,
        ]));
    $index->shouldReceive('deleteDocuments')
        ->once()
        ->with(Mockery::on(function (array $payload) use (&$deletedPayloads): bool {
            $deletedPayloads[] = $payload;

            return ! array_key_exists('filter', $payload);
        }))
        ->andReturn(['taskUid' => 1]);

    $client = Mockery::mock(MeilisearchClient::class);
    $client->shouldReceive('index')->twice()->with('game_dialogue_texts')->andReturn($index);
    app()->instance(MeilisearchClient::class, $client);

    $indexed = GameDialogueText::syncSearchDocumentsForGame($game->id);

    expect($indexed)->toBe(1)
        ->and($deletedPayloads)->toHaveCount(1)
        ->and($deletedPayloads[0])->toEqualCanonicalizing([$orphanMeiliDocId, $removedDocId]);
});

it('paginates existing document IDs and handles a missing index safely', function () {
    $index = Mockery::mock(Indexes::class);
    $index->shouldReceive('getDocuments')
        ->once()
        ->with(Mockery::on(fn (DocumentsQuery $query): bool => $query->toArray()['offset'] === 0 && $query->toArray()['limit'] === 2))
        ->andReturn(new DocumentsResults([
            'results' => [['id' => '1_42_eng'], ['id' => '2_42_eng']],
            'offset' => 0,
            'limit' => 2,
            'total' => 3,
        ]));
    $index->shouldReceive('getDocuments')
        ->once()
        ->with(Mockery::on(fn (DocumentsQuery $query): bool => $query->toArray()['offset'] === 2 && $query->toArray()['limit'] === 2))
        ->andReturn(new DocumentsResults([
            'results' => [['id' => '3_42_eng']],
            'offset' => 2,
            'limit' => 2,
            'total' => 3,
        ]));

    $client = Mockery::mock(MeilisearchClient::class);
    $client->shouldReceive('index')->once()->with('game_dialogue_texts')->andReturn($index);
    app()->instance(MeilisearchClient::class, $client);

    expect(GameDialogueText::existingSearchDocumentIdsForGame(42, 2))
        ->toBe(['1_42_eng', '2_42_eng', '3_42_eng']);

    $stream = Mockery::mock(StreamInterface::class);
    $stream->shouldReceive('__toString')->andReturn(json_encode([
        'message' => 'Index `game_dialogue_texts` not found.',
        'code' => 'index_not_found',
        'type' => 'invalid_request',
        'link' => 'https://docs.meilisearch.com/errors#index_not_found',
    ]));
    $response = Mockery::mock(ResponseInterface::class);
    $response->shouldReceive('getStatusCode')->andReturn(404);
    $response->shouldReceive('getBody')->andReturn($stream);

    $missingIndex = Mockery::mock(Indexes::class);
    $missingIndex->shouldReceive('getDocuments')
        ->once()
        ->andThrow(new ApiException($response, [
            'message' => 'Index `game_dialogue_texts` not found.',
            'code' => 'index_not_found',
            'type' => 'invalid_request',
            'link' => 'https://docs.meilisearch.com/errors#index_not_found',
        ]));
    $missingIndex->shouldNotReceive('deleteDocuments');

    $missingClient = Mockery::mock(MeilisearchClient::class);
    $missingClient->shouldReceive('index')->once()->with('game_dialogue_texts')->andReturn($missingIndex);
    app()->instance(MeilisearchClient::class, $missingClient);

    GameDialogueText::deleteSearchDocumentsForGame(42);
});
