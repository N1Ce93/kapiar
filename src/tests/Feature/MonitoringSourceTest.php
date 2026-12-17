<?php

namespace Tests\Feature;

use App\Jobs\AddMonitoringSource;
use App\Jobs\CheckTelegramChannelJob;
use App\Models\InstagramAccount;
use App\Models\InstagramConnection;
use App\Models\Keyword;
use App\Models\MonitoredSite;
use App\Models\TelegramChannel;
use App\Services\Monitoring\SourceHealthService;
use App\Services\Monitoring\TelegramChannelMonitorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class MonitoringSourceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_all_source_actions_require_site_access(): void
    {
        Queue::fake();
        $this->postJson('/sites/preview', ['base_url' => 'example.org'])->assertRedirect('/access');
        foreach (['sites', 'telegram', 'instagram'] as $section) {
            $this->postJson('/'.$section, ['address' => 'example'])->assertRedirect('/access');
            $this->deleteJson('/'.$section.'/1', ['confirm' => 1])->assertRedirect('/access');
        }
        $this->getJson('/source-additions/'.Str::uuid())->assertRedirect('/access');
        Queue::assertNothingPushed();
    }

    public function test_only_valid_new_sources_enter_their_respective_queues(): void
    {
        Queue::fake();
        $this->withSession(['site_access_granted' => true]);
        foreach (['localhost', '127.0.0.1', 'https://[::1]/', 'http://10.0.0.1/', 'ftp://example.com/', 'https://user@example.com', 'not a url'] as $url) {
            $this->postJson('/sites', ['address' => $url])->assertJsonValidationErrors('address');
        }
        $this->postJson('/telegram', ['address' => 'https://t.me/+invite'])->assertJsonValidationErrors('address');
        $this->postJson('/instagram', ['address' => 'https://instagram.com/reel/1/'])->assertJsonValidationErrors('address');
        Queue::assertNothingPushed();

        foreach ([
            ['sites', 'EXAMPLE.com/news', 'https://example.com/news/', 'sources'],
            ['telegram', 'https://t.me/Example', '@example', 'telegram'],
            ['instagram', 'https://www.instagram.com/Example/', '@example', 'instagram'],
        ] as [$type, $address, $alias, $queue]) {
            $options = $type === 'sites' ? ['source_type' => 'html', 'listing_url' => 'https://example.com/news', 'confirm' => 1] : [];
            $url = $this->postJson('/'.$type, compact('address') + $options)->assertAccepted()->json('status_url');
            $this->getJson($url)->assertJsonPath('state', 'pending');
            $duplicate = $this->postJson('/'.$type, ['address' => $alias] + $options);
            if ($type === 'sites') {
                $duplicate->assertJsonValidationErrors('address');
                $this->assertFalse(MonitoredSite::sole()->enabled);
            } else {
                $duplicate->assertConflict();
            }
            Queue::assertPushedOn($queue, AddMonitoringSource::class, fn ($job) => $job->type->value === $type);
        }
        Queue::assertPushed(AddMonitoringSource::class, 3);
        Http::assertNothingSent();
    }

    public function test_site_add_backfills_without_notifications_and_delete_requires_confirmation_and_an_idle_source(): void
    {
        $this->withSession(['site_access_granted' => true]);
        $this->get('/sites')->assertSee('Додати сайт')->assertSee('Перевірити сайт')->assertSee('Вручну');
        Http::fake([
            'example.com/feed/' => Http::response('<rss><channel><item><link>https://example.com/item</link><title>Новини</title></item></channel></rss>'),
            'example.com/item' => Http::response('<article>Текст статті</article>'),
            'example.com/*' => Http::response('<html><body>News</body></html>'),
        ]);

        $preview = $this->postJson('/sites/preview', ['base_url' => 'EXAMPLE.com'])->assertAccepted()->json('status_url');
        $settings = $this->getJson($preview)->assertJsonPath('state', 'preview')
            ->assertJsonPath('settings.source_type', 'rss')->assertJsonPath('settings.listing_url', null)
            ->assertJsonPath('articles.0.title', 'Новини')->assertJsonPath('text', 'Текст статті')->json('settings');
        $this->postJson('/sites', $settings)->assertJsonValidationErrors('confirm');
        $this->assertDatabaseCount('monitored_sites', 0);
        $this->assertDatabaseCount('articles', 0);

        $settings['name'] = 'Новини';
        $settings['content_selector'] = '.story';
        $status = $this->postJson('/sites', $settings + ['confirm' => true])->assertAccepted()->json('status_url');
        $this->getJson($status)->assertJsonPath('state', 'success');
        $site = MonitoredSite::sole();
        $this->assertTrue($site->enabled);
        $this->assertSame('.story', $site->content_selector);
        $this->assertSame('Новини', $site->name);
        $this->assertSame('https://example.com/feed/', $site->feed_url);
        $article = $site->articles()->sole();
        $this->assertTrue($article->is_backfilled);
        $this->assertNull($article->notified_at);
        $keyword = Keyword::create(['phrase' => 'Новини']);
        $article->hits()->create(['keyword_id' => $keyword->id, 'matched_text' => 'Новини']);
        $this->postJson('/sites', ['address' => 'https://example.com/', 'name' => 'Duplicate'])->assertJsonValidationErrors('address');
        $this->assertSame('Новини', $site->fresh()->name);
        $path = '/sites/'.$site->id;
        $this->get('/sites')->assertSee('data-delete-url="'.$path.'"', false);
        $this->deleteJson($path)->assertJsonValidationErrors('confirm');
        $health = app(SourceHealthService::class);
        $claim = $health->reserveCheck($site);
        $this->deleteJson($path, ['confirm' => true])->assertConflict();
        $this->assertModelExists($article);
        $health->releaseCheck($site, $claim);
        $this->post($path, ['_method' => 'DELETE', 'confirm' => '1'])->assertOk();
        $this->assertModelMissing($site);
        $this->assertModelMissing($article);
        $this->assertDatabaseCount('article_keyword_hits', 0);
        $this->assertModelExists($keyword);
    }

    public function test_failed_site_probe_can_be_repeated_and_does_not_save_the_source(): void
    {
        $this->withSession(['site_access_granted' => true]);
        Http::fake(['*' => Http::response('No news', 404)]);
        for ($i = 0; $i < 2; $i++) {
            $status = $this->postJson('/sites/preview', ['address' => 'example.org'])->assertAccepted()->json('status_url');
            $this->getJson($status)->assertJsonPath('state', 'error');
        }
        $this->assertDatabaseCount('monitored_sites', 0);
    }

    public function test_html_preview_and_recheck_use_the_edited_settings_and_limit_the_sample(): void
    {
        $this->withSession(['site_access_granted' => true]);
        $links = implode('', array_map(fn ($i) => "<a href='/news/$i'>Article $i</a>", range(1, 8)));
        Http::fake([
            'https://example.org/' => Http::response($links),
            'https://example.org/custom' => Http::response($links),
            'https://example.org/news/*' => Http::response('<article>Other <div class="copy">Selected text</div></article>'),
            '*' => Http::response('Not found', 404),
        ]);
        $url = $this->postJson('/sites/preview', ['base_url' => 'example.org'])->assertAccepted()->json('status_url');
        $settings = $this->getJson($url)->assertJsonPath('settings.source_type', 'html')
            ->assertJsonPath('count', 8)->assertJsonCount(5, 'articles')->json('settings');
        $homeRequests = fn () => Http::recorded(fn ($request) => $request->url() === 'https://example.org/')->count();
        $before = $homeRequests();
        $settings['listing_url'] = 'https://example.org/custom';
        $settings['article_url_pattern'] = '~^/news/[34]$~';
        $settings['content_selector'] = '.copy';
        $url = $this->postJson('/sites/preview', $settings)->assertAccepted()->json('status_url');
        $this->getJson($url)->assertJsonPath('state', 'preview')->assertJsonPath('count', 2)
            ->assertJsonPath('selector_fallback', false)
            ->assertJsonPath('articles.0.url', 'https://example.org/news/3')->assertJsonPath('text', 'Selected text');
        $url = $this->postJson('/sites/preview', ['content_selector' => '.missing'] + $settings)->assertAccepted()->json('status_url');
        $this->getJson($url)->assertJsonPath('selector_fallback', true);
        $this->assertDatabaseCount('monitored_sites', 0);
        $this->assertDatabaseCount('articles', 0);

        $this->postJson('/sites', $settings + ['confirm' => '1'])->assertAccepted();
        $this->assertDatabaseHas('monitored_sites', $settings);
        $this->assertDatabaseCount('articles', 2);
        $this->assertSame($before, $homeRequests());
    }

    public function test_manual_site_is_saved_without_detection_and_survives_a_failed_import(): void
    {
        $this->withSession(['site_access_granted' => true]);
        $feed = '<rss><channel><item><link>https://example.org/article</link></item></channel></rss>';
        Http::fake([
            'https://example.org/feed.xml?lang=uk' => Http::sequence()->push('Unavailable', 503)->push($feed)->push($feed),
            'https://example.org/article' => Http::response('<main><div class="content">Text</div></main>'),
        ]);
        $settings = [
            'base_url' => 'https://example.org/', 'name' => 'Manual', 'source_type' => 'rss',
            'feed_url' => 'https://example.org/feed.xml?lang=uk', 'content_selector' => 'main .content',
        ];
        $url = $this->postJson('/sites', $settings + ['confirm' => true])->assertAccepted()->json('status_url');
        $this->getJson($url)->assertJsonPath('state', 'warning');
        $this->assertDatabaseHas('monitored_sites', $settings + ['enabled' => false, 'check_claim_token' => null]);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->url() === $settings['feed_url']);

        $site = MonitoredSite::sole();
        $this->postJson('/sites/'.$site->id.'/recover')->assertOk();
        $this->assertTrue($site->fresh()->enabled);
        $this->assertTrue($site->articles()->sole()->is_backfilled);
        $this->assertNull($site->articles()->sole()->notified_at);
    }

    public function test_invalid_or_incompatible_settings_are_rejected_before_dispatch(): void
    {
        Queue::fake();
        $this->withSession(['site_access_granted' => true]);
        $html = ['base_url' => 'example.org', 'source_type' => 'html', 'listing_url' => 'https://example.org/news', 'confirm' => 1];
        foreach (['/sites', '/sites/preview'] as $endpoint) {
            foreach (['article_url_pattern' => '[', 'content_selector' => '[', 'listing_url' => 'http://127.0.0.1/', 'feed_url' => 'https://example.org/feed'] as $field => $bad) {
                $this->postJson($endpoint, [$field => $bad] + $html)->assertJsonValidationErrors($field);
            }
            $this->postJson($endpoint, ['source_type' => 'rss', 'article_url_pattern' => '~news~'] + $html)
                ->assertJsonValidationErrors(['feed_url', 'listing_url', 'article_url_pattern']);
        }
        Queue::assertNothingPushed();
        Http::assertNothingSent();
        $this->assertDatabaseCount('monitored_sites', 0);
    }

    public function test_stale_jobs_cannot_recreate_deleted_sources(): void
    {
        Queue::fake();
        $this->withSession(['site_access_granted' => true]);
        Http::fake(['example.org/*' => Http::response('<a href="/news/story">News</a>')]);
        $this->postJson('/sites', [
            'base_url' => 'example.org', 'confirm' => 1,
            'source_type' => 'html', 'listing_url' => 'https://example.org/section',
        ])->assertAccepted();
        Http::assertNothingSent();
        $job = Queue::pushed(AddMonitoringSource::class)->sole();
        app()->call([$job, 'handle']);
        $site = MonitoredSite::sole();
        $this->assertSame('html', $site->source_type);
        Http::assertNotSent(fn ($request) => ! str_starts_with($request->url(), 'https://example.org/section'));
        $this->deleteJson('/sites/'.$site->id, ['confirm' => true])->assertOk();
        app()->call([$job, 'handle']);
        $this->assertDatabaseCount('monitored_sites', 0);
    }

    public function test_telegram_respects_session_lock_and_deletes_only_the_selected_history(): void
    {
        $this->withSession(['site_access_granted' => true]);
        $session = Cache::lock(CheckTelegramChannelJob::SESSION_LOCK_KEY, 30);
        $session->get();
        $url = $this->postJson('/telegram', ['address' => '@example'])->assertAccepted()->json('status_url');
        $this->getJson($url)->assertJsonPath('state', 'error')->assertSeeText('Telegram');
        $this->assertDatabaseCount('telegram_channels', 0);
        $session->release();

        $client = \Mockery::mock();
        $client->expects('getInfo')->with('@example')->andReturn(['type' => 'channel', 'Chat' => ['title' => 'Example']]);
        $client->messages = \Mockery::mock();
        $client->messages->expects('getHistory')->andReturn(['messages' => [[
            '_' => 'message', 'id' => 7, 'message' => 'old', 'date' => now()->subYear()->timestamp,
        ]]]);
        $monitor = $this->partialMock(TelegramChannelMonitorService::class);
        $monitor->shouldAllowMockingProtectedMethods()->shouldReceive('authenticatedClient')->andReturn($client);
        $url = $this->postJson('/telegram', ['address' => 't.me/Example'])->assertAccepted()->json('status_url');
        $this->getJson($url)->assertJsonPath('state', 'success');
        $channel = TelegramChannel::sole();
        $this->assertSame(7, $channel->last_message_id);
        $message = $channel->messages()->sole();
        $this->assertTrue($message->is_backfilled);
        $this->assertNull($message->notified_at);
        $other = TelegramChannel::create(['username' => 'other', 'url' => 'https://t.me/other']);
        $message->hits()->create(['keyword_id' => Keyword::create(['phrase' => 'old'])->id, 'matched_text' => 'old']);
        $this->get('/telegram')->assertSee('Додати канал')->assertSee('Видалити Example');
        $this->deleteJson('/telegram/'.$channel->id, ['confirm' => true])->assertOk();
        $this->assertModelMissing($channel);
        $this->assertModelMissing($message);
        $this->assertDatabaseCount('telegram_message_keyword_hits', 0);
        $this->assertModelExists($other);
    }

    public function test_instagram_initializes_and_deletes_posts_and_hits_but_keeps_connection(): void
    {
        $this->withSession(['site_access_granted' => true]);
        $connection = InstagramConnection::create(['id' => 1, 'instagram_user_id' => '123', 'access_token' => 'test']);
        Keyword::create(['phrase' => 'Новини', 'enabled' => true]);
        Http::fake(['graph.facebook.com/*' => Http::response(['business_discovery' => [
            'id' => '456', 'name' => 'Example', 'media' => ['data' => [[
                'id' => '789', 'timestamp' => now()->subDay()->toIso8601String(),
                'caption' => 'Новини', 'permalink' => 'https://www.instagram.com/p/789/',
            ]]],
        ]])]);
        $url = $this->postJson('/instagram', ['address' => '@Example'])->assertAccepted()->json('status_url');
        $this->getJson($url)->assertJsonPath('state', 'success');
        $account = InstagramAccount::sole();
        $this->assertSame('example', $account->username);
        $this->assertNotNull($account->initialized_at);
        $this->assertNull($account->posts()->sole()->notified_at);
        $this->assertDatabaseCount('instagram_post_keyword_hits', 1);
        Http::assertSentCount(1);
        $this->get('/instagram')->assertSee('Додати акаунт')->assertSee('Видалити Example');
        $lock = Cache::lock('instagram:account:'.$account->id, 60);
        $lock->get();
        $this->deleteJson('/instagram/'.$account->id, ['confirm' => true])->assertConflict();
        $lock->release();
        $this->deleteJson('/instagram/'.$account->id, ['confirm' => true])->assertOk();
        $this->assertModelMissing($account);
        $this->assertDatabaseCount('instagram_posts', 0);
        $this->assertDatabaseCount('instagram_post_keyword_hits', 0);
        $this->assertModelExists($connection);
    }
}
