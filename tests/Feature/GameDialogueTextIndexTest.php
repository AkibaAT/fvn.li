<?php

declare(strict_types=1);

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

    DB::table('version_dialogue_lines')->insert([
        [
            'game_version_id' => $oldVersionId,
            'character_id' => $characterId,
            'iso_code' => 'eng',
            'file_path' => 'script.rpy',
            'line_number' => 10,
            'text_id' => $sharedTextId,
            'created_at' => $now,
            'updated_at' => $now,
        ],
        [
            'game_version_id' => $oldVersionId,
            'character_id' => $characterId,
            'iso_code' => 'eng',
            'file_path' => 'script.rpy',
            'line_number' => 11,
            'text_id' => $oldOnlyTextId,
            'created_at' => $now,
            'updated_at' => $now,
        ],
        [
            'game_version_id' => $latestVersionId,
            'character_id' => $characterId,
            'iso_code' => 'eng',
            'file_path' => 'script.rpy',
            'line_number' => 20,
            'text_id' => $sharedTextId,
            'created_at' => $now,
            'updated_at' => $now,
        ],
        [
            'game_version_id' => $latestVersionId,
            'character_id' => $characterId,
            'iso_code' => 'eng',
            'file_path' => 'script.rpy',
            'line_number' => 21,
            'text_id' => $newTextId,
            'created_at' => $now,
            'updated_at' => $now,
        ],
    ]);

    $documents = GameDialogueText::getForGame($game->id)
        ->mapWithKeys(fn (GameDialogueText $text) => [$text->text_content => $text->toSearchableArray()]);

    expect($documents->keys()->all())->toEqualCanonicalizing([
        'This line survived.',
        'This line is new.',
    ]);

    expect($documents['This line survived.']['version_ids'])->toBe([$latestVersionId])
        ->and($documents['This line survived.']['first_seen_version_id'])->toBe($oldVersionId)
        ->and($documents['This line survived.']['first_seen_version'])->toBe('0.1')
        ->and($documents['This line is new.']['first_seen_version_id'])->toBe($latestVersionId)
        ->and($documents)->not->toHaveKey('This old line was removed.');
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

    DB::table('version_dialogue_lines')->insert([
        'game_version_id' => $versionId,
        'character_id' => null,
        'iso_code' => 'eng',
        'file_path' => 'script.rpy',
        'line_number' => 1,
        'text_id' => $textId,
        'created_at' => $now,
        'updated_at' => $now,
    ]);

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

    DB::table('version_dialogue_lines')->insert([
        [
            'game_version_id' => $oldVersionId,
            'character_id' => null,
            'iso_code' => 'eng',
            'file_path' => 'script.rpy',
            'line_number' => 1,
            'text_id' => $sharedTextId,
            'created_at' => $now,
            'updated_at' => $now,
        ],
        [
            'game_version_id' => $oldVersionId,
            'character_id' => null,
            'iso_code' => 'eng',
            'file_path' => 'script.rpy',
            'line_number' => 2,
            'text_id' => $removedTextId,
            'created_at' => $now,
            'updated_at' => $now,
        ],
        [
            'game_version_id' => $latestVersionId,
            'character_id' => null,
            'iso_code' => 'eng',
            'file_path' => 'script.rpy',
            'line_number' => 1,
            'text_id' => $sharedTextId,
            'created_at' => $now,
            'updated_at' => $now,
        ],
    ]);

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
                ['id' => $orphanMeiliDocId],
            ],
            'offset' => 0,
            'limit' => 1000,
            'total' => 2,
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
