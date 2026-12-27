<?php

declare(strict_types=1);

use App\Models\Game;
use App\Models\GameVersion;
use App\Services\DenKitStashPersistenceService;
use App\Services\GameArchiveService;
use App\Services\GameStatsService;
use App\Services\ItchAuthService;
use App\Services\ItchDownloadUrlResolver;
use App\Services\ItchHttpClientFactory;
use App\Services\ItchHttpClientService;
use App\Support\Stats\ArrayStatsPayload;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

beforeEach(function () {
    // Mock the GameStatsService to avoid actual archive processing
    $statsService = $this->createMock(GameStatsService::class);
    $this->archiveService = new GameArchiveService($statsService);

    Storage::fake('local');
});

/**
 * Create a test file for a game version
 */
function createTestFile(int $gameId, int $versionId, string $filename): void
{
    $path = "games/{$gameId}/{$versionId}";
    Storage::makeDirectory($path);
    Storage::put("{$path}/{$filename}", 'Test file content');
}

/**
 * Check if a file exists for a game version
 */
function checkFileExists(int $gameId, int $versionId, string $filename): void
{
    $path = "games/{$gameId}/{$versionId}/{$filename}";
    expect(Storage::exists($path))->toBeTrue("File {$path} does not exist");
}

/**
 * Check if a file does not exist for a game version
 */
function checkFileNotExists(int $gameId, int $versionId, string $filename): void
{
    $path = "games/{$gameId}/{$versionId}/{$filename}";
    expect(Storage::exists($path))->toBeFalse("File {$path} exists but should not");
}

function invokeGameArchiveServiceMethod(GameArchiveService $service, string $method, array $arguments = []): mixed
{
    if (! method_exists($service, $method)) {
        return app(ItchDownloadUrlResolver::class)->{$method}(...$arguments);
    }

    $reflection = new ReflectionClass($service);
    $methodReflection = $reflection->getMethod($method);
    $methodReflection->setAccessible(true);

    return $methodReflection->invokeArgs($service, $arguments);
}

test('cleanup old version downloads', function () {
    $game = Game::factory()->create();

    $version1 = GameVersion::factory()->create([
        'game_id' => $game->id,
        'version' => '1.0',
        'published_at' => now()->subDays(30),
        'is_latest' => false,
    ]);

    $version2 = GameVersion::factory()->create([
        'game_id' => $game->id,
        'version' => '1.1',
        'published_at' => now()->subDays(15),
        'is_latest' => false,
    ]);

    $version3 = GameVersion::factory()->create([
        'game_id' => $game->id,
        'version' => '1.2',
        'published_at' => now(),
        'is_latest' => true,
    ]);

    createTestFile($game->id, $version1->id, 'game_v1.zip');
    createTestFile($game->id, $version2->id, 'game_v2.zip');
    createTestFile($game->id, $version3->id, 'game_v3.zip');

    // Verify all files exist
    checkFileExists($game->id, $version1->id, 'game_v1.zip');
    checkFileExists($game->id, $version2->id, 'game_v2.zip');
    checkFileExists($game->id, $version3->id, 'game_v3.zip');

    // Run the cleanup method
    $this->archiveService->cleanupOldVersionDownloads($game->id);

    // Verify only the latest version's file still exists
    checkFileNotExists($game->id, $version1->id, 'game_v1.zip');
    checkFileNotExists($game->id, $version2->id, 'game_v2.zip');
    checkFileExists($game->id, $version3->id, 'game_v3.zip');
});

