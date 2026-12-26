<?php

declare(strict_types=1);

use App\Services\ItchAuthService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config([
        'app.url' => 'https://fvn.example',
        'services.discord.bot_token' => 'bot-token',
        'services.discord.admin_id' => '42',
    ]);
    $this->auth = $this->mock(ItchAuthService::class);
});

it('saves the pasted cookie and confirms it by Discord DM', function () {
    Http::fake([
        'discord.com/api/v10/users/@me/channels' => Http::response(['id' => '99']),
        'discord.com/api/v10/channels/99/messages' => Http::response(['id' => '1']),
    ]);
    $this->auth->shouldReceive('replaceSession')->once()->with('cookie-value');

    $this->artisan('itch:session')
        ->expectsQuestion('Cookie value (hidden)', " cookie-value\n")
        ->expectsOutput('Session saved.')
        ->doesntExpectOutputToContain('Discord failed')
        ->assertSuccessful();

    Http::assertSentInOrder([
        fn (Request $request) => $request['recipient_id'] === '42' && $request->hasHeader('Authorization', 'Bot bot-token'),
        fn (Request $request) => str_contains($request['content'], 'https://fvn.example'),
    ]);
});

it('warns when the alert cannot reach Discord', function (?string $adminId) {
    config(['services.discord.admin_id' => $adminId]);
    Http::fake(['discord.com/*' => Http::response(['message' => 'Cannot send messages to this user'], 403)]);
    $this->auth->shouldReceive('replaceSession')->once();

    $this->artisan('itch:session')
        ->expectsQuestion('Cookie value (hidden)', 'cookie-value')
        ->expectsOutputToContain('The test message to Discord failed')
        ->assertSuccessful();
})->with(['blocked DM' => '42', 'missing admin id' => null]);

it('reports a rejected or empty cookie', function () {
    $this->auth->shouldReceive('replaceSession')->once()->andThrow(new RuntimeException('Itch.io did not accept this cookie.'));

    $this->artisan('itch:session')
        ->expectsQuestion('Cookie value (hidden)', 'wrong')
        ->expectsOutput('Itch.io did not accept this cookie.')
        ->assertFailed();
    $this->artisan('itch:session')->expectsQuestion('Cookie value (hidden)', '')->assertFailed();
});
