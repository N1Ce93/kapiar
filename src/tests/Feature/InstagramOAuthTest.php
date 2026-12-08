<?php

namespace Tests\Feature;

use App\Models\InstagramConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class InstagramOAuthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config([
            'services.instagram.client_id' => 'app-id',
            'services.instagram.client_secret' => 'app-secret',
            'services.instagram.redirect_uri' => 'https://monitor.example.com/instagram/oauth/callback',
            'services.instagram.user_id' => null,
            'services.instagram.scopes' => 'instagram_basic,instagram_manage_insights,pages_read_engagement,pages_show_list,business_management',
        ]);
        Http::preventStrayRequests();
    }

    public function test_connect_requires_access_and_starts_oauth_with_state(): void
    {
        $this->post('/instagram/connect')->assertRedirect('/access');
        $response = $this->withSession(['site_access_granted' => true])->post('/instagram/connect');
        $response->assertRedirect();
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->assertSame('app-id', $query['client_id']);
        $this->assertSame('https://monitor.example.com/instagram/oauth/callback', $query['redirect_uri']);
        $this->assertSame(session('instagram_oauth.state'), $query['state']);
        $this->assertStringContainsString('instagram_manage_insights', $query['scope']);
        $this->assertStringContainsString('business_management', $query['scope']);
        $this->assertSame('rerequest', $query['auth_type']);
        $this->assertArrayNotHasKey('client_secret', $query);
    }

    public function test_wrong_expired_or_replayed_state_is_rejected_without_api_calls(): void
    {
        $this->withSession(['site_access_granted' => true, 'instagram_oauth' => ['state' => 'correct', 'expires' => now()->addMinutes(10)->timestamp]])
            ->get('/instagram/oauth/callback?state=wrong&code=code')->assertForbidden();
        $this->withSession(['instagram_oauth' => ['state' => 'correct', 'expires' => now()->subMinute()->timestamp]])
            ->get('/instagram/oauth/callback?state=correct&code=code')->assertForbidden();
        $this->get('/instagram/oauth/callback?state=correct&code=code')->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_authorization_denial_does_not_replace_existing_connection(): void
    {
        $this->withSession(['site_access_granted' => true, 'instagram_oauth' => ['state' => 'correct', 'expires' => now()->addMinutes(10)->timestamp]])
            ->get('/instagram/oauth/callback?state=correct&error=access_denied')->assertRedirect('/instagram')->assertSessionHas('instagram_error');
        $this->assertSame(0, InstagramConnection::count());
        Http::assertNothingSent();
    }

    public function test_successful_callback_exchanges_token_and_stores_connection_encrypted(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::sequence()
            ->push(['access_token' => 'short-token'])
            ->push(['access_token' => 'long-token', 'expires_in' => 5184000])
            ->push(['data' => [['instagram_business_account' => ['id' => '123', 'username' => 'owner']]]])]);
        $response = $this->withSession(['site_access_granted' => true, 'instagram_oauth' => ['state' => 'correct', 'expires' => now()->addMinutes(10)->timestamp]])
            ->get('/instagram/oauth/callback?state=correct&code=code');
        $response->assertRedirect('/instagram')->assertSessionHas('instagram_success');
        $connection = InstagramConnection::find(1);
        $this->assertSame('123', $connection->instagram_user_id);
        $this->assertSame('long-token', $connection->access_token);
        $this->assertNull($connection->paused_at);
        $this->assertTrue($connection->expires_at->isFuture());
        $this->get('/instagram/oauth/callback?state=correct&code=code')->assertForbidden();
        Http::assertSentCount(3);
    }

    public function test_multiple_accounts_require_selection_in_server_configuration(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::sequence()
            ->push(['access_token' => 'short-token'])
            ->push(['access_token' => 'long-token', 'expires_in' => 5184000])
            ->push(['data' => [
                ['instagram_business_account' => ['id' => '123', 'username' => 'first']],
                ['instagram_business_account' => ['id' => '456', 'username' => 'second']],
            ]])]);
        $this->withSession(['site_access_granted' => true, 'instagram_oauth' => ['state' => 'correct', 'expires' => now()->addMinutes(10)->timestamp]])
            ->get('/instagram/oauth/callback?state=correct&code=code')->assertSessionHas('instagram_error');
        $this->assertSame(0, InstagramConnection::count());
    }

    public function test_api_error_never_flashes_meta_response_secrets(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['code' => 190, 'message' => 'app-secret long-token']], 400)]);
        $this->withSession(['site_access_granted' => true, 'instagram_oauth' => ['state' => 'correct', 'expires' => now()->addMinutes(10)->timestamp]])
            ->get('/instagram/oauth/callback?state=correct&code=code')->assertSessionHas('instagram_error');
        $this->assertStringNotContainsString('app-secret', session('instagram_error'));
        $this->assertStringNotContainsString('long-token', session('instagram_error'));
    }

    public function test_configured_account_can_be_selected_and_clears_old_pause(): void
    {
        config(['services.instagram.user_id' => '456']);
        InstagramConnection::create([
            'id' => 1, 'instagram_user_id' => 'old-id', 'access_token' => 'old-token',
            'paused_at' => now(), 'last_error' => 'expired', 'rate_limited_until' => now()->addHour(),
        ]);
        Http::fake(['graph.facebook.com/*' => Http::sequence()
            ->push(['access_token' => 'short-token'])
            ->push(['access_token' => 'long-token', 'expires_in' => 5184000])
            ->push(['data' => [
                ['instagram_business_account' => ['id' => '123', 'username' => 'first']],
                ['instagram_business_account' => ['id' => '456', 'username' => 'second']],
            ]])]);
        $this->withSession(['site_access_granted' => true, 'instagram_oauth' => ['state' => 'correct', 'expires' => now()->addMinutes(10)->timestamp]])
            ->get('/instagram/oauth/callback?state=correct&code=code')->assertSessionHas('instagram_success');
        $connection = InstagramConnection::find(1);
        $this->assertSame('456', $connection->instagram_user_id);
        $this->assertNull($connection->paused_at);
        $this->assertNull($connection->last_error);
        $this->assertNull($connection->rate_limited_until);
        $this->assertSame(1, InstagramConnection::count());
    }

    public function test_callback_connects_account_found_only_through_business_portfolio(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::sequence()
            ->push(['access_token' => 'short-token'])
            ->push(['access_token' => 'long-token', 'expires_in' => 5184000])
            ->push(['data' => []])
            ->push(['data' => [['id' => '101']]])
            ->push(['data' => [['id' => '999', 'instagram_business_account' => ['id' => '123', 'username' => 'portfolio_owner']]]])]);

        $this->withSession(['site_access_granted' => true, 'instagram_oauth' => ['state' => 'correct', 'expires' => now()->addMinutes(10)->timestamp]])
            ->get('/instagram/oauth/callback?state=correct&code=code')->assertSessionHas('instagram_success');

        $connection = InstagramConnection::find(1);
        $this->assertSame('123', $connection->instagram_user_id);
        $this->assertSame('portfolio_owner', $connection->username);
        $this->assertSame('long-token', $connection->access_token);
        Http::assertSentCount(5);
    }

    public function test_configured_account_is_selected_from_multiple_portfolio_accounts(): void
    {
        config(['services.instagram.user_id' => '456']);
        Http::fake(['graph.facebook.com/*' => Http::sequence()
            ->push(['access_token' => 'short-token'])
            ->push(['access_token' => 'long-token', 'expires_in' => 5184000])
            ->push(['data' => []])
            ->push(['data' => [['id' => '101']]])
            ->push(['data' => [
                ['instagram_business_account' => ['id' => '123', 'username' => 'first']],
                ['instagram_business_account' => ['id' => '456', 'username' => 'second']],
            ]])]);

        $this->withSession(['site_access_granted' => true, 'instagram_oauth' => ['state' => 'correct', 'expires' => now()->addMinutes(10)->timestamp]])
            ->get('/instagram/oauth/callback?state=correct&code=code')->assertSessionHas('instagram_success');

        $this->assertSame('456', InstagramConnection::find(1)->instagram_user_id);
        $this->assertSame('second', InstagramConnection::find(1)->username);
    }

    public function test_no_accounts_message_explains_discovery_and_does_not_claim_account_type_is_wrong(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::sequence()
            ->push(['access_token' => 'short-token'])
            ->push(['access_token' => 'long-token', 'expires_in' => 5184000])
            ->push(['data' => []])
            ->push(['data' => []])]);

        $this->withSession(['site_access_granted' => true, 'instagram_oauth' => ['state' => 'correct', 'expires' => now()->addMinutes(10)->timestamp]])
            ->get('/instagram/oauth/callback?state=correct&code=code')->assertSessionHas('instagram_error');

        $this->assertStringContainsString('business_management', session('instagram_error'));
        $this->assertStringContainsString('Meta не повернула', session('instagram_error'));
        $this->assertSame(0, InstagramConnection::count());
    }

    public function test_wrong_selected_id_still_displays_available_accounts(): void
    {
        config(['services.instagram.user_id' => '999']);
        Http::fake(['graph.facebook.com/*' => Http::sequence()
            ->push(['access_token' => 'short-token'])
            ->push(['access_token' => 'long-token', 'expires_in' => 5184000])
            ->push(['data' => [['instagram_business_account' => ['id' => '123', 'username' => 'owner']]]])]);

        $this->withSession(['site_access_granted' => true, 'instagram_oauth' => ['state' => 'correct', 'expires' => now()->addMinutes(10)->timestamp]])
            ->get('/instagram/oauth/callback?state=correct&code=code')->assertSessionHas('instagram_error');

        $this->assertStringContainsString('INSTAGRAM_USER_ID', session('instagram_error'));
        $this->assertStringContainsString('@owner (123)', session('instagram_error'));
        $this->assertSame(0, InstagramConnection::count());
    }

    public function test_failed_portfolio_discovery_preserves_existing_connection_and_hides_remote_secrets(): void
    {
        InstagramConnection::create([
            'id' => 1, 'instagram_user_id' => 'existing', 'access_token' => 'existing-token',
        ]);
        Http::fake(['graph.facebook.com/*' => Http::sequence()
            ->push(['access_token' => 'short-token'])
            ->push(['access_token' => 'long-token', 'expires_in' => 5184000])
            ->push(['data' => []])
            ->push(['data' => [['id' => '101'], ['id' => '202']]])
            ->push(['data' => [['instagram_business_account' => ['id' => '123', 'username' => 'partial']]]])
            ->push(['error' => ['code' => 200, 'message' => 'app-secret long-token']], 403)]);

        $this->withSession(['site_access_granted' => true, 'instagram_oauth' => ['state' => 'correct', 'expires' => now()->addMinutes(10)->timestamp]])
            ->get('/instagram/oauth/callback?state=correct&code=code')->assertSessionHas('instagram_error');

        $this->assertSame('existing', InstagramConnection::find(1)->instagram_user_id);
        $this->assertSame('existing-token', InstagramConnection::find(1)->access_token);
        $this->assertStringNotContainsString('app-secret', session('instagram_error'));
        $this->assertStringNotContainsString('long-token', session('instagram_error'));
    }
}
