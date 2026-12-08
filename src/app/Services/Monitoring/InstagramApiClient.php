<?php

namespace App\Services\Monitoring;

use App\Models\InstagramConnection;
use Generator;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

class InstagramApiClient
{
    public function connection(): InstagramConnection
    {
        $connection = InstagramConnection::find(1);
        if (! $connection || $connection->paused_at || ($connection->expires_at && $connection->expires_at->isPast())) {
            throw new InstagramApiException('Instagram authorization is missing, paused or expired. Reconnect on /instagram.', authentication: true);
        }
        if ($connection->rate_limited_until?->isFuture()) {
            throw new InstagramApiException('Instagram API quota is cooling down.', rateLimited: true,
                retryAfter: max(1, (int) now()->diffInSeconds($connection->rate_limited_until)));
        }

        return $connection;
    }

    public function discover(string $username, ?string $after = null, int $limit = 25): array
    {
        $username = InstagramAccountUrl::parse($username)['username'];
        $connection = $this->connection();
        $paging = $after === null ? '' : '.after('.$this->cursor($after).')';
        $fields = 'business_discovery.username('.$username.'){id,username,name,media.limit('.min(100, max(1, $limit)).')'.$paging
            .'{id,caption,media_type,permalink,timestamp}}';
        $response = $this->request($connection->instagram_user_id, ['fields' => $fields], $connection->access_token);
        $data = $response['business_discovery'] ?? null;
        if (! is_array($data) || empty($data['id']) || ! is_array($data['media']['data'] ?? null)) {
            throw new InstagramApiException('Profile is not available through Business Discovery. It must be an accessible Business or Creator account.');
        }

        return $data;
    }

    public function exchangeCode(string $code): array
    {
        $credentials = [
            'client_id' => config('services.instagram.client_id'),
            'client_secret' => config('services.instagram.client_secret'),
        ];
        $short = $this->request('oauth/access_token', $credentials + [
            'redirect_uri' => config('services.instagram.redirect_uri') ?: route('monitoring.instagram.callback'),
            'code' => $code,
        ]);
        if (empty($short['access_token'])) {
            throw new InstagramApiException('Meta did not return an access token.');
        }

        $long = $this->request('oauth/access_token', $credentials + [
            'grant_type' => 'fb_exchange_token',
            'fb_exchange_token' => $short['access_token'],
        ]);
        if (empty($long['access_token']) || empty($long['expires_in'])) {
            throw new InstagramApiException('Meta did not return a long-lived token and expiration.');
        }

        return $long;
    }

    /** @return list<array{id:string,username:string}> */
    public function ownedAccounts(string $token): array
    {
        $accounts = [];
        $fields = ['fields' => 'instagram_business_account{id,username}'];
        $this->collectAccounts($this->edgeItems('me/accounts', $fields, $token), $accounts);

        if ($accounts !== []) {
            return array_values($accounts);
        }

        // Some portfolio-owned Pages are not returned by /me/accounts, even with granted Page permissions.
        foreach ($this->edgeItems('me/businesses', ['fields' => 'id'], $token) as $business) {
            $id = (string) ($business['id'] ?? '');
            if ($id === '' || ! ctype_digit($id)) {
                throw new InstagramApiException('Meta returned an invalid business portfolio ID.');
            }
            $this->collectAccounts($this->edgeItems($id.'/owned_pages', $fields, $token), $accounts);
        }

        return array_values($accounts);
    }

    /** @param array<string, array{id:string,username:string}> $accounts */
    private function collectAccounts(iterable $pages, array &$accounts): void
    {
        foreach ($pages as $page) {
            $account = $page['instagram_business_account'] ?? null;
            if ($account === null) {
                continue;
            }
            if (! is_array($account) || empty($account['id'])) {
                throw new InstagramApiException('Meta returned an invalid linked Instagram account.');
            }
            $accounts[(string) $account['id']] = [
                'id' => (string) $account['id'],
                'username' => (string) ($account['username'] ?? ''),
            ];
        }
    }

