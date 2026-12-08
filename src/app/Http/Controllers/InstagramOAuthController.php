<?php

namespace App\Http\Controllers;

use App\Models\InstagramConnection;
use App\Services\Monitoring\InstagramApiClient;
use App\Services\Monitoring\InstagramApiException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Throwable;

class InstagramOAuthController extends Controller
{
    public function connect(Request $request): RedirectResponse
    {
        if (! config('services.instagram.client_id') || ! config('services.instagram.client_secret')) {
            return redirect()->route('monitoring.instagram')->with('instagram_error', 'Заповніть INSTAGRAM_CLIENT_ID та INSTAGRAM_CLIENT_SECRET у налаштуваннях сервера.');
        }
        $state = Str::random(64);
        $request->session()->put('instagram_oauth', ['state' => $state, 'expires' => now()->addMinutes(10)->timestamp]);

        return redirect()->away('https://www.facebook.com/'.config('services.instagram.graph_version').'/dialog/oauth?'.http_build_query([
            'client_id' => config('services.instagram.client_id'),
            'redirect_uri' => config('services.instagram.redirect_uri') ?: route('monitoring.instagram.callback'),
            'state' => $state,
            'response_type' => 'code',
            'auth_type' => 'rerequest',
            'scope' => config('services.instagram.scopes'),
        ]));
    }

    public function callback(Request $request, InstagramApiClient $client): RedirectResponse
    {
        $stored = $request->session()->pull('instagram_oauth');
        if (! is_array($stored) || ($stored['expires'] ?? 0) < now()->timestamp
            || ! is_string($request->query('state')) || ! hash_equals($stored['state'], $request->query('state'))) {
            abort(403, 'Invalid or expired OAuth state.');
        }
        if ($request->has('error') || ! is_string($request->query('code')) || $request->query('code') === '') {
            return redirect()->route('monitoring.instagram')->with('instagram_error', 'Авторизацію Meta скасовано або код не отримано.');
        }
        try {
            $token = $client->exchangeCode($request->query('code'));
            $accounts = $client->ownedAccounts($token['access_token']);
            if ($accounts === []) {
                return redirect()->route('monitoring.instagram')->with('instagram_error',
                    'Meta не повернула Instagram-акаунтів через Facebook Pages або бізнес-портфоліо. Перевірте зв’язок Instagram із Page та доступ до неї; для бізнес-портфоліо надайте business_management.');
            }
            $available = implode(', ', array_map(fn (array $account): string => '@'.$account['username'].' ('.$account['id'].')', $accounts));
            $selectedId = (string) config('services.instagram.user_id');
            if ($selectedId !== '') {
                $accounts = array_values(array_filter($accounts, fn (array $account): bool => $account['id'] === $selectedId));
                if ($accounts === []) {
                    return redirect()->route('monitoring.instagram')->with('instagram_error',
                        'INSTAGRAM_USER_ID не відповідає доступному Instagram-акаунту. Це має бути ID Instagram, не Page чи Meta-приложення. Доступні: '.$available);
                }
            }
            if (count($accounts) !== 1) {
                return redirect()->route('monitoring.instagram')->with('instagram_error',
                    'Доступні декілька Instagram-акаунтів. Задайте потрібний INSTAGRAM_USER_ID та підключіться знову. Доступні: '.$available);
            }
            InstagramConnection::updateOrCreate(['id' => 1], [
                'instagram_user_id' => $accounts[0]['id'],
                'username' => $accounts[0]['username'],
                'access_token' => $token['access_token'],
                'expires_at' => now()->addSeconds((int) $token['expires_in']),
                'paused_at' => null, 'last_error' => null, 'rate_limited_until' => null,
            ]);

            return redirect()->route('monitoring.instagram')->with('instagram_success', 'Instagram підключено. Старі пости при першій перевірці не надсилатимуться.');
        } catch (InstagramApiException $exception) {
            return redirect()->route('monitoring.instagram')->with('instagram_error', $exception->getMessage());
        } catch (Throwable) {
            return redirect()->route('monitoring.instagram')->with('instagram_error', 'Не вдалося зберегти підключення Instagram. Перевірте налаштування сервера та повторіть авторизацію.');
        }
    }
}
