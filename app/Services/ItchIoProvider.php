<?php

declare(strict_types=1);

namespace App\Services;

use Exception;
use GuzzleHttp\RequestOptions;
use Illuminate\Support\Arr;
use Laravel\Socialite\Two\AbstractProvider;
use Laravel\Socialite\Two\User;
use SocialiteProviders\Manager\Config;

class ItchIoProvider extends AbstractProvider
{
    protected array $config;

    protected $scopes = ['profile:me', 'profile:games'];

    protected $scopeSeparator = ' ';

    protected $usesPKCE = true;

    public static function additionalConfigKeys(): array
    {
        return [
            'client_id',
            'client_secret',
            'redirect',
        ];
    }

    public function setConfig(Config $config): static
    {
        $this->config = $config->get();

        return $this;
    }

    protected function getAuthUrl($state): string
    {
        return $this->buildAuthUrlFromBase('https://itch.io/user/oauth', $state);
    }

    protected function getTokenUrl(): string
    {
        return 'https://api.itch.io/oauth/token';
    }

    protected function getUserByToken($token): array
    {
        $response = $this->getHttpClient()->get('https://api.itch.io/profile', [
            RequestOptions::HEADERS => ['Authorization' => 'Bearer ' . $token],
        ]);
        $data = json_decode((string) $response->getBody(), true);

        if (isset($data['errors'])) {
            throw new Exception('itch.io API error: ' . implode(', ', $data['errors']));
        }

        if (! isset($data['user']['id'])) {
            throw new Exception('itch.io returned an invalid profile response.');
        }

        return $data['user'];
    }

    protected function mapUserToObject(array $user): User
    {
        return (new User)->setRaw($user)->map([
            'id' => $user['id'],
            'nickname' => $user['username'],
            'name' => $user['display_name'] ?? $user['username'],
            'email' => null, // itch.io doesn't provide email in the API
            'avatar' => $user['cover_url'] ?? null,
        ]);
    }

    protected function getTokenFields($code): array
    {
        return Arr::except(parent::getTokenFields($code), 'client_secret');
    }
}
