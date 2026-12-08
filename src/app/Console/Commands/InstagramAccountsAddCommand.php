<?php

namespace App\Console\Commands;

use App\Models\InstagramAccount;
use App\Services\Monitoring\InstagramAccountUrl;
use App\Services\Monitoring\InstagramApiClient;
use App\Services\Monitoring\InstagramApiException;
use App\Services\Monitoring\InstagramMonitoringState;
use App\Services\Monitoring\InstagramMonitorService;
use App\Services\Monitoring\SourceHealthService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('instagram-accounts:add
    {account : Public profile URL or @username}
    {--title= : Human-readable title}
    {--backfill-limit=100 : Initial posts to save without notifications (1-1000)}')]
#[Description('Validate and add an Instagram Business/Creator source, initializing without notifications')]
class InstagramAccountsAddCommand extends Command
{
    public function handle(InstagramApiClient $client, InstagramMonitorService $monitor, SourceHealthService $health, InstagramMonitoringState $state): int
    {
        try {
            $parsed = InstagramAccountUrl::parse((string) $this->argument('account'));
            $limit = filter_var($this->option('backfill-limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
            if ($limit === false) {
                $this->error('Backfill limit must be between 1 and 1000.');

                return self::FAILURE;
            }
            $profile = $client->discover($parsed['username'], limit: 1);
            $account = InstagramAccount::firstOrCreate(['username' => $parsed['username']], [
                'url' => $parsed['url'], 'title' => $this->option('title') ?: ($profile['name'] ?? $parsed['username']),
                'instagram_user_id' => $profile['id'],
            ]);
            if ($this->option('title')) {
                $account->forceFill(['title' => (string) $this->option('title')])->save();
            }
            if (! $account->wasRecentlyCreated && $account->initialized_at !== null) {
                $this->info('Instagram account already exists: @'.$account->username.'. Use instagram-accounts:check or instagram-accounts:manage enable.');

                return self::SUCCESS;
            }
            $stats = $monitor->ingest($account, $limit);
            $this->info('Instagram account initialized without notifications: @'.$account->username);
            $this->table(['Found', 'Saved', 'Matches'], [[$stats['found'], $stats['created'], $stats['hits']]]);
            $account->forceFill(['next_check_at' => now()->addMinutes(30), 'last_success_at' => now(), 'last_checked_at' => now()])->save();

            return self::SUCCESS;
        } catch (Throwable $exception) {
            if ($exception instanceof InstagramApiException) {
                $state->handle($exception);
            }
            $this->error($health->errorMessage($exception));
            $this->line('If the source was saved, its first successful check will initialize it without old notifications.');

            return self::FAILURE;
        }
    }
}
