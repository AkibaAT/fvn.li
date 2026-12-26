<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ItchSession;
use App\Services\Discord\DiscordAdminNotifier;
use Dom\HTMLDocument;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Cookie\SetCookie;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

class ItchAuthService
{
    private const string ALERTED_KEY = 'itch_session.alerted';

    // Covers the dashboard check and both Discord calls.
    private const int LOCK_SECONDS = 60;

    private Client $client;

    private CookieJar $cookieJar;

    public function __construct(
        ItchHttpClientFactory $clientFactory,
        private readonly DiscordAdminNotifier $notifier
    ) {
        $this->cookieJar = $clientFactory->createCookieJar();
        $this->client = $clientFactory->createClient($this->cookieJar);
    }

    /**
     * Get an authenticated HTTP client for itch.io requests
     *
     * @throws RuntimeException If no signed-in session is available
     */
    public function getClient(): Client
    {
        // The feed and ratings commands run concurrently with the same account.
        $this->withLock(function (): void {
            $session = ItchSession::query()->first();
            if (! $session) {
                throw new RuntimeException('No itch.io session is saved. Run itch:session.');
            }

            // The HTTP client holds this jar, so it is refilled in place.
            $this->cookieJar->clear();
            foreach ($session->cookies as $cookie) {
                $this->cookieJar->setCookie(new SetCookie($cookie));
            }

            if (! $this->isSignedIn($this->cookieJar)) {
                $this->alertExpired();

                throw new RuntimeException('The itch.io session has expired. Run itch:session.');
            }

            $this->store($session, $this->cookieJar);
        });

        return $this->client;
    }

    /**
     * Save a browser's itch.io login for the import jobs
     *
     * @param  string  $cookie  Value of the "itchio" cookie
     *
     * @throws RuntimeException If itch.io does not accept the cookie
     */
    public function replaceSession(string $cookie): void
    {
        $this->withLock(function () use ($cookie): void {
            $jar = new CookieJar;
            $jar->setCookie(new SetCookie([
                'Name' => 'itchio',
                'Value' => $cookie,
                'Domain' => '.itch.io',
                'Secure' => true,
                'HttpOnly' => true,
            ]));

            if (! $this->isSignedIn($jar)) {
                throw new RuntimeException('Itch.io did not accept this cookie. The saved session is unchanged.');
            }

            $this->store(ItchSession::query()->firstOrNew(), $jar);
        });
    }

    /**
     * Extract the itch.io game ID from a game page URL
     *
     * @throws RuntimeException|GuzzleException If the game ID cannot be found
     */
    public function getGameId(string $url): int
    {
        $response = $this->client->get($url);
        $html = $response->getBody()->getContents();

        $doc = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $meta = $doc->querySelector('meta[name="itch:path"]');

        if (! $meta) {
            throw new RuntimeException("Could not find game ID for URL: {$url}");
        }

        return (int) basename($meta->getAttribute('content'));
    }

    /**
     * @throws GuzzleException
     */
    public function getCsrfToken(): ?string
    {
        $response = $this->client->get('https://itch.io/');
        $html = $response->getBody()->getContents();

        $doc = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $csrfToken = $doc->querySelector('meta[name="csrf_token"]');

        if (! $csrfToken) {
            return null;
        }

        $token = $csrfToken->getAttribute('content') ?: $csrfToken->getAttribute('value');

        return $token !== '' ? $token : null;
    }

    private function withLock(callable $callback): void
    {
        try {
            Cache::lock('itch_auth.lock', self::LOCK_SECONDS)->block(self::LOCK_SECONDS, $callback);
        } catch (LockTimeoutException $e) {
            throw new RuntimeException('Another itch.io session check is still in progress', previous: $e);
        }
    }

    /**
     * @throws RuntimeException If the response does not settle it
     * @throws GuzzleException
     */
    private function isSignedIn(CookieJar $cookieJar): bool
    {
        $response = $this->client->get('https://itch.io/dashboard', [
            'cookies' => $cookieJar,
            'allow_redirects' => false,
            'http_errors' => false,
        ]);

        $status = $response->getStatusCode();
        if ($status === 200) {
            return true;
        }

        if ($status === 302 && parse_url($response->getHeaderLine('Location'), PHP_URL_PATH) === '/login') {
            return false;
        }

        throw new RuntimeException("Could not check the itch.io session: dashboard returned HTTP {$status}");
    }

    private function store(ItchSession $session, CookieJar $cookieJar): void
    {
        $session->fill(['cookies' => $cookieJar->toArray()])->save();
        Cache::forget(self::ALERTED_KEY);
    }

    private function alertExpired(): void
    {
        // Cached because callers may roll back their database transaction.
        if (! Cache::add(self::ALERTED_KEY, true, now()->addWeek())) {
            return;
        }

        $sent = $this->notifier->send('The itch.io session for ' . config('app.url') . ' has expired. Imports are stopped until you save a new one with `php artisan itch:session`.');
        if (! $sent) {
            Cache::forget(self::ALERTED_KEY);
        }
    }
}
