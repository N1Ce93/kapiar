<?php

namespace App\Http\Controllers;

use App\Models\Article;
use App\Models\InstagramAccount;
use App\Models\InstagramConnection;
use App\Models\InstagramPost;
use App\Models\MonitoredSite;
use App\Models\TelegramChannel;
use App\Models\TelegramMessage;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class MonitoringStatsController extends Controller
{
    private const POST_PAGE_SIZE = 3;

    private const MONTH_NAMES = [
        1 => 'Січень',
        2 => 'Лютий',
        3 => 'Березень',
        4 => 'Квітень',
        5 => 'Травень',
        6 => 'Червень',
        7 => 'Липень',
        8 => 'Серпень',
        9 => 'Вересень',
        10 => 'Жовтень',
        11 => 'Листопад',
        12 => 'Грудень',
    ];

    public function sites(Request $request): View
    {
        $period = $this->resolvePeriod($request);
        $rows = $this->siteRows($period['start'], $period['end']);

        return view('monitoring.stats', [
            'active' => 'sites',
            'title' => 'Моніторинг сайтів',
            'description' => 'Унікальні статті зі згадками по кожному сайту за вибраний період.',
            'sourceLabel' => 'Сайт',
            'rows' => $rows,
            'totalMentions' => $rows->sum('mentions_count'),
            ...$period,
        ]);
    }

    public function telegram(Request $request): View
    {
        $period = $this->resolvePeriod($request);
        $rows = $this->telegramRows($period['start'], $period['end']);

        return view('monitoring.stats', [
            'active' => 'telegram',
            'title' => 'Моніторинг Telegram',
            'description' => 'Унікальні повідомлення зі згадками по кожному Telegram-каналу за вибраний період.',
            'sourceLabel' => 'Telegram-канал',
            'rows' => $rows,
            'totalMentions' => $rows->sum('mentions_count'),
            ...$period,
        ]);
    }

    public function instagram(Request $request): View
    {
        $period = $this->resolvePeriod($request);
        $connection = InstagramConnection::find(1);
        $rows = InstagramAccount::withCount([
            'posts as mentions_count' => fn ($query) => $query->whereHas('hits')->whereBetween('posted_at', [$period['start'], $period['end']]),
        ])->orderByDesc('mentions_count')->orderBy('username')->get()->map(function (InstagramAccount $account) use ($period): array {
            $posts = $this->instagramPostsPayload($account, $period['start'], $period['end']);

            return [
                'id' => $account->id,
                'name' => $account->title ?: '@'.$account->username,
                'url' => $account->url,
                'mentions_count' => (int) $account->mentions_count,
                'status' => $this->sourceStatus($account),
                'consecutive_failures' => $account->consecutive_failures,
                'last_checked_at' => $this->formatDate($account->last_checked_at),
                'next_check_at' => $this->formatDate($account->next_check_at),
                'last_success_at' => $this->formatDate($account->last_success_at),
                'last_error_at' => $this->formatDate($account->last_error_at),
                'last_error' => $account->last_error,
                'last_error_type' => $this->errorTypeLabel($account->last_error_type),
                'disabled_at' => $this->formatDate($account->disabled_at),
                'disabled_reason' => $account->disabled_reason,
                'posts' => $posts['items'],
                'posts_count' => $posts['total'],
                'posts_has_more' => $posts['has_more'],
                'posts_next_offset' => $posts['next_offset'],
            ];
        });

        return view('monitoring.stats', [
            'active' => 'instagram',
            'title' => 'Моніторинг Instagram',
            'description' => 'Згадки у підписах постів та Reels. Перевірка раз на 30 хвилин з урахуванням квот Meta.',
            'sourceLabel' => 'Instagram-акаунт',
            'rows' => $rows,
            'totalMentions' => $rows->sum('mentions_count'),
            'instagramConnection' => [
                'username' => $connection?->username,
                'expires_at' => $this->formatDate($connection?->expires_at),
                'ready' => $connection && ! $connection->paused_at && (! $connection->expires_at || $connection->expires_at->isFuture()),
                'enabled' => (bool) config('services.instagram.monitoring_enabled'),
                'last_error' => $connection?->last_error,
                'cooldown' => $connection?->rate_limited_until?->isFuture() ? $this->formatDate($connection->rate_limited_until) : null,
            ],
            ...$period,
        ]);
    }

    public function instagramPosts(Request $request, InstagramAccount $account): JsonResponse
    {
        $period = $this->resolvePeriod($request);

        return response()->json($this->instagramPostsPayload($account, $period['start'], $period['end'], max(0, (int) $request->query('offset', 0))));
    }

    private function instagramPostsPayload(InstagramAccount $account, Carbon $start, Carbon $end, int $offset = 0): array
    {
        $query = $account->posts()->whereHas('hits')->whereBetween('posted_at', [$start, $end]);
        $total = (clone $query)->count();
        $items = $query->orderByDesc('posted_at')->orderByDesc('id')->offset($offset)->limit(self::POST_PAGE_SIZE)->get()
            ->map(fn (InstagramPost $post): array => [
                'title' => $this->shortTitle($post->caption, 'Пост #'.$post->media_id),
                'date' => $this->formatDate($post->posted_at),
                'url' => $post->url,
            ])->all();
        $nextOffset = $offset + count($items);

        return ['items' => $items, 'total' => $total, 'next_offset' => $nextOffset, 'has_more' => $nextOffset < $total];
    }

    public function sitePosts(Request $request, MonitoredSite $site): JsonResponse
    {
        $period = $this->resolvePeriod($request);

        return response()->json($this->sitePostsPayload(
            $site,
            $period['start'],
            $period['end'],
            max(0, (int) $request->query('offset', 0)),
        ));
    }

    public function telegramPosts(Request $request, TelegramChannel $channel): JsonResponse
    {
        $period = $this->resolvePeriod($request);

        return response()->json($this->telegramPostsPayload(
            $channel,
            $period['start'],
            $period['end'],
            max(0, (int) $request->query('offset', 0)),
        ));
    }

    /**
     * @return array{
     *     months:list<array{key:string,label:string}>,
     *     selectedMonth:string,
     *     selectedFromDay:?int,
     *     selectedToDay:?int,
     *     daysInMonth:int,
     *     dayFilterActive:bool,
     *     periodLabel:string,
     *     periodQuery:array<string, int|string>,
     *     start:Carbon,
     *     end:Carbon
     * }
     */
    private function resolvePeriod(Request $request): array
    {
        $months = [];
        $currentMonth = now()->startOfMonth();

        for ($i = 0; $i < 6; $i++) {
            $month = $currentMonth->copy()->subMonths($i);
            $months[] = [
                'key' => $month->format('Y-m'),
                'label' => self::MONTH_NAMES[(int) $month->format('n')].' '.$month->format('Y'),
            ];
        }

        $monthKeys = array_column($months, 'key');
        $selectedMonth = (string) $request->query('month', $months[0]['key']);

        if (! in_array($selectedMonth, $monthKeys, true)) {
            $selectedMonth = $months[0]['key'];
        }

        $start = Carbon::createFromFormat('Y-m-d', $selectedMonth.'-01')->startOfMonth();
        $end = $start->copy()->endOfMonth();
        $daysInMonth = $start->daysInMonth;
        $fromDay = filter_var($request->query('from_day'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => $daysInMonth],
        ]);
        $toDay = filter_var($request->query('to_day'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => $daysInMonth],
        ]);
        $dayFilterActive = $fromDay !== false && $toDay !== false && $fromDay <= $toDay;

        if ($dayFilterActive) {
            $start = $start->copy()->day((int) $fromDay)->startOfDay();
            $end = $start->copy()->day((int) $toDay)->endOfDay();
        }

        $periodQuery = ['month' => $selectedMonth];

        if ($dayFilterActive) {
            $periodQuery['from_day'] = (int) $fromDay;
            $periodQuery['to_day'] = (int) $toDay;
        }

        return [
            'months' => $months,
            'selectedMonth' => $selectedMonth,
            'selectedFromDay' => $dayFilterActive ? (int) $fromDay : null,
            'selectedToDay' => $dayFilterActive ? (int) $toDay : null,
            'daysInMonth' => $daysInMonth,
            'dayFilterActive' => $dayFilterActive,
            'periodLabel' => $dayFilterActive
                ? $start->format('d.m.Y').' - '.$end->format('d.m.Y')
                : 'вибраний місяць',
            'periodQuery' => $periodQuery,
            'start' => $start,
            'end' => $end,
        ];
    }

    /** @return Collection<int, array<string, mixed>> */
    private function siteRows(Carbon $start, Carbon $end): Collection
    {
        return MonitoredSite::query()
            ->withCount([
                'articles as mentions_count' => function ($query) use ($start, $end): void {
                    $query
                        ->whereHas('hits')
                        ->whereBetween(DB::raw('COALESCE(published_at, discovered_at, created_at)'), [$start, $end]);
                },
            ])
            ->orderByDesc('mentions_count')
            ->orderBy('name')
            ->get([
                'id',
                'name',
                'base_url',
                'last_queued_at',
                'check_pending_at',
                'enabled',
                'consecutive_failures',
                'last_checked_at',
                'next_check_at',
                'last_success_at',
                'last_error_at',
                'last_error',
                'last_error_type',
                'paused_at',
                'disabled_at',
                'disabled_reason',
            ])
            ->map(function (MonitoredSite $site) use ($start, $end): array {
                $posts = $this->sitePostsPayload($site, $start, $end);

                return [
                    'id' => $site->id,
                    'name' => $site->name,
                    'url' => $site->base_url,
                    'mentions_count' => (int) $site->mentions_count,
                    'status' => $this->sourceStatus($site),
                    'consecutive_failures' => (int) $site->consecutive_failures,
                    'last_checked_at' => $this->formatDate($site->last_checked_at),
                    'next_check_at' => $this->formatDate($site->next_check_at),
                    'last_success_at' => $this->formatDate($site->last_success_at),
                    'last_error_at' => $this->formatDate($site->last_error_at),
                    'last_error' => $site->last_error,
                    'last_error_type' => $this->errorTypeLabel($site->last_error_type),
                    'disabled_at' => $this->formatDate($site->disabled_at),
                    'disabled_reason' => $site->disabled_reason,
                    'posts' => $posts['items'],
                    'posts_count' => $posts['total'],
                    'posts_has_more' => $posts['has_more'],
                    'posts_next_offset' => $posts['next_offset'],
                ];
            });
    }

    /** @return Collection<int, array<string, mixed>> */
    private function telegramRows(Carbon $start, Carbon $end): Collection
    {
        return TelegramChannel::query()
            ->withCount([
                'messages as mentions_count' => function ($query) use ($start, $end): void {
                    $query
                        ->whereHas('hits')
                        ->whereBetween(DB::raw('COALESCE(posted_at, created_at)'), [$start, $end]);
                },
            ])
            ->orderByDesc('mentions_count')
            ->orderBy('title')
            ->orderBy('username')
            ->get([
                'id',
                'title',
                'username',
                'url',
                'enabled',
                'consecutive_failures',
                'last_checked_at',
                'next_check_at',
                'last_success_at',
                'last_error_at',
                'last_error',
                'last_error_type',
                'paused_at',
                'disabled_at',
                'disabled_reason',
            ])
            ->map(function (TelegramChannel $channel) use ($start, $end): array {
                $posts = $this->telegramPostsPayload($channel, $start, $end);

                return [
                    'id' => $channel->id,
                    'name' => $channel->title ?: '@'.$channel->username,
                    'url' => $channel->url,
                    'mentions_count' => (int) $channel->mentions_count,
                    'status' => $this->sourceStatus($channel),
                    'consecutive_failures' => (int) $channel->consecutive_failures,
                    'last_checked_at' => $this->formatDate($channel->last_checked_at),
                    'next_check_at' => $this->formatDate($channel->next_check_at),
                    'last_success_at' => $this->formatDate($channel->last_success_at),
                    'last_error_at' => $this->formatDate($channel->last_error_at),
                    'last_error' => $channel->last_error,
                    'last_error_type' => $this->errorTypeLabel($channel->last_error_type),
                    'disabled_at' => $this->formatDate($channel->disabled_at),
                    'disabled_reason' => $channel->disabled_reason,
                    'posts' => $posts['items'],
                    'posts_count' => $posts['total'],
                    'posts_has_more' => $posts['has_more'],
                    'posts_next_offset' => $posts['next_offset'],
                ];
            });
    }

    /** @return array{items:list<array<string, string|null>>,total:int,next_offset:int,has_more:bool} */
    private function sitePostsPayload(MonitoredSite $site, Carbon $start, Carbon $end, int $offset = 0): array
    {
        $baseQuery = Article::query()
            ->where('monitored_site_id', $site->id)
            ->whereHas('hits')
            ->whereBetween(DB::raw('COALESCE(published_at, discovered_at, created_at)'), [$start, $end]);

        $total = (clone $baseQuery)->count();
        $items = $baseQuery
            ->orderByRaw('COALESCE(published_at, discovered_at, created_at) desc')
            ->offset($offset)
            ->limit(self::POST_PAGE_SIZE)
            ->get(['id', 'title', 'url', 'published_at', 'discovered_at', 'created_at'])
            ->map(fn (Article $article): array => [
                'title' => $this->shortTitle($article->title ?: $article->url, 'Без назви'),
                'date' => $this->formatDate($article->published_at ?: $article->discovered_at ?: $article->created_at),
                'url' => $article->url,
            ])
            ->values()
            ->all();

        $nextOffset = $offset + count($items);

        return [
            'items' => $items,
            'total' => $total,
            'next_offset' => $nextOffset,
            'has_more' => $nextOffset < $total,
        ];
    }

    /** @return array{items:list<array<string, string|null>>,total:int,next_offset:int,has_more:bool} */
    private function telegramPostsPayload(TelegramChannel $channel, Carbon $start, Carbon $end, int $offset = 0): array
    {
        $baseQuery = TelegramMessage::query()
            ->where('telegram_channel_id', $channel->id)
            ->whereHas('hits')
            ->whereBetween(DB::raw('COALESCE(posted_at, created_at)'), [$start, $end]);

        $total = (clone $baseQuery)->count();
        $items = $baseQuery
            ->orderByRaw('COALESCE(posted_at, created_at) desc')
            ->offset($offset)
            ->limit(self::POST_PAGE_SIZE)
            ->get(['id', 'message_id', 'text', 'url', 'posted_at', 'created_at'])
            ->map(fn (TelegramMessage $message): array => [
                'title' => $this->telegramMessageTitle($message),
                'date' => $this->formatDate($message->posted_at ?: $message->created_at),
                'url' => $message->url,
            ])
            ->values()
            ->all();

        $nextOffset = $offset + count($items);

        return [
            'items' => $items,
            'total' => $total,
            'next_offset' => $nextOffset,
            'has_more' => $nextOffset < $total,
        ];
    }

    /** @return array{label:string,class:string} */
    private function sourceStatus(MonitoredSite|TelegramChannel|InstagramAccount $source): array
    {
        if ($source instanceof MonitoredSite && $source->disabled_reason === MonitoredSite::AWAITING_HISTORY
            && ($source->check_pending_at ?? $source->last_queued_at)?->isAfter(now()->subMinutes(20))) {
            return ['label' => $source->check_pending_at ? 'Завантаження історії' : 'У черзі', 'class' => 'initializing'];
        }

        if (! $source->enabled) {
            return ['label' => 'Відключено', 'class' => 'disabled'];
        }

        if ($source instanceof InstagramAccount && $source->initialized_at === null) {
            return ['label' => 'Очікує ініціалізації', 'class' => 'paused'];
        }

        if ($source->paused_at !== null) {
            return [
                'label' => 'Призупинено'.($source->next_check_at ? ' до '.$this->formatDate($source->next_check_at) : ''),
                'class' => 'paused',
            ];
        }

        if ($source->last_error_at && (! $source->last_success_at || $source->last_error_at->greaterThan($source->last_success_at))) {
            return ['label' => 'Помилка', 'class' => 'error'];
        }

        return ['label' => 'Активно', 'class' => 'active'];
    }

    private function errorTypeLabel(?string $type): ?string
    {
        return match ($type) {
            'temporary' => 'Тимчасова',
            'permanent' => 'Постійна',
            default => null,
        };
    }

    private function telegramMessageTitle(TelegramMessage $message): string
    {
        $firstLine = trim(strtok((string) $message->text, "\n") ?: '');

        return $this->shortTitle($firstLine, 'Повідомлення #'.$message->message_id);
    }

    private function shortTitle(?string $title, string $fallback): string
    {
        $title = trim(preg_replace('/\s+/u', ' ', (string) $title) ?: '');

        if ($title === '') {
            return $fallback;
        }

        return mb_strlen($title, 'UTF-8') > 110
            ? mb_substr($title, 0, 107, 'UTF-8').'...'
            : $title;
    }

    private function formatDate(?Carbon $date): ?string
    {
        return $date?->format('d.m.Y H:i');
    }
}
