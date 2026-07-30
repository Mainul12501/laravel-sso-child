<?php

namespace App\Services;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;

class SsoService
{
    protected Client $client;

    public function __construct()
    {
        $this->client = new Client([
            'base_uri' => rtrim((string) config('services.sso.url'), '/').'/',
            'timeout' => 5,
        ]);
    }

    public function loginUrl(string $state): string
    {
        return rtrim((string) config('services.sso.url'), '/').'/sso/authorize?'.http_build_query([
            'client_id' => config('services.sso.client_id'),
            'redirect_uri' => config('services.sso.redirect_uri'),
            'state' => $state,
        ]);
    }

    /**
     * Exchange a one-time auth code for the authenticated user's data and an access token.
     *
     * @throws GuzzleException
     */
    public function exchangeCode(string $code): array
    {
        $response = $this->client->post('api/sso/token', [
            'json' => [
                'code' => $code,
                'client_id' => config('services.sso.client_id'),
                'client_secret' => config('services.sso.client_secret'),
                'redirect_uri' => config('services.sso.redirect_uri'),
            ],
        ]);

        return json_decode($response->getBody()->getContents(), true);
    }

    /**
     * Re-fetch fresh user/profile data using a previously issued access token.
     *
     * @throws GuzzleException
     */
    public function fetchFreshUser(string $accessToken): array
    {
        $response = $this->client->post('api/sso/user', [
            'headers' => ['Authorization' => "Bearer {$accessToken}"],
        ]);

        return json_decode($response->getBody()->getContents(), true);
    }

    /**
     * @throws GuzzleException
     */
    public function revokeToken(string $accessToken): void
    {
        $this->client->post('api/sso/logout', [
            'json' => ['access_token' => $accessToken],
        ]);
    }
}
