<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Meilisearch\Client;
use Meilisearch\Contracts\DeleteTasksQuery;

it('prunes old tasks and compacts only fragmented indexes above minimum size', function () {
    config([
        'scout.driver' => 'meilisearch',
        'scout.meilisearch.host' => 'http://meilisearch.test:7700',
        'scout.meilisearch.key' => 'test-key',
    ]);

    $client = Mockery::mock(Client::class);
    $client->shouldReceive('deleteTasks')
        ->once()
        ->with(Mockery::on(function (DeleteTasksQuery $query): bool {
            $params = $query->toArray();

            return ($params['statuses'] ?? null) === 'succeeded,failed,canceled'
                && isset($params['beforeFinishedAt']);
        }))
        ->andReturn(['taskUid' => 101]);

    $client->shouldReceive('stats')
        ->once()
        ->andReturn([
            'indexes' => [
                // 40% unused & > 100 MiB => compact
                'game_dialogue_texts' => [
                    'indexSize' => 500 * 1024 * 1024,
                    'usedIndexSize' => 300 * 1024 * 1024,
                ],
                // 50% unused but < 100 MiB => skip
                'games' => [
                    'indexSize' => 20 * 1024 * 1024,
                    'usedIndexSize' => 10 * 1024 * 1024,
                ],
                // 10% unused => below 30% threshold => skip
                'tags' => [
                    'indexSize' => 200 * 1024 * 1024,
                    'usedIndexSize' => 180 * 1024 * 1024,
                ],
            ],
        ]);

    app()->instance(Client::class, $client);

    Http::fake([
        'http://meilisearch.test:7700/indexes/game_dialogue_texts/compact' => Http::response(['taskUid' => 102], 202),
    ]);

    $this->artisan('meilisearch:maintain', ['--days' => 7, '--fragmentation-threshold' => 0.30])
        ->expectsOutputToContain('task #101')
        ->expectsOutputToContain('Enqueued compaction for index [game_dialogue_texts]')
        ->expectsOutputToContain('task #102')
        ->assertSuccessful();

    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => $request->url() === 'http://meilisearch.test:7700/indexes/game_dialogue_texts/compact'
        && $request->hasHeader('Authorization', 'Bearer test-key'));
});

it('supports dry run without mutating meilisearch', function () {
    config([
        'scout.driver' => 'meilisearch',
        'scout.meilisearch.host' => 'http://meilisearch.test:7700',
        'scout.meilisearch.key' => 'test-key',
    ]);

    $client = Mockery::mock(Client::class);
    $client->shouldNotReceive('deleteTasks');
    $client->shouldReceive('stats')
        ->once()
        ->andReturn([
            'indexes' => [
                'game_dialogue_texts' => [
                    'indexSize' => 500 * 1024 * 1024,
                    'usedIndexSize' => 300 * 1024 * 1024,
                ],
            ],
        ]);
    app()->instance(Client::class, $client);

    Http::fake();

    $this->artisan('meilisearch:maintain', ['--dry-run' => true])
        ->expectsOutputToContain('Dry run: would delete finished Meilisearch tasks')
        ->expectsOutputToContain('Dry run: would compact index [game_dialogue_texts]')
        ->assertSuccessful();

    Http::assertNothingSent();
});
