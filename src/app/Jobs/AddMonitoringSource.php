<?php

namespace App\Jobs;

use App\Models\MonitoredSite;
use App\Services\Monitoring\ArticleMonitorService;
use App\Services\Monitoring\InstagramApiException;
use App\Services\Monitoring\InstagramMonitoringState;
use App\Services\Monitoring\InstagramMonitorService;
use App\Services\Monitoring\SourceType;
use App\Services\Monitoring\TelegramChannelMonitorService;
use Illuminate\Bus\Queueable;
use Illuminate\Cache\Lock;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Throwable;

class AddMonitoringSource implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout;

    public bool $failOnTimeout = true;

    public function __construct(
        public readonly string $id,
        public readonly SourceType $type,
        public readonly string $address,
        public readonly ?string $name,
    ) {
        $this->timeout = $type === SourceType::Telegram ? 300 : 600;
        $this->onQueue($type === SourceType::Sites ? 'sources' : $type->value);
    }

    public function lock(): Lock
    {
        return Cache::lock('source:add:'.$this->type->value.':'.hash('sha256', $this->address), 1200, $this->id);
    }

    public static function statusKey(string $id): string
    {
        return 'source:add:status:'.$id;
    }

    public function setStatus(string $state, string $message): void
    {
        Cache::put(self::statusKey($this->id), compact('state', 'message'), now()->addMinutes(20));
    }

    public function handle(ArticleMonitorService $articles, TelegramChannelMonitorService $telegram, InstagramMonitorService $instagram): void
    {
        $lock = $this->lock();
        // A delayed or redelivered job must not re-create a source after deletion.
        if ((Cache::get(self::statusKey($this->id))['state'] ?? null) !== 'pending' || ! $lock->refresh()) {
            return;
        }

        try {
            if ($this->type === SourceType::Sites) {
                $this->initializeSite($articles);

                return;
            }
            $this->type->ensureNew($this->address);
            $this->setStatus('running', 'Перевіряємо джерело та завантажуємо попередні публікації без сповіщень…');
            match ($this->type) {
                SourceType::Telegram => $this->addTelegram($telegram),
                SourceType::Instagram => $instagram->addAccount($this->address, $this->name),
            };
            $this->setStatus('success', 'Джерело додано до моніторингу.');
        } catch (ValidationException $exception) {
            $this->setStatus('error', $exception->getMessage());
        } catch (UniqueConstraintViolationException) {
            $this->setStatus('error', 'Це джерело вже є у списку.');
        } catch (InstagramApiException $exception) {
            $this->setStatus('error', match (true) {
                $exception->authentication => 'Підключіть Instagram і спробуйте ще раз.',
                $exception->rateLimited => 'Вичерпано ліміт запитів до Meta. Спробуйте пізніше.',
                default => 'Не вдалося отримати профіль. Перевірте, чи доступний він як Business або Creator.',
            });
            app(InstagramMonitoringState::class)->handle($exception);
        } catch (Throwable $exception) {
            $this->failed($exception);
            report($exception);
        } finally {
            $lock->release();
        }
    }

    public function failed(?Throwable $exception): void
    {
        if ($this->type === SourceType::Sites) {
            $saved = MonitoredSite::where('base_url', $this->address)->where('check_claim_token', $this->id)->update([
                'enabled' => false, 'check_claim_token' => null, 'check_pending_at' => null,
                'disabled_at' => now(), 'last_error_at' => now(),
                'disabled_reason' => MonitoredSite::HISTORY_FAILED,
                'last_error' => 'Перевірте адресу джерела та доступність сайту.',
            ]);
            if ($saved) {
                $this->setStatus('warning', 'Сайт збережено, але історію не завантажено. Моніторинг вимкнено.');
                $this->lock()->release();

                return;
            }
        }
        $this->setStatus('error', match ($this->type) {
            SourceType::Sites => 'Не вдалося завантажити статті. Перевірте адресу та доступність сайту.',
            SourceType::Telegram => 'Не вдалося прочитати канал. Перевірте адресу та авторизацію Telegram.',
            SourceType::Instagram => 'Не вдалося завантажити дописи Instagram. Спробуйте пізніше.',
        });
        $this->lock()->release();
    }

    private function initializeSite(ArticleMonitorService $articles): void
    {
        $query = MonitoredSite::where('base_url', $this->address)->where('check_claim_token', $this->id);
        if (! $query->update(['check_pending_at' => now()])) {
            $this->setStatus('error', 'Сайт видалено або його налаштування змінено.');

            return;
        }

        $this->setStatus('running', 'Сайт збережено. Завантажуємо попередні публікації без сповіщень…');
        $articles->initializeSite($query->firstOrFail());
        $this->setStatus('success', 'Сайт додано до моніторингу.');
    }

    private function addTelegram(TelegramChannelMonitorService $telegram): void
    {
        $session = Cache::lock(CheckTelegramChannelJob::SESSION_LOCK_KEY, $this->timeout + 60);
        if (Cache::has(CheckTelegramChannelJob::CIRCUIT_CACHE_KEY) || ! $session->get()) {
            throw ValidationException::withMessages(['address' => 'Сесія Telegram тимчасово недоступна. Спробуйте пізніше.']);
        }
        try {
            $telegram->addChannel($this->address, $this->name);
        } finally {
            $session->release();
        }
    }
}
