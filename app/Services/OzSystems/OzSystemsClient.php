<?php

namespace App\Services\OzSystems;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Talks to OzSystems. Everything but authorizeUrl() is server to server, so nothing secret goes through a browser.
 */
class OzSystemsClient
{
    public static function connected(): bool
    {
        return config('ozsystems.url') !== '' && filled(config('ozsystems.client_id')) && filled(config('ozsystems.client_secret'));
    }

    public function authorizeUrl(string $state, string $verifier, bool $silent): string
    {
        return config('ozsystems.url').'/oauth/authorize?'.http_build_query(array_filter([
            'client_id' => config('ozsystems.client_id'),
            'redirect_uri' => config('ozsystems.redirect'),
            'response_type' => 'code',
            'state' => $state,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'prompt' => $silent ? 'none' : null,
        ]));
    }

    /**
     * Swap a sign-in code for the account: ['account' => [...], 'server_time' => ...].
     *
     * @throws RuntimeException
     */
    public function signIn(string $code, string $verifier): array
    {
        return $this->attempt(function () use ($code, $verifier) {
            $token = $this->http()->asForm()->post('/oauth/token', [
                'grant_type' => 'authorization_code',
                'client_id' => config('ozsystems.client_id'),
                'client_secret' => config('ozsystems.client_secret'),
                'redirect_uri' => config('ozsystems.redirect'),
                'code_verifier' => $verifier,
                'code' => $code,
            ])->throw()->json('access_token');

            return $this->http()->withToken((string) $token)->get('/api/v1/me')->throw()->json();
        });
    }

    /**
     * Every account OzBays may have.
     *
     * @return array<int, array<string, mixed>>
     *
     * @throws RuntimeException
     */
    public function accounts(): array
    {
        return $this->attempt(function () {
            $token = $this->http()->asForm()->post('/oauth/token', [
                'grant_type' => 'client_credentials',
                'client_id' => config('ozsystems.client_id'),
                'client_secret' => config('ozsystems.client_secret'),
            ])->throw()->json('access_token');

            $accounts = [];
            $after = 0;

            do {
                $page = $this->http()->withToken((string) $token)->get('/api/v1/accounts', ['after' => $after])->throw()->json();

                if (! is_array($page['accounts'] ?? null) || ! array_key_exists('next', $page)) {
                    throw new RuntimeException('OzSystems sent something unexpected.');
                }

                $accounts = array_merge($accounts, $page['accounts']);
                $after = $page['next'];
            } while ($after !== null);

            return $accounts;
        });
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl(config('ozsystems.url'))->acceptJson()->connectTimeout(5)->timeout(20)->withoutRedirecting();
    }

    private function attempt(callable $callback): array
    {
        try {
            return $callback() ?? throw new RuntimeException('OzSystems sent something unexpected.');
        } catch (ConnectionException|RequestException $e) {
            throw new RuntimeException('OzSystems could not be reached. Please try again shortly.', previous: $e);
        }
    }
}
