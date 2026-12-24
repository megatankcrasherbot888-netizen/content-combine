<?php

use App\Http\Controllers\AiAssistantController;
use App\Http\Controllers\Api\SwaggerController;
use App\Http\Controllers\Api\V1\AnalyticsApiController;
use App\Http\Controllers\Api\V1\ChannelApiController;
use App\Http\Controllers\Api\V1\DlqApiController;
use App\Http\Controllers\Api\V1\PostApiController;
use App\Http\Controllers\HealthController;
use Illuminate\Support\Facades\Route;

Route::get('/health', [HealthController::class, 'api'])->name('api.health');
Route::get('/openapi.json', [SwaggerController::class, 'spec'])->name('api.openapi');
Route::get('/documentation', [SwaggerController::class, 'ui'])->name('api.documentation');

Route::prefix('v1')->middleware('auth.api_token')->group(function (): void {
    Route::get('/channels', [ChannelApiController::class, 'index']);
    Route::post('/channels', [ChannelApiController::class, 'store']);
    Route::delete('/channels/{channel}', [ChannelApiController::class, 'destroy']);

    Route::get('/posts', [PostApiController::class, 'index']);
    Route::post('/posts', [PostApiController::class, 'store']);
    Route::get('/posts/{post}', [PostApiController::class, 'show']);
    Route::delete('/posts/{post}', [PostApiController::class, 'destroy']);
    Route::post('/posts/{post}/publish', [PostApiController::class, 'publish']);
    Route::post('/posts/{post}/retry-failed', [PostApiController::class, 'retryFailed']);

    Route::get('/analytics/summary', [AnalyticsApiController::class, 'summary']);
    Route::get('/dlq', [DlqApiController::class, 'index']);
    Route::post('/ai/assist', [AiAssistantController::class, 'assist']);
});
