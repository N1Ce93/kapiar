<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Models\ArticleKeywordHit;
use App\Models\InstagramAccount;
use App\Models\Keyword;
use App\Models\MonitoredSite;
use App\Models\TelegramChannel;
use App\Models\TelegramMessage;
use App\Models\TelegramMessageKeywordHit;
use App\Services\Reporting\MonthlyReportDataService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MonthlyReportDataServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_builds_grouped_monthly_data_with_unique_keyword_phrases(): void
    {
        $site = MonitoredSite::create([
            'name' => 'Main Site',
            'base_url' => 'https://example.com',
            'source_type' => 'html',
            'enabled' => true,
        ]);
        MonitoredSite::create([
            'name' => 'Empty Site',
            'base_url' => 'https://empty.example.com',
            'source_type' => 'html',
            'enabled' => true,
        ]);
        $alpha = Keyword::create(['phrase' => 'alpha']);
        $beta = Keyword::create(['phrase' => 'beta']);

        $newerArticle = Article::create([
            'monitored_site_id' => $site->id,
            'url' => 'https://example.com/newer',
            'title' => "  Newer\narticle  ",
            'published_at' => '2026-08-20 10:00:00',
        ]);
        ArticleKeywordHit::create(['article_id' => $newerArticle->id, 'keyword_id' => $beta->id, 'matched_text' => 'beta']);
        ArticleKeywordHit::create(['article_id' => $newerArticle->id, 'keyword_id' => $alpha->id, 'matched_text' => 'alpha']);

        $fallbackArticle = Article::create([
            'monitored_site_id' => $site->id,
            'url' => 'https://example.com/fallback',
            'discovered_at' => '2026-08-10 09:00:00',
        ]);
        ArticleKeywordHit::create(['article_id' => $fallbackArticle->id, 'keyword_id' => $alpha->id, 'matched_text' => 'alpha']);

        $outsideArticle = Article::create([
            'monitored_site_id' => $site->id,
            'url' => 'https://example.com/september',
            'published_at' => '2026-09-01 00:00:00',
        ]);
        ArticleKeywordHit::create(['article_id' => $outsideArticle->id, 'keyword_id' => $alpha->id, 'matched_text' => 'alpha']);

        $channel = TelegramChannel::create([
            'title' => 'Main Channel',
            'username' => 'main_channel',
            'url' => 'https://t.me/main_channel',
            'telegram_peer' => '@main_channel',
            'enabled' => true,
        ]);
        TelegramChannel::create([
            'title' => 'Empty Channel',
            'username' => 'empty_channel',
            'url' => 'https://t.me/empty_channel',
            'telegram_peer' => '@empty_channel',
            'enabled' => true,
        ]);
        $message = TelegramMessage::create([
            'telegram_channel_id' => $channel->id,
            'message_id' => 101,
            'text' => str_repeat('Длинный заголовок ', 10)."\nПолный текст",
            'url' => 'https://t.me/main_channel/101',
            'posted_at' => '2026-08-15 12:00:00',
        ]);
        TelegramMessageKeywordHit::create(['telegram_message_id' => $message->id, 'keyword_id' => $beta->id, 'matched_text' => 'beta']);
        TelegramMessageKeywordHit::create(['telegram_message_id' => $message->id, 'keyword_id' => $alpha->id, 'matched_text' => 'alpha']);

        $report = app(MonthlyReportDataService::class)->forPeriod(
            Carbon::parse('2026-08-01 00:00:00'),
            Carbon::parse('2026-09-01 00:00:00'),
        );

        $this->assertCount(1, $report['sites']);
        $this->assertSame('Main Site', $report['sites'][0]['name']);
        $this->assertCount(2, $report['sites'][0]['items']);
        $this->assertSame('Newer article', $report['sites'][0]['items'][0]['name']);
        $this->assertSame('alpha, beta', $report['sites'][0]['items'][0]['keywords']);
        $this->assertSame('https://example.com/fallback', $report['sites'][0]['items'][1]['name']);

        $this->assertCount(1, $report['telegram']);
        $this->assertSame('Main Channel', $report['telegram'][0]['name']);
        $this->assertCount(1, $report['telegram'][0]['items']);
        $this->assertSame(110, mb_strlen($report['telegram'][0]['items'][0]['name'], 'UTF-8'));
        $this->assertStringEndsWith('...', $report['telegram'][0]['items'][0]['name']);
        $this->assertSame('alpha, beta', $report['telegram'][0]['items'][0]['keywords']);
        $this->assertSame([], $report['instagram']);
    }

    public function test_instagram_groups_unique_posts_and_reels_and_preserves_historical_mentions(): void
    {
        Http::preventStrayRequests();
        $account = InstagramAccount::create([
            'username' => 'inform.zp', 'title' => 'Instagram News',
            'url' => 'https://www.instagram.com/inform.zp/', 'enabled' => false,
        ]);
        $alpha = Keyword::create(['phrase' => 'alpha', 'enabled' => false]);
        $samePhrase = Keyword::create(['phrase' => ' alpha ', 'enabled' => true]);
        $beta = Keyword::create(['phrase' => " beta\nword ", 'enabled' => true]);
        $newer = $account->posts()->create([
            'media_id' => 'newer', 'caption' => "  Новий пост\nпро лікарню  ", 'media_type' => 'IMAGE',
            'url' => 'https://www.instagram.com/p/newer/', 'posted_at' => '2026-12-20 10:00:00',
            'is_backfilled' => true, 'notified_at' => null,
        ]);
        foreach ([$beta, $samePhrase, $alpha] as $keyword) {
            $newer->hits()->create(['keyword_id' => $keyword->id, 'matched_text' => trim($keyword->phrase)]);
        }
        $reel = $account->posts()->create([
            'media_id' => 'reel', 'caption' => str_repeat('Текст підпису ', 20), 'media_type' => 'VIDEO',
            'url' => 'https://www.instagram.com/reel/reel/', 'posted_at' => '2026-12-10 09:00:00',
            'notified_at' => null,
        ]);
        $reel->hits()->create(['keyword_id' => $alpha->id, 'matched_text' => 'alpha']);
        $account->posts()->create([
            'media_id' => 'no_hit', 'caption' => 'Без збігів', 'url' => 'https://www.instagram.com/p/no_hit/',
            'posted_at' => '2026-12-15 12:00:00',
        ]);

        $report = app(MonthlyReportDataService::class)->forPeriod(
            Carbon::parse('2026-12-01 00:00:00'), Carbon::parse('2027-01-01 00:00:00'),
        );

        $this->assertCount(1, $report['instagram']);
        $group = $report['instagram'][0];
        $this->assertSame('Instagram News', $group['name']);
        $this->assertCount(2, $group['items']);
        $this->assertSame('Новий пост про лікарню', $group['items'][0]['name']);
        $this->assertSame('alpha, beta word', $group['items'][0]['keywords']);
        $this->assertSame($newer->url, $group['items'][0]['url']);
        $this->assertSame('2026-12-20 10:00:00', $group['items'][0]['date']->format('Y-m-d H:i:s'));
        $this->assertSame($reel->url, $group['items'][1]['url']);
        $this->assertSame(trim($reel->caption), $group['items'][1]['name']);
        $this->assertGreaterThan(110, mb_strlen($group['items'][1]['name'], 'UTF-8'));
        Http::assertNothingSent();
    }

    public function test_instagram_period_uses_publication_date_and_excludes_next_month_boundary(): void
    {
        config(['app.timezone' => 'Europe/Kyiv']);
        $account = InstagramAccount::create(['username' => 'boundary', 'url' => 'https://www.instagram.com/boundary/']);
        $keyword = Keyword::create(['phrase' => 'match']);
        $dates = [
            'before' => '2026-11-30 23:59:59',
            'first' => '2026-12-01 00:00:00',
            'last' => '2026-12-31 23:59:59',
            'next' => '2027-01-01 00:00:00',
            'after' => '2027-01-02 12:00:00',
        ];
        foreach ($dates as $id => $date) {
            $post = $account->posts()->create([
                'media_id' => $id, 'caption' => $id, 'url' => 'https://www.instagram.com/p/'.$id.'/',
                'posted_at' => $date, 'created_at' => '2027-02-01 12:00:00',
            ]);
            $post->hits()->create(['keyword_id' => $keyword->id, 'matched_text' => 'match']);
        }
        $empty = InstagramAccount::create(['username' => 'only_outside', 'url' => 'https://www.instagram.com/only_outside/']);
        $outside = $empty->posts()->create([
            'media_id' => 'outside', 'url' => 'https://www.instagram.com/p/outside/',
            'posted_at' => '2026-11-15 12:00:00', 'created_at' => '2026-12-15 12:00:00',
        ]);
        $outside->hits()->create(['keyword_id' => $keyword->id, 'matched_text' => 'match']);
        $start = Carbon::parse('2026-12-01 00:00:00', 'Europe/Kyiv');
        $end = Carbon::parse('2027-01-01 00:00:00', 'Europe/Kyiv');

        $report = app(MonthlyReportDataService::class)->forPeriod($start, $end);

        $this->assertCount(1, $report['instagram']);
        $this->assertSame('@boundary', $report['instagram'][0]['name']);
        $this->assertSame(['last', 'first'], array_column($report['instagram'][0]['items'], 'name'));
        $this->assertSame('Europe/Kyiv', $report['instagram'][0]['items'][0]['date']->timezoneName);
        $this->assertSame('2026-12-01 00:00:00', $start->format('Y-m-d H:i:s'));
        $this->assertSame('2027-01-01 00:00:00', $end->format('Y-m-d H:i:s'));
    }

    public function test_instagram_groups_sort_by_post_count_then_source_name_and_skip_empty_accounts(): void
    {
        $keyword = Keyword::create(['phrase' => 'match']);
        foreach (['Zeta' => 1, 'Main' => 2, 'Alpha' => 1, 'Empty' => 0] as $name => $count) {
            $account = InstagramAccount::create([
                'username' => strtolower($name), 'title' => $name, 'url' => 'https://www.instagram.com/'.strtolower($name).'/',
            ]);
            for ($i = 0; $i < $count; $i++) {
                $post = $account->posts()->create([
                    'media_id' => $name.$i, 'caption' => '   ',
                    'url' => 'https://www.instagram.com/p/'.$name.$i.'/', 'posted_at' => '2026-12-10 12:00:00',
                ]);
                $post->hits()->create(['keyword_id' => $keyword->id, 'matched_text' => 'match']);
            }
        }

        $report = app(MonthlyReportDataService::class)->forPeriod(
            Carbon::parse('2026-12-01 00:00:00'), Carbon::parse('2027-01-01 00:00:00'),
        );

        $this->assertSame(['Main', 'Alpha', 'Zeta'], array_column($report['instagram'], 'name'));
        $this->assertSame([2, 1, 1], array_map(fn (array $group): int => count($group['items']), $report['instagram']));
        $this->assertSame('Публикация #Main1', $report['instagram'][0]['items'][0]['name']);
    }

    public function test_report_with_no_mentions_always_contains_all_three_sections(): void
    {
        $report = app(MonthlyReportDataService::class)->forPeriod(
            Carbon::parse('2026-12-01 00:00:00'), Carbon::parse('2027-01-01 00:00:00'),
        );

        $this->assertSame(['sites' => [], 'telegram' => [], 'instagram' => []], $report);
    }
}
