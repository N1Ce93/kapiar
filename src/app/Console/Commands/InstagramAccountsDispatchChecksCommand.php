<?php

namespace App\Console\Commands;

use App\Jobs\CheckInstagramAccountJob;
use App\Models\InstagramAccount;
use App\Services\Monitoring\InstagramApiClient;
use App\Services\Monitoring\InstagramApiException;
use App\Services\Monitoring\InstagramMonitoringState;
use App\Services\Monitoring\SourceHealthService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('instagram-accounts:dispatch-checks {--accounts-limit=60 : Maximum due sources per run}')]
#[Description('Dispatch due Instagram checks to their separate queue')]
class InstagramAccountsDispatchChecksCommand extends Command
{
    public function handle(InstagramApiClient $client, SourceHealthService $health, InstagramMonitoringState $state): int
    {
        if (! config('services.instagram.monitoring_enabled')) {
            $this->info('Instagram monitoring is disabled.');

            return self::SUCCESS;
        }
        try {
            $client->connection();
        } catch (InstagramApiException $exception) {
            $state->handle($exception);
            $this->warn($exception->getMessage());

            return self::SUCCESS;
        }
        $accounts = InstagramAccount::where('enabled', true)
            ->where(fn ($query) => $query->whereNull('next_check_at')->orWhere('next_check_at', '<=', now()))
            ->where(fn ($query) => $query->whereNull('check_pending_at')->orWhere('check_pending_at', '<=', now()->subHours(SourceHealthService::CHECK_CLAIM_TIMEOUT_HOURS)))
            ->orderBy('next_check_at')->orderBy('last_queued_at')->orderBy('id')
            ->limit(max(1, min(500, (int) $this->option('accounts-limit'))))->get();
        $count = 0;
        foreach ($accounts as $account) {
            $claim = $health->reserveCheck($account);
            if ($claim === null) {
                continue;
            }
            try {
                CheckInstagramAccountJob::dispatch($account->id, $claim)->delay(now()->addSeconds($count * 20));
                $count++;
            } catch (Throwable $exception) {
                $health->releaseCheck($account, $claim);
                throw $exception;
            }
        }
        $this->info('Instagram check jobs dispatched: '.$count);

        return self::SUCCESS;
    }
}
