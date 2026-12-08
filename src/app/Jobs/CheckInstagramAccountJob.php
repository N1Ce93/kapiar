<?php

namespace App\Jobs;

use App\Models\InstagramAccount;
use App\Services\Monitoring\InstagramApiException;
use App\Services\Monitoring\InstagramMonitoringState;
use App\Services\Monitoring\InstagramMonitorService;
use App\Services\Monitoring\SourceHealthService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class CheckInstagramAccountJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 600;

    public bool $failOnTimeout = true;

    public function __construct(public readonly int $accountId, public readonly string $claimToken)
    {
        $this->onQueue('instagram');
    }

    public function handle(InstagramMonitorService $monitor, SourceHealthService $health, InstagramMonitoringState $state): void
    {
        $account = InstagramAccount::whereKey($this->accountId)->where('check_claim_token', $this->claimToken)->first();
        if (! $account) {
            return;
        }
        try {
            if (! $account->enabled || ! config('services.instagram.monitoring_enabled')) {
                return;
            }
            $monitor->ingest($account);
            $health->recordSuccess($account, $this->claimToken);
        } catch (InstagramApiException $exception) {
            $state->handle($exception);
            if (! $exception->authentication && ! $exception->rateLimited) {
                $health->recordFailure($account, $exception, $this->claimToken);
            }
        } catch (Throwable $exception) {
            $health->recordFailure($account, $exception, $this->claimToken);
        } finally {
            $health->releaseCheck($account, $this->claimToken);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $account = InstagramAccount::whereKey($this->accountId)->where('check_claim_token', $this->claimToken)->first();
        if ($account) {
            $health = app(SourceHealthService::class);
            $health->recordFailure($account, $exception, $this->claimToken);
            $health->releaseCheck($account, $this->claimToken);
        }
    }
}
