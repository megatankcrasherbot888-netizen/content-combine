@extends('layouts.app')

@section('title', 'Ошибки и DLQ — Контент-комбайн')

@section('content')
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <div>
        <h1 class="h3 fw-bold mb-1"><i class="bi bi-exclamation-triangle me-2 text-danger"></i>Ошибки и DLQ</h1>
        <p class="text-muted small mb-0">
            Управление упавшими задачами очередей (<code>failed_jobs</code>) и повторная докатка публикаций
        </p>
    </div>
    @if ($failedJobs->total() > 0)
        <div class="d-flex gap-2">
            <form method="POST" action="{{ route('dlq.retry-all') }}">
                @csrf
                <button type="submit" class="btn btn-warning btn-sm fw-semibold">
                    <i class="bi bi-arrow-repeat me-1"></i>Перезапустить все
                </button>
            </form>
            <form method="POST" action="{{ route('dlq.flush') }}" onsubmit="return confirm('Очистить весь журнал failed_jobs?');">
                @csrf
                @method('DELETE')
                <button type="submit" class="btn btn-outline-danger btn-sm">
                    <i class="bi bi-trash me-1"></i>Очистить журнал
                </button>
            </form>
        </div>
    @endif
</div>

<div class="card mb-4">
    <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
        <h2 class="h6 fw-bold mb-0">Журнал упавших задач (<code>failed_jobs</code>)</h2>
        <span class="badge {{ $failedJobs->total() > 0 ? 'text-bg-danger' : 'text-bg-success' }}">
            {{ $failedJobs->total() }}
        </span>
    </div>

    @if ($failedJobs->isEmpty())
        <div class="card-body text-center py-5 text-muted">
            <i class="bi bi-check-circle display-5 text-success"></i>
            <p class="mt-2 mb-0">Упавших задач в очереди нет.</p>
        </div>
    @else
        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>UUID / Очередь</th>
                        <th>Задача</th>
                        <th>Время ({{ $userTimezone }})</th>
                        <th>Ошибка и стек-трейс</th>
                        <th class="text-end">Действия</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($failedJobs as $job)
                        <tr>
                            <td class="small">
                                <code title="{{ $job->uuid }}">{{ \Illuminate\Support\Str::limit($job->uuid, 12, '') }}</code>
                                <div><span class="badge text-bg-light border">{{ $job->queue }}</span></div>
                            </td>
                            <td class="small fw-semibold">{{ $job->display_name }}</td>
                            <td class="small text-muted">
                                {{ $timezoneService->formatForUser($job->failed_at, $userTimezone, 'd.m.Y H:i:s') }}
                            </td>
                            <td class="small" style="max-width: 420px;">
                                <div class="text-danger fw-semibold mb-1">{{ \Illuminate\Support\Str::limit($job->error_summary, 160) }}</div>
                                <details>
                                    <summary class="text-muted" style="cursor: pointer;">Показать стек-трейс</summary>
                                    <pre class="bg-light border rounded p-2 mt-2 mb-0 small" style="max-height: 220px; overflow: auto; white-space: pre-wrap;">{{ $job->exception }}</pre>
                                </details>
                            </td>
                            <td class="text-end">
                                <div class="d-inline-flex gap-1">
                                    <form method="POST" action="{{ route('dlq.retry', $job->uuid) }}">
                                        @csrf
                                        <button type="submit" class="btn btn-sm btn-outline-warning text-dark" title="Перезапустить">
                                            <i class="bi bi-arrow-clockwise"></i>
                                        </button>
                                    </form>
                                    <form method="POST" action="{{ route('dlq.destroy', $job->uuid) }}" onsubmit="return confirm('Удалить эту запись из failed_jobs?');">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="btn btn-sm btn-outline-danger" title="Удалить">
                                            <i class="bi bi-trash"></i>
                                        </button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @if ($failedJobs->hasPages())
            <div class="card-footer bg-white">
                {{ $failedJobs->links('pagination::bootstrap-5') }}
            </div>
        @endif
    @endif
</div>

<div class="card">
    <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
        <h2 class="h6 fw-bold mb-0">Упавшие цели публикаций (<code>post_targets</code>)</h2>
        <span class="badge {{ $failedTargets->isNotEmpty() ? 'text-bg-warning' : 'text-bg-success' }}">
            {{ $failedTargets->count() }}
        </span>
    </div>

    @if ($failedTargets->isEmpty())
        <div class="card-body text-center py-4 text-muted small">
            Все цели публикаций выполнены без ошибок.
        </div>
    @else
        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Пост</th>
                        <th>Площадка / Канал</th>
                        <th>Попытки</th>
                        <th>Последняя ошибка</th>
                        <th class="text-end">Действие</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($failedTargets as $target)
                        @php
                            $plat = $target->channel?->platform ?? 'unknown';
                            $pMeta = $platforms[$plat] ?? ['label' => $plat, 'icon' => 'bi-broadcast', 'badge_class' => 'bg-secondary'];
                        @endphp
                        <tr>
                            <td>
                                @if ($target->post)
                                    <a href="{{ route('posts.show', $target->post) }}" class="fw-semibold text-decoration-none">
                                        {{ $target->post->title ?: \Illuminate\Support\Str::limit(strip_tags($target->post->body), 48) }}
                                    </a>
                                @endif
                            </td>
                            <td>
                                <span class="badge {{ $pMeta['badge_class'] }}">
                                    <i class="bi {{ $pMeta['icon'] }} me-1"></i>{{ $target->channel?->name ?? $pMeta['label'] }}
                                </span>
                            </td>
                            <td class="small">{{ $target->attempts }}</td>
                            <td class="small text-danger" style="max-width: 340px;">{{ $target->last_error }}</td>
                            <td class="text-end">
                                <form method="POST" action="{{ route('post-targets.retry', $target) }}">
                                    @csrf
                                    <button type="submit" class="btn btn-sm btn-warning">
                                        <i class="bi bi-arrow-repeat me-1"></i>Докатить
                                    </button>
                                </form>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
@endsection