test('cleanup all old version downloads', function () {
    $game1 = Game::factory()->create();
    $game2 = Game::factory()->create();

    $game1v1 = GameVersion::factory()->create([
        'game_id' => $game1->id,
        'version' => '1.0',
        'published_at' => now()->subDays(10),
        'is_latest' => false,
    ]);

    $game1v2 = GameVersion::factory()->create([
        'game_id' => $game1->id,
        'version' => '1.1',
        'published_at' => now(),
        'is_latest' => true,
    ]);

    $game2v1 = GameVersion::factory()->create([
        'game_id' => $game2->id,
        'version' => '1.0',
        'published_at' => now()->subDays(5),
        'is_latest' => false,
    ]);

    $game2v2 = GameVersion::factory()->create([
        'game_id' => $game2->id,
        'version' => '1.1',
        'published_at' => now(),
        'is_latest' => true,
    ]);

    createTestFile($game1->id, $game1v1->id, 'game1_v1.zip');
    createTestFile($game1->id, $game1v2->id, 'game1_v2.zip');
    createTestFile($game2->id, $game2v1->id, 'game2_v1.zip');
    createTestFile($game2->id, $game2v2->id, 'game2_v2.zip');

    // Run the cleanup method for all games
    $count = $this->archiveService->cleanupAllOldVersionDownloads();

    // Verify the count is correct
    expect($count)->toBe(2);

    // Verify only the latest version's file still exists for each game
    checkFileNotExists($game1->id, $game1v1->id, 'game1_v1.zip');
    checkFileExists($game1->id, $game1v2->id, 'game1_v2.zip');
    checkFileNotExists($game2->id, $game2v1->id, 'game2_v1.zip');
    checkFileExists($game2->id, $game2v2->id, 'game2_v2.zip');
});

test('download filename is resolved from content disposition header', function () {
    $method = new ReflectionMethod($this->archiveService, 'getDownloadFilename');

    $filename = $method->invoke(
        $this->archiveService,
        new Response(200, [
            'Content-Disposition' => 'attachment; filename="RivencliffSunbath-1.1.4-linux.tar.bz2"',
        ]),
        'rivencliff-sunbath-linux.zip'
    );

    expect($filename)->toBe('RivencliffSunbath-1.1.4-linux.tar.bz2');
});

test('download filename supports encoded content disposition filename', function () {
    $method = new ReflectionMethod($this->archiveService, 'getDownloadFilename');

    $filename = $method->invoke(
        $this->archiveService,
        new Response(200, [
            'Content-Disposition' => "attachment; filename*=UTF-8''RivencliffSunbath-1.1.4-linux.tar.bz2",
        ]),
        'rivencliff-sunbath-linux.zip'
    );

    expect($filename)->toBe('RivencliffSunbath-1.1.4-linux.tar.bz2');
});

test('download filename rejects traversal from content disposition and fallback names', function () {
    expect(fn () => invokeGameArchiveServiceMethod($this->archiveService, 'getDownloadFilename', [
        new Response(200, [
            'Content-Disposition' => 'attachment; filename="../../storage/logs/laravel.log"',
        ]),
        'safe.zip',
    ]))->toThrow(RuntimeException::class, 'path separators')
        ->and(fn () => invokeGameArchiveServiceMethod($this->archiveService, 'getDownloadFilename', [
            new Response(200),
            '../target.zip',
        ]))->toThrow(RuntimeException::class, 'path separators')
        ->and(fn () => invokeGameArchiveServiceMethod($this->archiveService, 'getDownloadFilename', [
            new Response(200, [
                'Content-Disposition' => 'attachment; filename="safe.zip"',
            ]),
            '../target.zip',
        ]))->toThrow(RuntimeException::class, 'path separators')
        ->and(fn () => invokeGameArchiveServiceMethod($this->archiveService, 'getDownloadFilename', [
            new Response(200),
            '..',
        ]))->toThrow(RuntimeException::class, 'path separators');
});

