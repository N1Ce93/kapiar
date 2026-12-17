<?php

namespace App\Jobs;

use App\Services\Monitoring\SiteSetup;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Throwable;

class PreviewSite implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 360;

    public bool $failOnTimeout = true;

    public function __construct(
        public readonly string $id,
        public readonly string $address,
        public readonly ?array $settings,
    ) {
        $this->onQueue('sources');
    }

    public function handle(SiteSetup $setup): void
    {
        $key = AddMonitoringSource::statusKey($this->id);
        if ((Cache::get($key)['state'] ?? null) !== 'pending') {
            return;
        }
        Cache::put($key, ['state' => 'running', 'message' => 'Шукаємо статті та читаємо першу публікацію…'], now()->addMinutes(10));
        try {
            $settings = $this->settings ?? $setup->detect($this->address);
            $preview = $setup->preview($settings);
            Cache::put($key, ['state' => 'preview'] + $preview, now()->addMinutes(10));
        } catch (ValidationException $exception) {
            Cache::put($key, ['state' => 'error', 'message' => $exception->getMessage()], now()->addMinutes(10));
        }
    }

    public function failed(?Throwable $exception): void
    {
        Cache::put(AddMonitoringSource::statusKey($this->id), [
            'state' => 'error',
            'message' => 'Не вдалося прочитати сайт. Перевірте адресу або налаштуйте джерело вручну.',
        ], now()->addMinutes(10));
    }
}
