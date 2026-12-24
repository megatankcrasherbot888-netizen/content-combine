@extends('layouts.app')

@section('title', 'Диагностика системы — Контент-комбайн')

@section('content')
@php
    $isOk = ($report['status'] ?? 'degraded') === 'ok';
    $checks = $report['checks'] ?? [];
    $appInfo = $report['app'] ?? [];

    $badgeFor = static fn (string $status): string => match ($status) {
        'ok' => 'text-bg-success',
        'warning' => 'text-bg-warning',
        default => 'text-bg-danger',
    };

    $labelFor = static fn (string $status): string => match ($status) {
        'ok' => 'OK',
        'warning' => 'Внимание',
        default => 'Ошибка',
    };
@endphp

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <div>
        <div class="d-flex align-items-center gap-2 mb-1">
            <span class="badge {{ $isOk ? 'text-bg-success' : 'text-bg-danger' }} fs-6">
                <i class="bi {{ $isOk ? 'bi-check-circle-fill' : 'bi-exclamation-octagon-fill' }} me-1"></i>
                {{ $isOk ? 'Все сервисы работают' : 'Обнаружены проблемы' }}
            </span>
        </div>
        <h1 class="h3 fw-bold mb-0">Диагностика системы (/health)</h1>
        <p class="text-muted small mb-0">Время проверки (UTC): <code>{{ $report['timestamp'] ?? '' }}</code></p>
    </div>
    <div class="d-flex gap-2">
        <a href="{{ route('api.health') }}" target="_blank" rel="noopener" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-braces me-1"></i>JSON (/api/health)
        </a>
        <a href="{{ route('health.index') }}" class="btn btn-primary btn-sm">
            <i class="bi bi-arrow-clockwise me-1"></i>Обновить
        </a>
    </div>
</div>

<div class="row g-3 mb-4">
    <div class="col-md-3">
        <div class="card h-100">
            <div class="card-body">
                <div class="text-muted small">PHP</div>
                <div class="h5 fw-bold mb-0">{{ $appInfo['php_version'] ?? PHP_VERSION }}</div>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card h-100">
            <div class="card-body">
                <div class="text-muted small">Laravel</div>
                <div class="h5 fw-bold mb-0">{{ $appInfo['laravel_version'] ?? '' }}</div>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card h-100">
            <div class="card-body">
                <div class="text-muted small">Память PHP (текущая)</div>
                <div class="h5 fw-bold mb-0">{{ $appInfo['memory_usage_mb'] ?? 0 }} МБ</div>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card h-100">
            <div class="card-body">
                <div class="text-muted small">Пик памяти PHP</div>
                <div class="h5 fw-bold mb-0">{{ $appInfo['memory_peak_mb'] ?? 0 }} МБ</div>
            </div>
        </div>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header bg-white py-3">
        <h2 class="h6 fw-bold mb-0"><i class="bi bi-activity me-2 text-primary"></i>Состояние зависимостей</h2>
    </div>
    <div class="table-responsive">
        <table class="table align-middle mb-0">
            <thead class="table-light">
                <tr>
                    <th>Компонент</th>
                    <th>Статус</th>
                    <th>Задержка / Значение</th>
                    <th>Детали</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <td class="fw-semibold"><i class="bi bi-database me-1 text-primary"></i>PostgreSQL</td>
                    <td><span class="badge {{ $badgeFor($checks['postgres']['status'] ?? 'error') }}">{{ $labelFor($checks['postgres']['status'] ?? 'error') }}</span></td>
                    <td><code>{{ $checks['postgres']['latency_ms'] ?? 0 }} мс</code></td>
                    <td class="small text-muted">{{ $checks['postgres']['message'] ?? '' }}</td>
                </tr>
                <tr>
                    <td class="fw-semibold"><i class="bi bi-lightning-charge me-1 text-danger"></i>Redis</td>
                    <td><span class="badge {{ $badgeFor($checks['redis']['status'] ?? 'error') }}">{{ $labelFor($checks['redis']['status'] ?? 'error') }}</span></td>
                    <td><code>{{ $checks['redis']['latency_ms'] ?? 0 }} мс</code></td>
                    <td class="small text-muted">{{ $checks['redis']['message'] ?? '' }}</td>
                </tr>
                <tr>
                    <td class="fw-semibold"><i class="bi bi-hdd-network me-1 text-warning"></i>MinIO S3</td>
                    <td><span class="badge {{ $badgeFor($checks['minio']['status'] ?? 'error') }}">{{ $labelFor($checks['minio']['status'] ?? 'error') }}</span></td>
                    <td><code>{{ $checks['minio']['latency_ms'] ?? 0 }} мс</code></td>
                    <td class="small text-muted">{{ $checks['minio']['message'] ?? '' }}</td>
                </tr>
                <tr>
                    <td class="fw-semibold"><i class="bi bi-layers me-1 text-info"></i>Очереди и DLQ</td>
                    <td><span class="badge {{ $badgeFor($checks['queues']['status'] ?? 'error') }}">{{ $labelFor($checks['queues']['status'] ?? 'error') }}</span></td>
                    <td class="small">
                        publishing: <code>{{ $checks['queues']['publishing_pending'] ?? 0 }}</code>,
                        default: <code>{{ $checks['queues']['default_pending'] ?? 0 }}</code>,
                        failed: <code>{{ $checks['queues']['failed_jobs'] ?? 0 }}</code>
                    </td>
                    <td class="small text-muted">{{ $checks['queues']['message'] ?? '' }}</td>
                </tr>
                <tr>
                    <td class="fw-semibold"><i class="bi bi-telegram me-1 text-info"></i>Telegram транспорт</td>
                    <td><span class="badge {{ $badgeFor($checks['telegram_proxy']['status'] ?? 'ok') }}">{{ $labelFor($checks['telegram_proxy']['status'] ?? 'ok') }}</span></td>
                    <td><code>{{ $checks['telegram_proxy']['mode'] ?? 'direct' }}</code></td>
                    <td class="small text-muted">{{ $checks['telegram_proxy']['message'] ?? '' }}</td>
                </tr>
                <tr>
                    <td class="fw-semibold"><i class="bi bi-stars me-1 text-primary"></i>GigaChat AI</td>
                    <td><span class="badge {{ $badgeFor($checks['gigachat']['status'] ?? 'warning') }}">{{ $labelFor($checks['gigachat']['status'] ?? 'warning') }}</span></td>
                    <td><code>{{ $checks['gigachat']['mode'] ?? 'not_configured' }}</code></td>
                    <td class="small text-muted">{{ $checks['gigachat']['message'] ?? '' }}</td>
                </tr>
            </tbody>
        </table>
    </div>
</div>
@endsection
