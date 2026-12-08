<?php

namespace App\Console\Commands;

use App\Models\InstagramAccount;
use App\Services\Monitoring\InstagramAccountUrl;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

#[Signature('instagram-accounts:manage
    {action : list, enable, disable or delete}
    {account? : Source ID, @username or profile URL}
    {--force : Skip delete confirmation}')]
#[Description('List, enable, disable or delete Instagram monitoring sources')]
class InstagramAccountsManageCommand extends Command
{
    public function handle(): int
    {
        $action = $this->argument('action');
        if ($action === 'list') {
            $this->table(['ID', 'Username', 'Enabled', 'Initialized', 'Last check', 'Error'],
                InstagramAccount::orderBy('id')->get()->map(fn ($account) => [
                    $account->id, '@'.$account->username, $account->enabled ? 'yes' : 'no',
                    $account->initialized_at ? 'yes' : 'no', $account->last_checked_at, $account->last_error,
                ])->all());

            return self::SUCCESS;
        }
        if (! in_array($action, ['enable', 'disable', 'delete'], true) || ! $this->argument('account')) {
            $this->error('Use list, enable, disable or delete; supply a source for changes.');

            return self::FAILURE;
        }
        try {
            $identifier = trim((string) $this->argument('account'));
            $account = ctype_digit($identifier) ? InstagramAccount::find($identifier)
                : InstagramAccount::where('username', InstagramAccountUrl::parse($identifier)['username'])->first();
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
        if (! $account) {
            $this->error('Instagram source not found.');

            return self::FAILURE;
        }
        $lock = Cache::lock('instagram:account:'.$account->id, 660);
        if (! $lock->get()) {
            $this->error('A check is running. Retry after it completes.');

            return self::FAILURE;
        }
        try {
            if ($action === 'delete') {
                if (! $this->option('force') && ! $this->confirm('Delete this source and all its posts and matches?')) {
                    return self::SUCCESS;
                }
                $account->delete();
            } else {
                $account->forceFill([
                    'enabled' => $action === 'enable',
                    'next_check_at' => $action === 'enable' ? now() : null,
                    'consecutive_failures' => 0, 'paused_at' => null,
                    'last_error_at' => null, 'last_error' => null, 'last_error_type' => null,
                    'check_pending_at' => null, 'check_claim_token' => null,
                    'disabled_at' => $action === 'disable' ? now() : null,
                    'disabled_reason' => $action === 'disable' ? 'Manually disabled' : null,
                ])->save();
            }
        } finally {
            $lock->release();
        }
        $this->info('Instagram source: '.$action.' complete.');

        return self::SUCCESS;
    }
}