test('process archive strips file statistics from optimized archives', function () {
    $archivePath = tempnam(sys_get_temp_dir(), 'optimized_archive_') . '.zip';
    $zip = new ZipArchive;
    expect($zip->open($archivePath, ZipArchive::CREATE | ZipArchive::OVERWRITE))->toBeTrue();

    try {
        $zip->addFromString('.fvn-archive-metadata.json', json_encode([
            'schema' => 'fvn.archive_optimization.v1',
            'original_archive' => [
                'filename' => 'game.zip',
                'sha256' => str_repeat('a', 64),
            ],
            'original_files' => [
                [
                    'path' => 'game/images/bg.png',
                    'size' => 123,
                    'sha256' => str_repeat('b', 64),
                ],
            ],
        ]));
        $zip->addFromString('game/script.rpy', 'label start:');
    } finally {
        $zip->close();
    }

    $statsService = $this->createMock(GameStatsService::class);
    $statsService->expects($this->once())
        ->method('extractGameStats')
        ->with($archivePath)
        ->willReturn(new ArrayStatsPayload([
            'languages' => ['eng' => ['blocks' => 1, 'words' => 2]],
            'file_statistics' => [
                'summary' => ['total_images' => 1],
                'images' => ['webp' => ['count' => 1, 'total_size' => 42]],
            ],
        ]));

    try {
        $stats = (new GameArchiveService($statsService))->processArchive($archivePath);
    } finally {
        @unlink($archivePath);
    }

    expect($stats?->languages())->toBe(['eng' => ['blocks' => 1, 'words' => 2]])
        ->and($stats?->fileStatistics())->toBeNull();
});

test('stored archive lookup archive existence and temp moves use version storage paths', function () {
    $game = Game::factory()->create();
    $version = GameVersion::factory()->for($game)->create();

    expect($this->archiveService->getStoredArchive($game->id, $version->id))->toBeNull()
        ->and($this->archiveService->archiveExists($game->id, $version->id))->toBeFalse();

    createTestFile($game->id, $version->id, 'download.zip');

    expect($this->archiveService->archiveExists($game->id, $version->id))->toBeTrue()
        ->and($this->archiveService->archiveExists($game->id, $version->id, 'download.zip'))->toBeTrue()
        ->and($this->archiveService->getStoredArchive($game->id, $version->id))->toBe(Storage::path("games/{$game->id}/{$version->id}/download.zip"));

    $tempFile = tempnam(sys_get_temp_dir(), 'archive-temp-');
    file_put_contents($tempFile, 'temp archive');

    $finalPath = $this->archiveService->moveFromTempToStorage($tempFile, 'moved.zip', $game->id, $version->id);

    expect($finalPath)->toBe(Storage::path("games/{$game->id}/{$version->id}/moved.zip"))
        ->and(Storage::get("games/{$game->id}/{$version->id}/moved.zip"))->toBe('temp archive')
        ->and(file_exists($tempFile))->toBeFalse();

    expect(fn () => $this->archiveService->moveFromTempToStorage('/tmp/missing-fvn-archive.zip', 'missing.zip', $game->id, $version->id))
        ->toThrow(RuntimeException::class, 'Temp file not found');

    $unsafeTempFile = tempnam(sys_get_temp_dir(), 'archive-temp-');
    file_put_contents($unsafeTempFile, 'unsafe temp archive');

    try {
        expect(fn () => $this->archiveService->moveFromTempToStorage($unsafeTempFile, '../target.zip', $game->id, $version->id))
            ->toThrow(RuntimeException::class, 'path separators')
            ->and(Storage::exists("games/{$game->id}/target.zip"))->toBeFalse()
            ->and(file_exists($unsafeTempFile))->toBeTrue();
    } finally {
        @unlink($unsafeTempFile);
    }
});

test('stored archive lookup ignores incomplete atomic part files', function () {
    $game = Game::factory()->create();
    $version = GameVersion::factory()->for($game)->create();
    $storagePath = "games/{$game->id}/{$version->id}";

    Storage::put("{$storagePath}/.download.zip.part.abcdef123456", 'partial archive');

    expect($this->archiveService->archiveExists($game->id, $version->id))->toBeFalse()
        ->and($this->archiveService->getStoredArchive($game->id, $version->id))->toBeNull();

    Storage::put("{$storagePath}/download.zip", 'complete archive');

    expect($this->archiveService->archiveExists($game->id, $version->id))->toBeTrue()
        ->and($this->archiveService->getStoredArchive($game->id, $version->id))->toBe(Storage::path("{$storagePath}/download.zip"));
});

