<?php

namespace App\Console\Commands;

use App\Models\InstagramAccount;
use App\Services\Monitoring\InstagramAccountUrl;
use App\Services\Monitoring\InstagramApiException;
use App\Services\Monitoring\InstagramMonitoringState;
use App\Services\Monitoring\InstagramMonitorService;
use App\Services\Monitoring\SourceHealthService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('instagram-accounts:check {account : Source ID, @username or profile URL}')]
#[Description('Synchronously check one enabled Instagram source (first check never notifies)')]
class InstagramAccountsCheckCommand extends Command
{
    public function handle(InstagramMonitorService $monitor, SourceHealthService $health, InstagramMonitoringState $state): int
    {
        $claim = null;
        $account = null;
        try {
            $identifier = trim((string) $this->argument('account'));
            $account = ctype_digit($identifier) ? InstagramAccount::find($identifier)
                : InstagramAccount::where('username', InstagramAccountUrl::parse($identifier)['username'])->first();
            if (! $account || ! $account->enabled) {
                $this->error('Instagram source not found or disabled.');

                return self::FAILURE;
            }
            $claim = $health->reserveCheck($account, true);
            if ($claim === null) {
                $this->error('A check is already pending for this source.');

                return self::FAILURE;
            }
            $stats = $monitor->ingest($account);
            $health->recordSuccess($account, $claim);
            $this->table(array_keys($stats), [array_values($stats)]);

            return self::SUCCESS;
        } catch (Throwable $exception) {
            if ($exception instanceof InstagramApiException && ($exception->authentication || $exception->rateLimited)) {
                $state->handle($exception);
            } elseif ($account && $claim) {
                $health->recordFailure($account, $exception, $claim);
            }
            $this->error($health->errorMessage($exception));

            return self::FAILURE;
        } finally {
            if ($account && $claim) {
                $health->releaseCheck($account, $claim);
            }
        }
    }
}