    /** @return Generator<int, array<string, mixed>> */
    private function edgeItems(string $path, array $query, string $token): Generator
    {
        $after = null;
        $seenCursors = [];
        for ($page = 0; $page < 20; $page++) {
            $response = $this->request($path, $query + ['limit' => 100] + ($after === null ? [] : ['after' => $after]), $token);
            if (! is_array($response['data'] ?? null) || ! array_is_list($response['data'])) {
                throw new InstagramApiException('Meta returned an invalid account discovery response.');
            }
            foreach ($response['data'] as $item) {
                if (! is_array($item)) {
                    throw new InstagramApiException('Meta returned an invalid account discovery item.');
                }
                yield $item;
            }
            if (empty($response['paging']['next'])) {
                return;
            }
            $next = $response['paging']['cursors']['after'] ?? null;
            if (! is_string($next) || $next === '' || isset($seenCursors[$next])) {
                throw new InstagramApiException('Meta returned missing or repeated pagination cursors during account discovery.');
            }
            $after = $this->cursor($next);
            $seenCursors[$after] = true;
        }
        throw new InstagramApiException('Instagram account discovery exceeded 20 pages. Limit the Pages or business portfolios shared with this app.');
    }

    private function cursor(string $cursor): string
    {
        if (! preg_match('~^[a-zA-Z0-9_+/=-]+$~D', $cursor)) {
            throw new InstagramApiException('Meta returned an invalid pagination cursor.');
        }

        return $cursor;
    }

    private function request(string $path, array $query, ?string $token = null): array
    {
        // A shared conservative budget, including pagination, CLI and OAuth calls.
        $budget = max(1, (int) config('services.instagram.requests_per_hour', 180));
        if (! RateLimiter::attempt('instagram:api:hour', $budget, fn () => true, 3600)) {
            throw new InstagramApiException('Local Instagram hourly request budget reached.', rateLimited: true,
                retryAfter: max(1, RateLimiter::availableIn('instagram:api:hour')));
        }
        try {
            $request = Http::acceptJson()->connectTimeout(10)->timeout(30);
            if ($token !== null) {
                $request = $request->withToken($token);
            }
            $response = $request->get('https://graph.facebook.com/'.config('services.instagram.graph_version').'/'.$path, $query);
        } catch (ConnectionException) {
            // Never propagate a transport exception containing the OAuth code, secret or token URL.
            throw new InstagramApiException('Could not connect to Meta API.');
        }

        $data = $response->json();
        $code = (int) ($data['error']['code'] ?? 0);
        if (! $response->successful() || isset($data['error'])) {
            $authentication = in_array($code, [10, 102, 190, 200], true) || $response->status() === 401;
            $rateLimited = in_array($code, [4, 17, 32, 613, 80002], true) || $response->status() === 429;
            $retry = min(86400, max(60, (int) $response->header('Retry-After') ?: 900));
            throw new InstagramApiException(
                'Meta API request failed (HTTP '.$response->status().', code '.$code.'). '
                    .($authentication ? 'Reconnect your account.' : ($rateLimited ? 'Request quota exceeded; checks will resume later.' : 'Check app permissions and profile availability.')),
                $authentication, $rateLimited, $retry,
            );
        }
        if (! is_array($data)) {
            throw new InstagramApiException('Meta API returned an invalid response.');
        }

        // Do not start the next job immediately when Meta reports near-exhausted quota.
        foreach (['X-App-Usage', 'X-Page-Usage'] as $header) {
            $usage = json_decode($response->header($header) ?: '{}', true);
            if (is_array($usage) && max(array_map('intval', $usage) ?: [0]) >= 90) {
                InstagramConnection::whereKey(1)->update(['rate_limited_until' => now()->addMinutes(15)]);
            }
        }

        return $data;
    }
}