test('stored archive lookup restores missing versions from DenKit Stash', function () {
    $game = Game::factory()->create(['name' => 'Stash Restored']);
    $version = GameVersion::factory()->create(['game_id' => $game->id]);
    $restoredPath = Storage::path("games/{$game->id}/{$version->id}/denkit-stash-{$version->id}.zip");
    $recorder = (object) ['restoreCalls' => []];

    $this->app->instance(DenKitStashPersistenceService::class, new class($recorder, $restoredPath) extends DenKitStashPersistenceService
    {
        public function __construct(private object $recorder, private string $restoredPath) {}

        public function restorePersistedArchive(Game $game, GameVersion $version, string $storagePath, string $channel = 'main'): ?array
        {
            $this->recorder->restoreCalls[] = [$game->id, $version->id, $storagePath, $channel];

            return [
                'status' => 'restored',
                'target' => 'fvn-li/stash-restored:' . $channel,
                'channel' => $channel,
                'archive_path' => $this->restoredPath,
            ];
        }
    });

    expect($this->archiveService->getStoredArchive($game->id, $version->id))->toBe($restoredPath);
    expect($recorder->restoreCalls)->toBe([
        [$game->id, $version->id, "games/{$game->id}/{$version->id}", 'main'],
    ]);
});

test('archive metadata reader handles invalid missing and tar metadata archives', function () {
    $missing = tempnam(sys_get_temp_dir(), 'missing-archive-');
    unlink($missing);

    expect(fn () => $this->archiveService->readArchiveMetadata($missing))
        ->toThrow(RuntimeException::class, 'Archive file not found');

    $plainZip = tempnam(sys_get_temp_dir(), 'plain-archive-') . '.zip';
    $zip = new ZipArchive;
    expect($zip->open($plainZip, ZipArchive::CREATE | ZipArchive::OVERWRITE))->toBeTrue();
    $zip->addFromString('game/script.rpy', 'label start:');
    $zip->close();

    expect($this->archiveService->readArchiveMetadata($plainZip))->toBeNull();
    @unlink($plainZip);

    $tarDir = sys_get_temp_dir() . '/archive-metadata-' . uniqid();
    mkdir($tarDir);
    file_put_contents($tarDir . '/.fvn-archive-metadata.json', json_encode([
        'schema' => 'fvn.archive_optimization.v1',
        'original_archive' => ['filename' => 'source.zip'],
    ]));
    $tarPath = $tarDir . '/metadata.tar';
    $process = new Process(['tar', '-cf', $tarPath, '-C', $tarDir, '.fvn-archive-metadata.json']);
    $process->run();

    try {
        expect($process->isSuccessful())->toBeTrue()
            ->and($this->archiveService->readArchiveMetadata($tarPath)['original_archive']['filename'])->toBe('source.zip');

        $misleadingPath = $tarDir . '/metadata.zip';
        copy($tarPath, $misleadingPath);
        expect($this->archiveService->readArchiveMetadata($misleadingPath)['original_archive']['filename'])->toBe('source.zip');

        $tarBz2Path = $tarDir . '/metadata.tar.bz2';
        $bz2WithMeta = new Process(['tar', '-cjf', $tarBz2Path, '-C', $tarDir, '.fvn-archive-metadata.json']);
        $bz2WithMeta->run();
        expect($bz2WithMeta->isSuccessful())->toBeTrue()
            ->and($this->archiveService->readArchiveMetadata($tarBz2Path)['original_archive']['filename'])->toBe('source.zip');

        file_put_contents($tarDir . '/script.rpy', 'label start:');
        $tarBz2NoMetaPath = $tarDir . '/plain.tar.bz2';
        $bz2WithoutMeta = new Process(['tar', '-cjf', $tarBz2NoMetaPath, '-C', $tarDir, 'script.rpy']);
        $bz2WithoutMeta->run();
        expect($bz2WithoutMeta->isSuccessful())->toBeTrue()
            ->and($this->archiveService->readArchiveMetadata($tarBz2NoMetaPath))->toBeNull();
    } finally {
        @unlink($tarPath);
        @unlink($misleadingPath ?? '');
        @unlink($tarBz2Path ?? '');
        @unlink($tarBz2NoMetaPath ?? '');
        @unlink($tarDir . '/script.rpy');
        @unlink($tarDir . '/.fvn-archive-metadata.json');
        @rmdir($tarDir);
    }
});

