<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\CalendarController;
use App\Http\Controllers\ChannelController;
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

    Route::resource('channels', ChannelController::class)->except(['show']);
    Route::resource('posts', PostController::class);

    Route::post('/posts/{post}/publish-now', [PostController::class, 'publishNow'])->name('posts.publish-now');
    Route::post('/posts/{post}/retry-failed', [PostController::class, 'retryFailed'])->name('posts.retry-failed');
    Route::post('/post-targets/{target}/retry', [PostController::class, 'retryTarget'])->name('post-targets.retry');

    Route::get('/calendar', [CalendarController::class, 'index'])->name('calendar.index');

    Route::get('/analytics', function () {
        return view('stubs.section', [
            'title' => 'Аналитика публикаций',
            'icon' => 'bi-bar-chart-line',
            'week' => 'Неделя 3',
            'description' => 'Здесь будут графики просмотров, реакций, репостов и динамики подписчиков по площадкам.',
        ]);
    })->name('analytics.index');

    Route::get('/dlq', function () {
        return view('stubs.section', [
            'title' => 'Ошибки и DLQ',
            'icon' => 'bi-exclamation-triangle',
            'week' => 'Неделя 3',
            'description' => 'Здесь будет очередь упавших задач (failed_jobs) с возможностью детального просмотра ошибок и повторной отправки.',
        ]);
    })->name('dlq.index');
});
