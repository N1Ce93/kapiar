<?php

namespace App\Services\Monitoring;

use App\Models\InstagramAccount;
use App\Models\InstagramPost;
use App\Models\InstagramPostKeywordHit;
use App\Models\Keyword;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class InstagramMonitorService
{
    public function __construct(
        private readonly InstagramApiClient $client,
        private readonly KeywordMatcher $matcher,
        private readonly TelegramNotifier $notifier,
    ) {}

    public function addAccount(string $username, ?string $title, int $limit = 100): array
    {
        $account = new InstagramAccount(InstagramAccountUrl::parse($username) + [
            'title' => $title, 'enabled' => true,
        ]);

        return $this->ingestLocked($account, $limit);
    }

    /** @return array{found:int,created:int,hits:int,sent:int} */
    public function ingest(InstagramAccount $account, int $initialLimit = 100): array
    {
        $lock = Cache::lock('instagram:account:'.$account->id, 660);
        if (! $lock->get()) {
            throw new RuntimeException('Instagram account is already being checked.');
        }
        try {
            return $this->ingestLocked($account->fresh(), min(1000, max(1, $initialLimit)));
        } finally {
            $lock->release();
        }
    }

    private function ingestLocked(InstagramAccount $account, int $initialLimit): array
    {
        if (! $account->enabled) {
            throw new RuntimeException('Instagram source is disabled.');
        }
        $initial = $account->initialized_at === null;
        $startedAt = now();
        $checkpoint = $account->last_media_at;
        $items = [];
        $after = null;
        $seenCursors = [];
        $complete = false;
        $profile = [];

        // Fetch before persisting or notifying: a truncated or failed page must not advance the checkpoint.
        for ($page = 0; $page < 40; $page++) {
            $profile = $this->client->discover($account->username, $after, $initial ? min(25, $initialLimit - count($items)) : 25);
            $data = $profile['media']['data'];
            $olderPage = $data !== [] && $checkpoint !== null;
            foreach ($data as $item) {
                if (empty($item['id']) || empty($item['timestamp']) || empty($item['permalink'])) {
                    throw new RuntimeException('Instagram media is missing an ID, timestamp or permalink.');
                }
                $postedAt = Carbon::parse($item['timestamp'])->timezone(config('app.timezone'));
                if ($postedAt->isAfter($startedAt)) {
                    throw new RuntimeException('Instagram media has a future timestamp.');
                }
                if ($checkpoint === null || $postedAt->greaterThanOrEqualTo($checkpoint)) {
                    $olderPage = false;
                    $items[(string) $item['id']] = $item + ['posted_at' => $postedAt];
                } elseif ($initial) {
                    $items[(string) $item['id']] = $item + ['posted_at' => $postedAt];
                }
            }

            $next = $profile['media']['paging']['cursors']['after'] ?? null;
            // Business Discovery has cursors but does not return a "next" URL.
            if (($initial && count($items) >= $initialLimit) || $data === [] || $olderPage || ! $next) {
                $complete = true;
                break;
            }
            if (isset($seenCursors[$next])) {
                throw new RuntimeException('Instagram pagination repeated a cursor; checkpoint was not changed.');
            }
            $seenCursors[$next] = true;
            $after = $next;
        }
        if (! $complete) {
            throw new RuntimeException('Instagram pagination safety limit reached (40 pages / up to 1000 posts). Checkpoint was not changed; investigate before retrying.');
        }

        if (! $account->exists) {
            return DB::transaction(function () use ($account, $items, $profile, $startedAt): array {
                $account->forceFill([
                    'last_success_at' => now(), 'last_checked_at' => now(),
                    'next_check_at' => now()->addMinutes(SourceHealthService::SITE_INTERVAL_MINUTES),
                ])->save();

                return $this->storePosts($account, $items, $profile, $startedAt);
            });
        }

        return $this->storePosts($account, $items, $profile, $startedAt);
    }

    private function storePosts(InstagramAccount $account, array $items, array $profile, Carbon $startedAt): array
    {
        $initial = $account->initialized_at === null;
        $checkpoint = $account->last_media_at;
        $stats = ['found' => count($items), 'created' => 0, 'hits' => 0, 'sent' => 0];
        uasort($items, fn (array $a, array $b): int => $a['posted_at'] <=> $b['posted_at']);
        foreach ($items as $item) {
            $url = (string) $item['permalink'];
            if (! preg_match('~^https://(?:www\.)?instagram\.com/(?:p|reel|tv)/[A-Za-z0-9_-]+/?(?:\?.*)?$~D', $url)) {
                throw new RuntimeException('Instagram returned an invalid publication URL.');
            }
            $post = InstagramPost::firstOrCreate(
                ['instagram_account_id' => $account->id, 'media_id' => (string) $item['id']],
                [
                    'caption' => (string) ($item['caption'] ?? ''),
                    'media_type' => $item['media_type'] ?? null,
                    'url' => $url,
                    'posted_at' => $item['posted_at'],
                    'is_backfilled' => $initial,
                ],
            );
            $stats['created'] += (int) $post->wasRecentlyCreated;
        }

        // Retry unsent matches as well as newly saved posts. Backfilled posts can never notify.
        $pending = $account->posts()->where(function ($query): void {
            $query->whereNull('checked_at')->orWhere(function ($query): void {
                $query->where('is_backfilled', false)->whereNull('notified_at')->whereHas('hits');
            });
        })->orderBy('posted_at')->get();
        foreach ($pending as $post) {
            if ($post->checked_at === null) {
                $matches = $this->matcher->match(Keyword::where('enabled', true)->get(), (string) $post->caption);
                foreach ($matches as $match) {
                    InstagramPostKeywordHit::updateOrCreate(
                        ['instagram_post_id' => $post->id, 'keyword_id' => $match['keyword']->id],
                        ['matched_text' => $match['matched_text'], 'context' => $match['context']],
                    );
                }
                $stats['hits'] += count($matches);
                $post->forceFill(['checked_at' => now()])->save();
            }
            if (! $post->is_backfilled && $post->notified_at === null) {
                $hits = $post->hits()->get();
                $keywords = Keyword::where('enabled', true)->whereIn('id', $hits->pluck('keyword_id'))->pluck('phrase')->all();
                if ($keywords !== []) {
                    if (! $this->notifier->sendInstagramMention($post, $keywords, $hits->first()?->context)) {
                        throw new RuntimeException('Instagram mention could not be sent to Telegram; it will be retried.');
                    }
                    $post->forceFill(['notified_at' => now()])->save();
                    $stats['sent']++;
                }
            }
        }

        $latest = $checkpoint;
        foreach ($items as $item) {
            if ($latest === null || $item['posted_at']->greaterThan($latest)) {
                $latest = $item['posted_at'];
            }
        }
        $account->forceFill([
            'instagram_user_id' => (string) $profile['id'],
            'title' => $account->title ?: ($profile['name'] ?? $account->username),
            'initialized_at' => $account->initialized_at ?? $startedAt,
            'last_backfilled_at' => $initial ? now() : $account->last_backfilled_at,
            'last_media_at' => $latest ?? $startedAt,
        ])->save();

        return $stats;
    }
}