test('process archive skips optimization metadata check when disabled', function () {
    $archivePath = tempnam(sys_get_temp_dir(), 'optimized_skip_') . '.zip';
    $zip = new ZipArchive;
    expect($zip->open($archivePath, ZipArchive::CREATE | ZipArchive::OVERWRITE))->toBeTrue();

    try {
        $zip->addFromString('.fvn-archive-metadata.json', json_encode([
            'schema' => 'fvn.archive_optimization.v1',
            'original_archive' => [
                'filename' => 'game.zip',
                'sha256' => str_repeat('a', 64),
            ],
            'original_files' => [],
        ]));
        $zip->addFromString('game/script.rpy', 'label start:');
    } finally {
        $zip->close();
    }

    $statsService = $this->createMock(GameStatsService::class);
    $statsService->expects($this->once())
        ->method('extractGameStats')
        ->with($archivePath)
        ->willReturn(new ArrayStatsPayload([
            'languages' => ['eng' => ['blocks' => 1, 'words' => 2]],
            'file_statistics' => [
                'summary' => ['total_images' => 1],
                'images' => ['webp' => ['count' => 1, 'total_size' => 42]],
            ],
        ]));

    try {
        $stats = (new GameArchiveService($statsService))->processArchive($archivePath, checkOptimizationMetadata: false);
    } finally {
        @unlink($archivePath);
    }

    expect($stats?->languages())->toBe(['eng' => ['blocks' => 1, 'words' => 2]])
        ->and($stats?->fileStatistics())->toBe([
            'summary' => ['total_images' => 1],
            'images' => ['webp' => ['count' => 1, 'total_size' => 42]],
        ]);
});

test('download URL helper parsing and error formatting are deterministic', function () {
    expect(invokeGameArchiveServiceMethod($this->archiveService, 'uploadDownloadEndpoint', ['https://creator.itch.io/game/', 123]))
        ->toBe('https://creator.itch.io/game/file/123')
        ->and(invokeGameArchiveServiceMethod($this->archiveService, 'decodeDownloadInfo', ['{"url":"https://cdn.example/game.zip"}']))
        ->toBe(['url' => 'https://cdn.example/game.zip'])
        ->and(invokeGameArchiveServiceMethod($this->archiveService, 'decodeDownloadInfo', ['not-json']))
        ->toBe([])
        ->and(invokeGameArchiveServiceMethod($this->archiveService, 'extractCsrfToken', ['<meta name="csrf_token" value="abc&amp;123">']))
        ->toBe('abc&123')
        ->and(invokeGameArchiveServiceMethod($this->archiveService, 'extractCsrfToken', ['<input name="csrf_token" value="input-token">']))
        ->toBe('input-token')
        ->and(invokeGameArchiveServiceMethod($this->archiveService, 'extractCsrfToken', ['<html></html>']))
        ->toBeNull()
        ->and(invokeGameArchiveServiceMethod($this->archiveService, 'extractDownloadUrlEndpoint', ['<script>window.I = {"generate_download_url":"https:\\/\\/creator.itch.io\\/game\\/download_url"};</script>']))
        ->toBe('https://creator.itch.io/game/download_url')
        ->and(invokeGameArchiveServiceMethod($this->archiveService, 'extractDownloadUrlEndpoint', ['<p>{"generate_download_url":"https:\\/\\/127.0.0.1\\/generate"}</p>']))
        ->toBeNull()
        ->and(invokeGameArchiveServiceMethod($this->archiveService, 'jsonRequestHeaders', ['https://creator.itch.io/game'])['Referer'])
        ->toBe('https://creator.itch.io/game')
        ->and(invokeGameArchiveServiceMethod($this->archiveService, 'downloadUrlErrorMessage', ['Missing URL', ['errors' => ['first', 'second']]]))
        ->toBe('Missing URL: first, second')
        ->and(invokeGameArchiveServiceMethod($this->archiveService, 'downloadUrlErrorMessage', ['Missing URL', []]))
        ->toBe('Missing URL');
});

