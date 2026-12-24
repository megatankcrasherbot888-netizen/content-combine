<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Throwable;

class HealthCheckService
{
    /**
     * Выполняет проверку основных подсистем приложения.
     *
     * @return array<string, mixed>
     */
    public function check(): array
    {
        $postgres = $this->checkPostgres();
        $redis = $this->checkRedis();
        $minio = $this->checkMinio();
        $queues = $this->checkQueues();
        $telegramProxy = $this->checkTelegramProxy();
        $gigachat = $this->checkGigaChat();

        $allCriticalHealthy = $postgres['status'] === 'ok'
            && $redis['status'] === 'ok'
            && $minio['status'] === 'ok';

        return [
            'status' => $allCriticalHealthy ? 'ok' : 'degraded',
            'timestamp' => now('UTC')->toIso8601String(),
            'app' => [
                'name' => config('app.name', 'Content Combine'),
                'env' => config('app.env', 'production'),
                'php_version' => PHP_VERSION,
                'laravel_version' => app()->version(),
                'memory_usage_mb' => round(memory_get_usage(true) / 1048576, 2),
                'memory_peak_mb' => round(memory_get_peak_usage(true) / 1048576, 2),
            ],
            'checks' => [
                'postgres' => $postgres,
                'redis' => $redis,
                'minio' => $minio,
                'queues' => $queues,
                'telegram_proxy' => $telegramProxy,
                'gigachat' => $gigachat,
            ],
        ];
    }

    /**
     * @return array{status: string, latency_ms: float, message: string}
     */
    private function checkPostgres(): array
    {
        $start = microtime(true);

        try {
            DB::select('SELECT 1');

            return [
                'status' => 'ok',
                'latency_ms' => $this->elapsedMs($start),
                'message' => 'Соединение активно ('.config('database.default').')',
            ];
        } catch (Throwable $e) {
            return [
                'status' => 'error',
                'latency_ms' => $this->elapsedMs($start),
                'message' => $this->safeError($e),
            ];
        }
    }

    /**
     * @return array{status: string, latency_ms: float, message: string}
     */
    private function checkRedis(): array
    {
        $start = microtime(true);

        try {
            $pong = Redis::ping();
            $ok = $pong === true || str_contains(strtoupper((string) $pong), 'PONG');

            return [
                'status' => $ok ? 'ok' : 'error',
                'latency_ms' => $this->elapsedMs($start),
                'message' => $ok ? 'Ответ PONG получен' : 'Неожиданный ответ Redis',
            ];
        } catch (Throwable $e) {
            return [
                'status' => 'error',
                'latency_ms' => $this->elapsedMs($start),
                'message' => $this->safeError($e),
            ];
        }
    }

    /**
     * @return array{status: string, latency_ms: float, message: string}
     */
    private function checkMinio(): array
    {
        $start = microtime(true);

        try {
            $endpoint = config('filesystems.disks.s3.endpoint');
            if (is_string($endpoint) && trim($endpoint) !== '' && ! app()->environment('testing')) {
                $response = Http::connectTimeout(2)
                    ->timeout(3)
                    ->get(rtrim(trim($endpoint), '/').'/minio/health/live');

                $ok = $response->successful();

                return [
                    'status' => $ok ? 'ok' : 'error',
                    'latency_ms' => $this->elapsedMs($start),
                    'message' => $ok ? 'Бакет S3/MinIO доступен' : "MinIO вернул HTTP {$response->status()}",
                ];
            }

            Storage::disk('s3')->exists('__health_check_probe__');

            return [
                'status' => 'ok',
                'latency_ms' => $this->elapsedMs($start),
                'message' => 'Бакет S3/MinIO доступен',
            ];
        } catch (Throwable $e) {
            return [
                'status' => 'error',
                'latency_ms' => $this->elapsedMs($start),
                'message' => $this->safeError($e),
            ];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function checkQueues(): array
    {
        try {
            $publishing = Queue::size('publishing');
            $default = Queue::size('default');
            $failed = DB::table('failed_jobs')->count();

            return [
                'status' => $failed > 0 ? 'warning' : 'ok',
                'connection' => (string) config('queue.default'),
                'publishing_pending' => $publishing,
                'default_pending' => $default,
                'failed_jobs' => $failed,
                'message' => $failed > 0
                    ? "Есть упавшие задачи в DLQ: {$failed}"
                    : 'Очереди работают штатно',
            ];
        } catch (Throwable $e) {
            return [
                'status' => 'error',
                'connection' => (string) config('queue.default'),
                'publishing_pending' => 0,
                'default_pending' => 0,
                'failed_jobs' => 0,
                'message' => $this->safeError($e),
            ];
        }
    }

    /**
     * @return array{status: string, mode: string, message: string}
     */
    private function checkTelegramProxy(): array
    {
        $proxy = config('services.telegram.proxy');
        $configured = is_string($proxy) && trim($proxy) !== '';

        return [
            'status' => 'ok',
            'mode' => $configured ? 'configured' : 'direct',
            'message' => $configured
                ? 'Запросы Telegram идут через настроенный прокси'
                : 'Прямое подключение к Telegram API (без прокси)',
        ];
    }

    /**
     * @return array{status: string, mode: string, message: string}
     */
    private function checkGigaChat(): array
    {
        $key = config('services.gigachat.auth_key');
        $configured = is_string($key) && trim($key) !== '';

        return [
            'status' => $configured ? 'ok' : 'warning',
            'mode' => $configured ? 'configured' : 'not_configured',
            'message' => $configured
                ? 'Ключ GigaChat настроен ('.config('services.gigachat.scope', 'GIGACHAT_API_PERS').')'
                : 'GIGACHAT_AUTH_KEY не задан — AI-ассистент отключён',
        ];
    }

    private function elapsedMs(float $start): float
    {
        return round((microtime(true) - $start) * 1000, 2);
    }

    private function safeError(Throwable $e): string
    {
        return preg_replace('/bot\d+:[A-Za-z0-9_-]+/', 'bot***', $e->getMessage()) ?? 'Ошибка подключения';
    }
}
