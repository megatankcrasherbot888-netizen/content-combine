@extends('layouts.app')

@section('title', ($post->title ?: 'Пост #'.$post->id).' — Контент-комбайн')

@section('content')
@php
    $statusBadges = [
        'draft' => ['label' => 'Черновик', 'class' => 'text-bg-secondary'],
        'scheduled' => ['label' => 'Запланирован', 'class' => 'text-bg-primary'],
        'publishing' => ['label' => 'Публикуется', 'class' => 'text-bg-info'],
        'published' => ['label' => 'Опубликован', 'class' => 'text-bg-success'],
        'partial_failed' => ['label' => 'Частично с ошибкой', 'class' => 'text-bg-warning'],
        'failed' => ['label' => 'Ошибка', 'class' => 'text-bg-danger'],
    ];
    $statusMeta = $statusBadges[$post->status] ?? ['label' => $post->status, 'class' => 'text-bg-secondary'];
@endphp

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <div>
        <div class="d-flex align-items-center gap-2 mb-1">
            <span class="badge {{ $statusMeta['class'] }}">{{ $statusMeta['label'] }}</span>
            <span class="text-muted small">Пост #{{ $post->id }}</span>
        </div>
        <h1 class="h3 fw-bold mb-0">{{ $post->title ?: 'Публикация без заголовка' }}</h1>
    </div>
    <div class="d-flex gap-2">
        <a href="{{ route('posts.index') }}" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-arrow-left me-1"></i>Все посты
        </a>
        <a href="{{ route('posts.edit', $post) }}" class="btn btn-outline-primary btn-sm">
            <i class="bi bi-pencil me-1"></i>Редактировать
        </a>
        <form method="POST" action="{{ route('posts.destroy', $post) }}" onsubmit="return confirm('Удалить этот пост и все его медиафайлы?');">
            @csrf
            @method('DELETE')
            <button type="submit" class="btn btn-outline-danger btn-sm">
                <i class="bi bi-trash me-1"></i>Удалить
            </button>
        </form>
    </div>
</div>

<div class="row g-4">
    <div class="col-lg-6">
        <div class="card mb-4">
            <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                <h2 class="h6 fw-bold mb-0">Исходный текст</h2>
                <small class="text-muted">
                    @if ($post->scheduled_at)
                        Запланирован ({{ $userTimezone }}): <strong>{{ $timezoneService->formatForUser($post->scheduled_at, $userTimezone) }}</strong>
                    @else
                        Создан ({{ $userTimezone }}): {{ $timezoneService->formatForUser($post->created_at, $userTimezone) }}
                    @endif
                </small>
            </div>
            <div class="card-body">
                <div class="white-space-pre-line" style="white-space: pre-line;">{{ $post->body }}</div>
            </div>
        </div>

        @if ($mediaItems->isNotEmpty())
            <div class="card">
                <div class="card-header bg-white py-3">
                    <h2 class="h6 fw-bold mb-0"><i class="bi bi-images me-2 text-primary"></i>Медиафайлы в MinIO S3 ({{ $mediaItems->count() }})</h2>
                </div>
                <div class="card-body">
                    <div class="row g-3">
                        @foreach ($mediaItems as $item)
                            <div class="col-sm-6">
                                <div class="border rounded p-2 bg-light h-100">
                                    <a href="{{ $item['url'] }}" target="_blank" rel="noopener">
                                        <img src="{{ $item['url'] }}" alt="{{ $item['model']->original_name }}" class="img-fluid rounded mb-2" style="max-height: 200px; width: 100%; object-fit: cover;">
                                    </a>
                                    <div class="small text-truncate fw-semibold">{{ $item['model']->original_name }}</div>
                                    <div class="small text-muted">{{ number_format($item['model']->size / 1024, 1) }} КБ · {{ $item['model']->mime_type }}</div>
                                </div>
                            </div>
                        @endforeach
                    </div>
                </div>
            </div>
        @endif
    </div>

    <div class="col-lg-6">
        <div class="card">
            <div class="card-header bg-white py-3">
                <h2 class="h6 fw-bold mb-0"><i class="bi bi-send-check me-2 text-primary"></i>Целевые площадки (post_targets)</h2>
            </div>
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Площадка / Канал</th>
                            <th>Статус</th>
                            <th>Адаптированный текст</th>
                            <th>Ключ идемпотентности</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($post->targets as $target)
                            @php
                                $platform = $target->channel?->platform ?? 'unknown';
                                $pMeta = $platforms[$platform] ?? ['label' => $platform, 'icon' => 'bi-broadcast', 'badge_class' => 'bg-secondary'];
                            @endphp
                            <tr>
                                <td>
                                    <span class="badge {{ $pMeta['badge_class'] }} mb-1">
                                        <i class="bi {{ $pMeta['icon'] }} me-1"></i>{{ $pMeta['label'] }}
                                    </span>
                                    <div class="small fw-semibold">{{ $target->channel?->name }}</div>
                                </td>
                                <td><span class="badge text-bg-light border">{{ $target->status }}</span></td>
                                <td class="small" style="max-width: 240px;">
                                    <div class="text-truncate" title="{{ $target->adapted_body }}">{{ $target->adapted_body }}</div>
                                </td>
                                <td class="small">
                                    <code title="{{ $target->idempotency_key }}">{{ \Illuminate\Support\Str::limit($target->idempotency_key, 16) }}</code>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
@endsection
