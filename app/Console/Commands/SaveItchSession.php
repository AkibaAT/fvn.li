<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Discord\DiscordAdminNotifier;
use App\Services\ItchAuthService;
use Illuminate\Console\Command;
use RuntimeException;

class SaveItchSession extends Command
{
    protected $signature = 'itch:session';

    protected $description = 'Save the itch.io login used by the import jobs';

    public function handle(ItchAuthService $auth, DiscordAdminNotifier $notifier): int
    {
        $this->line('Log in to itch.io in your browser, open the developer tools and copy the value of the "itchio" cookie.');
        $cookie = trim((string) $this->secret('Cookie value (hidden)'));
        if ($cookie === '') {
            $this->error('No cookie entered.');

            return self::FAILURE;
        }

        try {
            $auth->replaceSession($cookie);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('Session saved.');

        if (! $notifier->send('Saved a new itch.io session for ' . config('app.url') . '. You will get a message here when it expires.')) {
            $this->warn('The test message to Discord failed, so you would not be told when this session expires. Check DISCORD_BOT_TOKEN, DISCORD_ADMIN_ID and the log.');
        }

        return self::SUCCESS;
    }
}