test('itch browser download control URLs stay on the original itch origin', function () {
    expect(fn () => invokeGameArchiveServiceMethod(
        $this->archiveService,
        'validateItchControlUrl',
        ['https://127.0.0.1:8765/generate', 'https://creator.itch.io/game', 'itch.io download URL endpoint']
    ))->toThrow(RuntimeException::class, 'Untrusted itch.io download URL endpoint host: 127.0.0.1')
        ->and(fn () => invokeGameArchiveServiceMethod(
            $this->archiveService,
            'validateItchControlUrl',
            ['https://other.itch.io/game/download_url', 'https://creator.itch.io/game', 'itch.io download URL endpoint']
        ))->toThrow(RuntimeException::class, 'Unexpected itch.io download URL endpoint host: other.itch.io')
        ->and(fn () => invokeGameArchiveServiceMethod(
            $this->archiveService,
            'validateItchControlUrl',
            ['http://creator.itch.io/game/download_url', 'https://creator.itch.io/game', 'itch.io download URL endpoint']
        ))->toThrow(RuntimeException::class, 'must use HTTPS')
        ->and(fn () => invokeGameArchiveServiceMethod(
            $this->archiveService,
            'validateItchControlUrl',
            ['https://user:pass@creator.itch.io/game/download_url', 'https://creator.itch.io/game', 'itch.io download URL endpoint']
        ))->toThrow(RuntimeException::class, 'must not contain credentials');
});

test('itch file download URLs accept public hosts from the authenticated itch download flow', function () {
    expect(invokeGameArchiveServiceMethod(
        $this->archiveService,
        'validateItchFileDownloadUrl',
        ['https://93.184.216.34/game.zip', 'https://creator.itch.io/game', 'itch.io file download URL']
    ))->toBe('https://93.184.216.34/game.zip')
        ->and(invokeGameArchiveServiceMethod(
            $this->archiveService,
            'validateItchFileDownloadUrl',
            ['https://itchio-mirror.cb031a832f44726753d6267436f3b414.r2.cloudflarestorage.com/game.zip', 'https://creator.itch.io/game', 'itch.io file download URL']
        ))->toBe('https://itchio-mirror.cb031a832f44726753d6267436f3b414.r2.cloudflarestorage.com/game.zip')
        ->and(invokeGameArchiveServiceMethod(
            $this->archiveService,
            'validateItchFileDownloadUrl',
            ['https://example.com/game.zip', 'https://creator.itch.io/game', 'itch.io file download URL']
        ))->toBe('https://example.com/game.zip')
        ->and(fn () => invokeGameArchiveServiceMethod(
            $this->archiveService,
            'validateItchFileDownloadUrl',
            ['https://127.0.0.1/internal-metadata', 'https://creator.itch.io/game', 'itch.io file download URL']
        ))->toThrow(RuntimeException::class, 'cannot resolve to a private or reserved IP address');
});

