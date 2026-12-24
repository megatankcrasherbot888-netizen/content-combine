<?php

use App\Http\Controllers\AiAssistantController;
use App\Http\Controllers\AnalyticsController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CalendarController;
use App\Http\Controllers\ChannelController;
use App\Http\Controllers\DlqController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\PostController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\RssFeedController;
use Illuminate\Support\Facades\Route;

Route::get('/health', [HealthController::class, 'index'])->name('health.index');
Route::get('/rss/{slug}', [RssFeedController::class, 'show'])->name('rss.feed');

Route::get('/', function () {
    return auth()->check()
        ? redirect()->route('posts.index')
        : redirect()->route('login');
})->name('home');

Route::middleware('guest')->group(function (): void {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login']);
    Route::get('/register', [AuthController::class, 'showRegister'])->name('register');
    Route::post('/register', [AuthController::class, 'register']);
});

Route::middleware('auth')->group(function (): void {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::put('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::post('/profile/tokens', [ProfileController::class, 'storeToken'])->name('profile.tokens.store');
    Route::delete('/profile/tokens/{token}', [ProfileController::class, 'destroyToken'])->name('profile.tokens.destroy');

    Route::resource('channels', ChannelController::class)->except(['show']);
    Route::resource('posts', PostController::class);

    Route::post('/posts/{post}/publish-now', [PostController::class, 'publishNow'])->name('posts.publish-now');
    Route::post('/posts/{post}/retry-failed', [PostController::class, 'retryFailed'])->name('posts.retry-failed');
    Route::post('/post-targets/{target}/retry', [PostController::class, 'retryTarget'])->name('post-targets.retry');

    Route::get('/calendar', [CalendarController::class, 'index'])->name('calendar.index');

    Route::get('/analytics', [AnalyticsController::class, 'index'])->name('analytics.index');
    Route::post('/analytics/collect', [AnalyticsController::class, 'collect'])->name('analytics.collect');
    Route::post('/analytics/ai-insights', [AnalyticsController::class, 'aiInsights'])->name('analytics.ai-insights');

    Route::post('/ai/assist', [AiAssistantController::class, 'assist'])->name('ai.assist');

    Route::get('/dlq', [DlqController::class, 'index'])->name('dlq.index');
    Route::post('/dlq/retry-all', [DlqController::class, 'retryAll'])->name('dlq.retry-all');
    Route::delete('/dlq/flush', [DlqController::class, 'flush'])->name('dlq.flush');
    Route::post('/dlq/{uuid}/retry', [DlqController::class, 'retry'])->name('dlq.retry');
    Route::delete('/dlq/{uuid}', [DlqController::class, 'destroy'])->name('dlq.destroy');
});
