<?php

namespace App\Services\Monitoring;

use App\Models\InstagramConnection;
use Illuminate\Support\Facades\DB;

class InstagramMonitoringState
{
    public function handle(InstagramApiException $exception): void
    {
        if ($exception->rateLimited) {
            InstagramConnection::whereKey(1)->update(['rate_limited_until' => now()->addSeconds($exception->retryAfter)]);
        }
        if ($exception->authentication) {
            $paused = DB::transaction(function () use ($exception): bool {
                $connection = InstagramConnection::whereKey(1)->lockForUpdate()->first();
                if (! $connection || $connection->paused_at !== null) {
                    return false;
                }
                $connection->forceFill(['paused_at' => now(), 'last_error' => $exception->getMessage()])->save();

                return true;
            });
            if ($paused) {
                app(TelegramNotifier::class)->sendMessage('Мониторинг Instagram приостановлен. Переподключите Business-аккаунт на странице /instagram.');
            }
        }
    }
}