test('a download that needs the itch download page keeps one cookie session across requests', function () {
    $history = [];
    $stack = HandlerStack::create(new MockHandler([
        new Response(200, [], '{"errors":["invalid key"]}'),
        new Response(200, ['Set-Cookie' => 'itchio_token=visitor; Path=/; Domain=.itch.io; Secure'], '<meta name="csrf_token" value="page-token">'),
        new Response(200, [], '{"url":"https://creator.itch.io/game/download/key"}'),
        new Response(200, [], '<meta name="csrf_token" value="download-token">'),
        new Response(200, [], '{"url":"https://example.com/game.zip"}'),
    ]));
    $stack->push(Middleware::history($history));
    $client = new Client(['handler' => $stack]);
    $this->mock(ItchHttpClientFactory::class)->shouldReceive('createClient')->andReturn($client);
    $this->mock(ItchAuthService::class)->shouldReceive('getClient')->once()->andReturn($client);
    app()->forgetInstance(ItchHttpClientService::class);

    $request = app(ItchDownloadUrlResolver::class)->resolveRequest('https://creator.itch.io/game', 7, 1);
    $sent = array_map(fn (array $entry) => $entry['request']->getMethod() . ' ' . $entry['request']->getUri(), $history);

    expect($request['url'])->toBe('https://example.com/game.zip')
        ->and($sent)->toBe([
            'POST https://creator.itch.io/game/file/7',
            'GET https://creator.itch.io/game',
            'POST https://creator.itch.io/game/download_url',
            'GET https://creator.itch.io/game/download/key',
            'POST https://creator.itch.io/game/file/7',
        ])
        ->and((string) $history[2]['request']->getBody())->toContain('csrf_token=page-token')
        ->and((string) $history[4]['request']->getBody())->toContain('csrf_token=download-token')
        ->and($history[4]['request']->getHeaderLine('Cookie'))->toBe('itchio_token=visitor');
});

test('itch file download requests pin the validated DNS answer', function () {
    $request = app(ItchDownloadUrlResolver::class)->validatedItchFileDownloadRequest(
        'https://example.com/game.zip',
        'https://creator.itch.io/game',
        'itch.io file download URL'
    );
    $resolve = $request['options']['curl'][constant('CURLOPT_RESOLVE')] ?? [];

    expect($request['url'])->toBe('https://example.com/game.zip')
        ->and($resolve)->toHaveCount(1)
        ->and($resolve[0])->toStartWith('example.com:443:');
});

test('itch file download URLs reject custom HTTPS ports', function () {
    expect(fn () => app(ItchDownloadUrlResolver::class)->validatedItchFileDownloadRequest(
        'https://example.com:9443/game.zip',
        'https://creator.itch.io/game',
        'itch.io file download URL'
    ))->toThrow(RuntimeException::class, 'standard HTTPS port');
});

test('download filename sanitization rejects paths and falls back for empty names', function () {
    expect(fn () => invokeGameArchiveServiceMethod($this->archiveService, 'sanitizeDownloadFilename', ['../Windows\\game.zip']))
        ->toThrow(RuntimeException::class, 'path separators')
        ->and(fn () => invokeGameArchiveServiceMethod($this->archiveService, 'sanitizeDownloadFilename', ["bad\0name.zip"]))
        ->toThrow(RuntimeException::class, 'path separators')
        ->and(invokeGameArchiveServiceMethod($this->archiveService, 'sanitizeDownloadFilename', ['']))
        ->toBe('archive');
});

test('temporary archive downloads use generated paths inside the temp directory', function () {
    $tempDir = invokeGameArchiveServiceMethod($this->archiveService, 'createDownloadTempDirectory');

    try {
        $tempFile = invokeGameArchiveServiceMethod($this->archiveService, 'createDownloadTempFile', [$tempDir]);
        $namedTempFile = invokeGameArchiveServiceMethod($this->archiveService, 'tempPathForDownloadFilename', [$tempDir, 'download.zip']);

        expect(File::exists($tempFile))->toBeTrue()
            ->and(realpath(dirname($tempFile)))->toBe(realpath($tempDir))
            ->and($tempFile)->not->toContain('download.zip')
            ->and($namedTempFile)->toBe($tempDir . DIRECTORY_SEPARATOR . 'download.zip');
    } finally {
        File::deleteDirectory($tempDir);
    }
});
