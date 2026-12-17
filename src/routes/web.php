<?php

use App\Http\Controllers\GmailMonitoringController;
use App\Http\Controllers\InstagramOAuthController;
use App\Http\Controllers\MonitoringSourceController;
use App\Http\Controllers\MonitoringStatsController;
use App\Http\Controllers\SiteAccessController;
use App\Http\Controllers\SiteRecoveryController;
use App\Http\Middleware\EnsureSiteAccess;
use Illuminate\Support\Facades\Route;

Route::view('/privacy-policy', 'legal.privacy-policy')->name('privacy-policy');

Route::get('/access', [SiteAccessController::class, 'show'])->name('access.show');
Route::post('/access', [SiteAccessController::class, 'store'])->name('access.store');

Route::middleware(EnsureSiteAccess::class)->group(function (): void {
    Route::redirect('/', '/sites');
    Route::get('/gmail', [GmailMonitoringController::class, 'index'])->name('monitoring.gmail');
    Route::get('/gmail/status', [GmailMonitoringController::class, 'show'])->name('monitoring.gmail.status');
    Route::post('/gmail/resume', [GmailMonitoringController::class, 'store'])->name('monitoring.gmail.resume');
    Route::get('/sites', [MonitoringStatsController::class, 'sites'])->name('monitoring.sites');
    Route::post('/sites/preview', [MonitoringSourceController::class, 'preview'])->name('monitoring.sources.preview');
    Route::get('/sites/{site}/posts', [MonitoringStatsController::class, 'sitePosts'])->name('monitoring.sites.posts');
    Route::post('/sites/{site}/recover', [SiteRecoveryController::class, 'store'])->name('monitoring.sites.recover');
    Route::get('/telegram', [MonitoringStatsController::class, 'telegram'])->name('monitoring.telegram');
    Route::get('/instagram', [MonitoringStatsController::class, 'instagram'])->name('monitoring.instagram');
    Route::get('/instagram/{account}/posts', [MonitoringStatsController::class, 'instagramPosts'])->name('monitoring.instagram.posts');
    Route::post('/instagram/connect', [InstagramOAuthController::class, 'connect'])->name('monitoring.instagram.connect');
    Route::get('/instagram/oauth/callback', [InstagramOAuthController::class, 'callback'])->name('monitoring.instagram.callback');
    Route::get('/telegram/{channel}/posts', [MonitoringStatsController::class, 'telegramPosts'])->name('monitoring.telegram.posts');
    Route::post('/{type}', [MonitoringSourceController::class, 'store'])
        ->whereIn('type', ['sites', 'telegram', 'instagram'])->name('monitoring.sources.store');
    Route::get('/source-additions/{id}', [MonitoringSourceController::class, 'show'])
        ->whereUuid('id')->name('monitoring.sources.status');
    Route::delete('/{type}/{id}', [MonitoringSourceController::class, 'destroy'])
        ->whereIn('type', ['sites', 'telegram', 'instagram'])->whereNumber('id')->name('monitoring.sources.destroy');
    Route::post('/logout', [SiteAccessController::class, 'destroy'])->name('access.logout');
});
