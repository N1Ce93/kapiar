<?php

namespace Tests\Feature;

use App\Jobs\CheckInstagramAccountJob;
use App\Models\InstagramAccount;
use App\Models\InstagramConnection;
use App\Models\InstagramPost;
use App\Models\Keyword;
use App\Services\Monitoring\InstagramApiClient;
use App\Services\Monitoring\InstagramApiException;
use App\Services\Monitoring\InstagramMonitoringState;
use App\Services\Monitoring\InstagramMonitorService;
use App\Services\Monitoring\SourceHealthService;
use Database\Seeders\InstagramAccountsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class InstagramMonitoringTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-08 12:00:00');
        Cache::flush();
        config([
            'services.instagram.monitoring_enabled' => true,
            'services.instagram.requests_per_hour' => 120,
            'services.telegram.bot_token' => 'test-token',
            'services.telegram.chat_id' => '123',
        ]);
        Http::preventStrayRequests();
        InstagramConnection::create([
            'id' => 1, 'instagram_user_id' => '12345', 'username' => 'owner',
            'access_token' => 'secret-token', 'expires_at' => now()->addDays(60),
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function account(bool $initialized = false): InstagramAccount
    {
        return InstagramAccount::create([
            'username' => 'inform.zp', 'url' => 'https://www.instagram.com/inform.zp/',
            'initialized_at' => $initialized ? now()->subHour() : null,
            'last_media_at' => $initialized ? now()->subHour() : null,
        ]);
    }

    private function media(string $id, string $date = '2026-12-08T11:30:00+02:00', string $caption = 'Новини лікарня', string $type = 'IMAGE'): array
    {
        return ['id' => $id, 'caption' => $caption, 'media_type' => $type, 'permalink' => 'https://www.instagram.com/p/'.$id.'/', 'timestamp' => $date];
    }

    private function profile(array $items, ?string $after = null): array
    {
        return ['business_discovery' => [
            'id' => '999', 'username' => 'inform.zp', 'name' => 'Inform',
            'media' => ['data' => $items, 'paging' => $after ? ['cursors' => ['after' => $after]] : []],
        ]];
    }

    private function fake(array $profile): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response($profile),
            'api.telegram.org/*' => Http::response(['ok' => true]),
        ]);
    }

    public function test_first_check_saves_and_analyzes_without_notifying(): void
    {
        Keyword::create(['phrase' => 'лікарня', 'enabled' => true]);
        $account = $this->account();
        $this->fake($this->profile([$this->media('one')]));
        $stats = app(InstagramMonitorService::class)->ingest($account);
        $this->assertSame(1, $stats['hits']);
        $this->assertSame(0, $stats['sent']);
        $this->assertTrue(InstagramPost::first()->is_backfilled);
        $this->assertNotNull($account->fresh()->initialized_at);
        Http::assertSentCount(1);
    }

    public function test_new_posts_and_reels_notify_once_using_only_captions(): void
    {
        Keyword::create(['phrase' => 'лікарня', 'enabled' => true]);
        Keyword::create(['phrase' => 'Новини', 'enabled' => false]);
        $account = $this->account(true);
        $this->fake($this->profile([$this->media('one'), $this->media('reel', type: 'VIDEO'), $this->media('empty', caption: '')]));
        $first = app(InstagramMonitorService::class)->ingest($account);
        $second = app(InstagramMonitorService::class)->ingest($account->fresh());
        $this->assertSame(2, $first['sent']);
        $this->assertSame(0, $second['sent']);
        $this->assertSame(3, InstagramPost::count());
        $this->assertSame(2, DB::table('instagram_post_keyword_hits')->count());
        Http::assertSent(fn ($request) => str_contains($request->url(), 'api.telegram.org') && str_contains($request['text'], 'Instagram'));
    }

    public function test_paginates_without_next_url_and_does_not_stop_at_pinned_old_post(): void
    {
        $account = $this->account(true);
        Http::fake(['graph.facebook.com/*' => Http::sequence()
            ->push($this->profile([$this->media('pinned', '2026-10-01T10:00:00+03:00'), $this->media('one')], 'cursor_1'))
            ->push($this->profile([$this->media('two', '2026-12-08T11:10:00+02:00')], 'cursor_2'))
            ->push($this->profile([$this->media('old', '2026-12-01T11:10:00+02:00')]))]);
        app(InstagramMonitorService::class)->ingest($account);
        $this->assertSame(2, InstagramPost::count());
        Http::assertSent(fn ($request) => str_contains($request['fields'], '.after(cursor_1)'));
        Http::assertSentCount(3);
    }

    public function test_same_timestamp_different_media_are_not_lost(): void
    {
        $account = $this->account(true);
        Http::fake(['graph.facebook.com/*' => Http::sequence()
            ->push($this->profile([$this->media('one')]))
            ->push($this->profile([$this->media('one'), $this->media('two')]))]);
        app(InstagramMonitorService::class)->ingest($account);
        app(InstagramMonitorService::class)->ingest($account->fresh());
        $this->assertSame(2, InstagramPost::count());
    }

    public function test_page_failure_does_not_advance_checkpoint_or_persist_partial_results(): void
    {
        $account = $this->account(true);
        $checkpoint = $account->last_media_at->toDateTimeString();
        Http::fake(['graph.facebook.com/*' => Http::sequence()
            ->push($this->profile([$this->media('one')], 'cursor_1'))
            ->push(['error' => ['code' => 4]], 429)]);
        try {
            app(InstagramMonitorService::class)->ingest($account);
            $this->fail('Expected quota error.');
        } catch (InstagramApiException $exception) {
            $this->assertTrue($exception->rateLimited);
        }
        $this->assertSame(0, InstagramPost::count());
        $this->assertSame($checkpoint, $account->fresh()->last_media_at->toDateTimeString());
    }

    public function test_failed_telegram_notification_is_retried_without_losing_post(): void
    {
        Keyword::create(['phrase' => 'лікарня', 'enabled' => true]);
        $account = $this->account(true);
        Http::fake([
            'graph.facebook.com/*' => Http::response($this->profile([$this->media('one')])),
            'api.telegram.org/*' => Http::sequence()->push(['ok' => false], 500)->push(['ok' => true]),
        ]);
        try {
            app(InstagramMonitorService::class)->ingest($account);
            $this->fail('Expected Telegram error.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('could not be sent', $exception->getMessage());
        }
        $this->assertNull(InstagramPost::first()->notified_at);
        $stats = app(InstagramMonitorService::class)->ingest($account->fresh());
        $this->assertSame(1, $stats['sent']);
        $this->assertSame(1, InstagramPost::count());
        $this->assertNotNull(InstagramPost::first()->notified_at);
    }

    public function test_invalid_or_personal_source_is_not_saved_by_add_command(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['code' => 100]], 400)]);
        $this->artisan('instagram-accounts:add', ['account' => '@personal'])->assertFailed();
        $this->assertSame(0, InstagramAccount::count());
    }

    public function test_add_initializes_without_notifying_and_does_not_duplicate(): void
    {
        Keyword::create(['phrase' => 'лікарня', 'enabled' => true]);
        $this->fake($this->profile([$this->media('one')]));
        $this->artisan('instagram-accounts:add', ['account' => 'https://www.instagram.com/inform.zp/'])->assertSuccessful();
        $this->artisan('instagram-accounts:add', ['account' => '@inform.zp'])->assertSuccessful();
        $this->assertSame(1, InstagramAccount::count());
        $this->assertSame(1, InstagramPost::count());
        $this->assertNull(InstagramPost::first()->notified_at);
        $this->assertEquals(now()->addMinutes(30), InstagramAccount::first()->next_check_at);
    }

    public function test_dispatches_only_due_enabled_unclaimed_sources_to_separate_queue(): void
    {
        Queue::fake();
        $due = $this->account(true);
        InstagramAccount::create(['username' => 'later', 'url' => 'https://instagram.com/later/', 'next_check_at' => now()->addMinute()]);
        InstagramAccount::create(['username' => 'disabled', 'url' => 'https://instagram.com/disabled/', 'enabled' => false]);
        $this->artisan('instagram-accounts:dispatch-checks')->assertSuccessful();
        $this->artisan('instagram-accounts:dispatch-checks')->assertSuccessful();
        Queue::assertPushed(CheckInstagramAccountJob::class, 1);
        Queue::assertPushed(CheckInstagramAccountJob::class, fn ($job) => $job->accountId === $due->id && $job->queue === 'instagram');
        $this->assertNotNull($due->fresh()->check_claim_token);
        Http::assertNothingSent();
    }

    public function test_successful_job_schedules_thirty_minutes_and_releases_claim(): void
    {
        $account = $this->account();
        $claim = app(SourceHealthService::class)->reserveCheck($account);
        $this->fake($this->profile([$this->media('one')]));
        app()->call([new CheckInstagramAccountJob($account->id, $claim), 'handle']);
        $this->assertEquals(now()->addMinutes(30), $account->fresh()->next_check_at);
        $this->assertNull($account->fresh()->check_claim_token);
    }

    public function test_stale_job_makes_no_api_calls(): void
    {
        $account = $this->account();
        $account->update(['check_claim_token' => 'new-claim', 'check_pending_at' => now()]);
        app()->call([new CheckInstagramAccountJob($account->id, 'old-claim'), 'handle']);
        Http::assertNothingSent();
        $this->assertSame('new-claim', $account->fresh()->check_claim_token);
    }

    public function test_auth_error_pauses_connection_not_sources_and_notifies_only_once(): void
    {
        $account = $this->account(true);
        $claim = app(SourceHealthService::class)->reserveCheck($account);
        Http::fake([
            'graph.facebook.com/*' => Http::response(['error' => ['code' => 190, 'message' => 'secret-token']], 400),
            'api.telegram.org/*' => Http::response(['ok' => true]),
        ]);
        app()->call([new CheckInstagramAccountJob($account->id, $claim), 'handle']);
        $this->assertNotNull(InstagramConnection::find(1)->paused_at);
        $this->assertTrue($account->fresh()->enabled);
        $this->assertSame(0, $account->fresh()->consecutive_failures);
        $this->assertNull($account->fresh()->check_claim_token);
        app(InstagramMonitoringState::class)->handle(new InstagramApiException('Expired', authentication: true));
        Http::assertSentCount(2);
        $this->assertStringNotContainsString('secret-token', InstagramConnection::find(1)->last_error);
    }

    public function test_rate_limit_defers_all_sources_without_incrementing_failures(): void
    {
        $account = $this->account(true);
        $claim = app(SourceHealthService::class)->reserveCheck($account);
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['code' => 4]], 429, ['Retry-After' => '120'])]);
        app()->call([new CheckInstagramAccountJob($account->id, $claim), 'handle']);
        $this->assertEquals(now()->addSeconds(120), InstagramConnection::find(1)->rate_limited_until);
        $this->assertSame(0, $account->fresh()->consecutive_failures);
        Queue::fake();
        $this->artisan('instagram-accounts:dispatch-checks')->assertSuccessful();
        Queue::assertNothingPushed();
    }

    public function test_shared_local_request_budget_is_enforced(): void
    {
        config(['services.instagram.requests_per_hour' => 1]);
        $this->fake($this->profile([]));
        app(InstagramApiClient::class)->discover('inform.zp');
        $this->expectException(InstagramApiException::class);
        app(InstagramApiClient::class)->discover('tvmtmonline');
    }

    public function test_reported_high_meta_usage_pauses_following_requests(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response($this->profile([]), 200, ['X-App-Usage' => '{"call_count":91,"total_time":10,"total_cputime":20}'])]);
        app(InstagramApiClient::class)->discover('inform.zp');
        $this->assertTrue(InstagramConnection::find(1)->rate_limited_until->isFuture());
        try {
            app(InstagramApiClient::class)->discover('tvmtmonline');
            $this->fail('Expected cooldown.');
        } catch (InstagramApiException $exception) {
            $this->assertTrue($exception->rateLimited);
        }
        Http::assertSentCount(1);
    }

    public function test_expired_token_prevents_dispatch_without_api_calls(): void
    {
        Queue::fake();
        $account = $this->account(true);
        InstagramConnection::find(1)->update(['expires_at' => now()->subMinute()]);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        $this->artisan('instagram-accounts:dispatch-checks')->assertSuccessful();
        Queue::assertNothingPushed();
        $this->assertNotNull(InstagramConnection::find(1)->paused_at);
        $this->assertSame(0, $account->fresh()->consecutive_failures);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'graph.facebook.com'));
    }

    public function test_repeated_cursor_fails_without_persisting_partial_results(): void
    {
        $account = $this->account(true);
        $this->fake($this->profile([$this->media('one')], 'same_cursor'));
        try {
            app(InstagramMonitorService::class)->ingest($account);
            $this->fail('Expected pagination error.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('repeated a cursor', $exception->getMessage());
        }
        $this->assertSame(0, InstagramPost::count());
        $this->assertEquals(now()->subHour(), $account->fresh()->last_media_at);
    }

    public function test_safety_page_cap_does_not_move_checkpoint(): void
    {
        $account = $this->account(true);
        $page = 0;
        Http::fake(['graph.facebook.com/*' => function () use (&$page) {
            $page++;

            return Http::response($this->profile([$this->media('post'.$page)], 'cursor_'.$page));
        }]);
        try {
            app(InstagramMonitorService::class)->ingest($account);
            $this->fail('Expected pagination cap.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('1000', $exception->getMessage());
        }
        $this->assertSame(0, InstagramPost::count());
        $this->assertEquals(now()->subHour(), $account->fresh()->last_media_at);
        Http::assertSentCount(40);
    }

    public function test_ordinary_profile_failure_uses_source_backoff_not_global_pause(): void
    {
        $account = $this->account(true);
        $claim = app(SourceHealthService::class)->reserveCheck($account);
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['code' => 100]], 400)]);
        app()->call([new CheckInstagramAccountJob($account->id, $claim), 'handle']);
        $this->assertSame(1, $account->fresh()->consecutive_failures);
        $this->assertEquals(now()->addMinutes(30), $account->fresh()->next_check_at);
        $this->assertNull(InstagramConnection::find(1)->paused_at);
        $this->assertNull($account->fresh()->check_claim_token);
    }

    public function test_transport_exception_does_not_leak_request_url_or_token(): void
    {
        Http::fake(['graph.facebook.com/*' => fn () => throw new ConnectionException('https://graph.facebook.com?access_token=secret-token')]);
        try {
            app(InstagramApiClient::class)->discover('inform.zp');
            $this->fail('Expected connection error.');
        } catch (InstagramApiException $exception) {
            $this->assertStringNotContainsString('secret-token', $exception->getMessage());
            $this->assertStringContainsString('Could not connect', $exception->getMessage());
        }
    }

    public function test_statistics_are_protected_and_count_unique_posts_with_period_filters(): void
    {
        $this->get('/instagram')->assertRedirect('/access');
        $account = $this->account(true);
        Keyword::create(['phrase' => 'лікарня', 'enabled' => true]);
        Keyword::create(['phrase' => 'Новини', 'enabled' => true]);
        $this->fake($this->profile([$this->media('one')]));
        app(InstagramMonitorService::class)->ingest($account);
        $response = $this->withSession(['site_access_granted' => true])->get('/instagram?month=2026-12&from_day=8&to_day=8');
        $response->assertOk()->assertViewHas('totalMentions', 1)->assertSee('Instagram')->assertDontSee('secret-token');
        $this->get('/instagram/'.$account->id.'/posts?month=2026-12')->assertOk()->assertJsonPath('total', 1);
        $this->get('/instagram?month=2026-12&from_day=1&to_day=7')->assertViewHas('totalMentions', 0);
    }

    public function test_token_is_encrypted_and_excluded_from_serialization(): void
    {
        $this->assertNotSame('secret-token', DB::table('instagram_connections')->value('access_token'));
        $this->assertSame('secret-token', InstagramConnection::find(1)->access_token);
        $this->assertArrayNotHasKey('access_token', InstagramConnection::find(1)->toArray());
    }

    public function test_disable_enable_delete_and_seed_do_not_restore_disabled_source(): void
    {
        $account = $this->account(true);
        $this->artisan('instagram-accounts:manage', ['action' => 'disable', 'account' => '@inform.zp'])->assertSuccessful();
        $this->seed(InstagramAccountsSeeder::class);
        $this->assertFalse($account->fresh()->enabled);
        $this->artisan('instagram-accounts:manage', ['action' => 'enable', 'account' => $account->id])->assertSuccessful();
        $this->assertTrue($account->fresh()->enabled);
        $this->artisan('instagram-accounts:manage', ['action' => 'delete', 'account' => '@inform.zp', '--force' => true])->assertSuccessful();
        $this->assertNull($account->fresh());
    }
}
