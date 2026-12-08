<?php

namespace Tests\Unit;

use App\Services\Monitoring\InstagramApiClient;
use App\Services\Monitoring\InstagramApiException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class InstagramAccountDiscoveryTest extends TestCase
{
    private const BASE = 'https://graph.facebook.com/v25.0/';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['services.instagram.graph_version' => 'v25.0', 'services.instagram.requests_per_hour' => 180]);
        Http::preventStrayRequests();
    }

    private function account(string $id, string $username = 'owner'): array
    {
        return ['instagram_business_account' => ['id' => $id, 'username' => $username]];
    }

    private function edge(array $items, ?string $after = null): array
    {
        return ['data' => $items] + ($after === null ? [] : [
            'paging' => ['next' => 'https://untrusted.invalid/next?access_token=must-not-be-followed', 'cursors' => ['after' => $after]],
        ]);
    }

    public function test_direct_accounts_keep_existing_flow_without_portfolio_requests(): void
    {
        Http::fake([self::BASE.'me/accounts*' => Http::response($this->edge([$this->account('123')]))]);

        $this->assertSame([['id' => '123', 'username' => 'owner']], app(InstagramApiClient::class)->ownedAccounts('test-token'));
        Http::assertSentCount(1);
    }

    public function test_direct_pages_are_fully_paginated_before_trying_fallback(): void
    {
        Http::fake([self::BASE.'me/accounts*' => Http::sequence()
            ->push($this->edge([['id' => '101']], 'direct_next'))
            ->push($this->edge([$this->account('123')]))]);

        $this->assertCount(1, app(InstagramApiClient::class)->ownedAccounts('test-token'));
        Http::assertSent(fn ($request) => ($request['after'] ?? null) === 'direct_next');
        Http::assertSentCount(2);
    }

    public function test_empty_user_pages_fall_back_to_portfolio_owned_pages(): void
    {
        Http::fake([
            self::BASE.'me/accounts*' => Http::response($this->edge([])),
            self::BASE.'me/businesses*' => Http::response($this->edge([['id' => '101']])),
            self::BASE.'101/owned_pages*' => Http::response($this->edge([$this->account('123')])),
        ]);

        $this->assertSame([['id' => '123', 'username' => 'owner']], app(InstagramApiClient::class)->ownedAccounts('test-token'));
        Http::assertSent(fn ($request) => str_contains($request->url(), '/101/owned_pages')
            && $request['fields'] === 'instagram_business_account{id,username}'
            && $request->hasHeader('Authorization', 'Bearer test-token'));
        Http::assertSentCount(3);
    }

    public function test_user_pages_without_linked_instagram_also_use_fallback(): void
    {
        Http::fake([
            self::BASE.'me/accounts*' => Http::response($this->edge([['id' => 'unlinked-page']])),
            self::BASE.'me/businesses*' => Http::response($this->edge([['id' => '101']])),
            self::BASE.'101/owned_pages*' => Http::response($this->edge([$this->account('123')])),
        ]);

        $this->assertCount(1, app(InstagramApiClient::class)->ownedAccounts('test-token'));
        Http::assertSentCount(3);
    }

    public function test_portfolios_and_owned_pages_are_paginated_and_accounts_are_deduplicated(): void
    {
        Http::fake([
            self::BASE.'me/accounts*' => Http::response($this->edge([])),
            self::BASE.'me/businesses*' => Http::sequence()
                ->push($this->edge([['id' => '101']], 'business_next'))
                ->push($this->edge([['id' => '202']])),
            self::BASE.'101/owned_pages*' => Http::sequence()
                ->push($this->edge([$this->account('123')], 'pages_next'))
                ->push($this->edge([$this->account('456', 'second')])),
            self::BASE.'202/owned_pages*' => Http::response($this->edge([$this->account('123'), $this->account('789', 'third')])),
        ]);

        $this->assertSame([
            ['id' => '123', 'username' => 'owner'],
            ['id' => '456', 'username' => 'second'],
            ['id' => '789', 'username' => 'third'],
        ], app(InstagramApiClient::class)->ownedAccounts('test-token'));
        Http::assertSent(fn ($request) => str_contains($request->url(), '/me/businesses') && ($request['after'] ?? null) === 'business_next');
        Http::assertSent(fn ($request) => str_contains($request->url(), '/101/owned_pages') && ($request['after'] ?? null) === 'pages_next');
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'untrusted.invalid'));
        Http::assertSentCount(6);
    }

    public function test_empty_portfolios_return_no_accounts_without_guessing_ids(): void
    {
        Http::fake([
            self::BASE.'me/accounts*' => Http::response($this->edge([])),
            self::BASE.'me/businesses*' => Http::response($this->edge([])),
        ]);

        $this->assertSame([], app(InstagramApiClient::class)->ownedAccounts('test-token'));
        Http::assertSentCount(2);
    }

    public function test_portfolio_permission_errors_propagate_instead_of_looking_like_an_empty_list(): void
    {
        Http::fake([
            self::BASE.'me/accounts*' => Http::response($this->edge([])),
            self::BASE.'me/businesses*' => Http::response(['error' => ['code' => 200, 'message' => 'private-token']], 403),
        ]);

        try {
            app(InstagramApiClient::class)->ownedAccounts('test-token');
            $this->fail('Expected permission error.');
        } catch (InstagramApiException $exception) {
            $this->assertTrue($exception->authentication);
            $this->assertStringContainsString('code 200', $exception->getMessage());
            $this->assertStringNotContainsString('private-token', $exception->getMessage());
        }
        Http::assertSentCount(2);
    }

    public function test_repeated_cursor_does_not_return_a_partial_account_list(): void
    {
        Http::fake([self::BASE.'me/accounts*' => Http::response($this->edge([$this->account('123')], 'repeated'))]);

        $this->expectException(InstagramApiException::class);
        $this->expectExceptionMessage('missing or repeated pagination cursors');
        app(InstagramApiClient::class)->ownedAccounts('test-token');
    }

    public function test_missing_cursor_does_not_silently_finish_a_partial_list(): void
    {
        Http::fake([self::BASE.'me/accounts*' => Http::response([
            'data' => [$this->account('123')], 'paging' => ['next' => 'https://untrusted.invalid/next'],
        ])]);

        $this->expectException(InstagramApiException::class);
        $this->expectExceptionMessage('missing or repeated pagination cursors');
        app(InstagramApiClient::class)->ownedAccounts('test-token');
    }

    public function test_owned_page_pagination_failure_is_not_ignored_after_an_account_was_found(): void
    {
        Http::fake([
            self::BASE.'me/accounts*' => Http::response($this->edge([])),
            self::BASE.'me/businesses*' => Http::response($this->edge([['id' => '101']])),
            self::BASE.'101/owned_pages*' => Http::sequence()
                ->push($this->edge([$this->account('123')], 'repeated'))
                ->push($this->edge([], 'repeated')),
        ]);

        $this->expectException(InstagramApiException::class);
        $this->expectExceptionMessage('missing or repeated pagination cursors');
        app(InstagramApiClient::class)->ownedAccounts('test-token');
    }

    public function test_page_cap_is_enforced_without_partial_results(): void
    {
        $page = 0;
        Http::fake([self::BASE.'me/accounts*' => function () use (&$page) {
            return Http::response($this->edge([], 'cursor_'.++$page));
        }]);

        try {
            app(InstagramApiClient::class)->ownedAccounts('test-token');
            $this->fail('Expected discovery page cap.');
        } catch (InstagramApiException $exception) {
            $this->assertStringContainsString('exceeded 20 pages', $exception->getMessage());
        }
        Http::assertSentCount(20);
    }

    public function test_malformed_response_is_not_mistaken_for_no_available_accounts(): void
    {
        Http::fake([self::BASE.'me/accounts*' => Http::response(['unexpected' => []])]);

        $this->expectException(InstagramApiException::class);
        $this->expectExceptionMessage('invalid account discovery response');
        app(InstagramApiClient::class)->ownedAccounts('test-token');
    }

    public function test_invalid_portfolio_id_cannot_change_request_path(): void
    {
        Http::fake([
            self::BASE.'me/accounts*' => Http::response($this->edge([])),
            self::BASE.'me/businesses*' => Http::response($this->edge([['id' => '../oauth/access_token']])),
        ]);

        $this->expectException(InstagramApiException::class);
        $this->expectExceptionMessage('invalid business portfolio ID');
        app(InstagramApiClient::class)->ownedAccounts('test-token');
    }
}
