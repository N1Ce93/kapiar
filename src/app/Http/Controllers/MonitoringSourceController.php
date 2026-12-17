<?php

namespace App\Http\Controllers;

use App\Jobs\AddMonitoringSource;
use App\Jobs\PreviewSite;
use App\Models\MonitoredSite;
use App\Services\Monitoring\SiteSetup;
use App\Services\Monitoring\SourceHealthService;
use App\Services\Monitoring\SourceType;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

class MonitoringSourceController extends Controller
{
    public function preview(Request $request, SiteSetup $setup): JsonResponse
    {
        $address = $this->address($request, SourceType::Sites);
        $settings = $request->has('source_type') ? $setup->settings($address, $request->all()) : null;
        $id = (string) Str::uuid();
        Cache::put(AddMonitoringSource::statusKey($id), [
            'state' => 'pending', 'message' => 'Перевірка сайту в черзі…',
        ], now()->addMinutes(10));
        try {
            Bus::dispatch(new PreviewSite($id, $address, $settings));
        } catch (Throwable $exception) {
            report($exception);

            return response()->json(['message' => 'Не вдалося виконати перевірку. Спробуйте пізніше або налаштуйте джерело вручну.'], 503);
        }

        return response()->json(['status_url' => route('monitoring.sources.status', $id, false)], 202);
    }

    private function address(Request $request, SourceType $type): string
    {
        if ($type === SourceType::Sites && $request->has('base_url')) {
            $request->merge(['address' => $request->input('base_url')]);
        }
        $data = $request->validate([
            'address' => ['required', 'string', 'max:255'],
            'name' => ['nullable', 'string', 'max:255'],
        ], [
            'address.required' => 'Вкажіть адресу джерела.',
            'string' => 'Введіть текстове значення.',
            'max' => 'Максимальна довжина поля — 255 символів.',
        ]);
        $address = $type->normalize($data['address']);
        $type->ensureNew($address);

        return $address;
    }

    public function store(Request $request, SourceType $type, SiteSetup $setup): JsonResponse
    {
        $address = $this->address($request, $type);
        if ($type === SourceType::Sites) {
            $request->validate(['confirm' => 'accepted'], ['confirm.accepted' => 'Підтвердьте додавання сайту з вибраними налаштуваннями.']);
            $settings = $setup->settings($address, $request->all());
        }
        $id = (string) Str::uuid();
        $job = new AddMonitoringSource($id, $type, $address, $request->input('name'));
        if (! $job->lock()->get()) {
            return response()->json(['message' => 'Це джерело вже додається.'], 409);
        }

        try {
            if ($type === SourceType::Sites) {
                // Persist the confirmed configuration before any archive requests.
                // Keep the scheduler out until the silent import has completed.
                MonitoredSite::create($settings + [
                    'enabled' => false,
                    'check_claim_token' => $id,
                    'last_queued_at' => now(),
                    'disabled_reason' => MonitoredSite::AWAITING_HISTORY,
                ]);
            }
            $job->setStatus('pending', $type === SourceType::Sites ? 'Сайт збережено. Завантаження історії в черзі.' : 'Джерело в черзі на перевірку.');
            Bus::dispatch($job);
        } catch (UniqueConstraintViolationException) {
            $job->lock()->release();

            return response()->json(['message' => 'Це джерело вже є у списку.'], 409);
        } catch (Throwable $exception) {
            $job->failed($exception);
            report($exception);

            if ($type === SourceType::Sites && MonitoredSite::where('base_url', $address)->exists()) {
                return response()->json(['status_url' => route('monitoring.sources.status', $id, false)], 202);
            }

            return response()->json(['message' => 'Не вдалося запустити перевірку. Спробуйте пізніше.'], 503);
        }

        return response()->json(['status_url' => route('monitoring.sources.status', $id, false)], 202);
    }

    public function show(string $id): JsonResponse
    {
        $status = Cache::get(AddMonitoringSource::statusKey($id));

        return response()->json($status ?? [
            'state' => 'error',
            'message' => 'Час очікування вичерпано. Оновіть список і перевірте роботу черги.',
        ])->header('Cache-Control', 'no-store');
    }

    public function destroy(Request $request, SourceType $type, int $id, SourceHealthService $health): JsonResponse
    {
        $request->validate(['confirm' => 'accepted'], ['confirm.accepted' => 'Підтвердьте видалення джерела разом з історією.']);
        $source = $type->model()->newQuery()->findOrFail($id);
        if (! $health->deleteIfIdle($source)) {
            return response()->json(['message' => 'Джерело зараз перевіряється. Повторіть видалення після завершення перевірки.'], 409);
        }

        $request->session()->flash('source_success', 'Джерело та всю його історію видалено.');

        return response()->json(['deleted' => true]);
    }
}
