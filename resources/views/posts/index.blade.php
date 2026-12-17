@extends('layouts.app')

@section('title', 'Посты — Контент-комбайн')

@section('content')
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h1 class="h3 fw-bold mb-1">Посты</h1>
        <p class="text-muted small mb-0">
            Все даты показаны в вашем часовом поясе: <strong>{{ $userTimezone }}</strong>
        </p>
    </div>
    <a href="{{ route('posts.create') }}" class="btn btn-primary">
        <i class="bi bi-plus-lg me-1"></i>Создать пост
    </a>
</div>

@php
    $filterItems = [
        null => 'Все',
        'draft' => 'Черновики',
        'scheduled' => 'Запланированы',
        'publishing' => 'Публикуются',
        'published' => 'Опубликованы',
        'partial_failed' => 'Частичный сбой',
        'failed' => 'Ошибка',
    ];
@endphp
<div class="d-flex flex-wrap gap-1 mb-4">
    @foreach ($filterItems as $statusKey => $statusLabel)
        <a href="{{ $statusKey ? route('posts.index', ['status' => $statusKey]) : route('posts.index') }}"
           class="btn btn-sm {{ $currentStatus === $statusKey ? 'btn-dark' : 'btn-outline-secondary' }}">
            {{ $statusLabel }}
        </a>
    @endforeach
</div>

@if ($posts->isEmpty())
    <div class="card">
        <div class="card-body text-center py-5">
            <i class="bi bi-journal-text display-5 text-muted"></i>
            <h2 class="h5 mt-3">Постов пока нет</h2>
            <p class="text-muted small mb-3">Создайте первый кросс-пост с проверкой лимитов под Telegram, ВК и RSS.</p>
            <a href="{{ route('posts.create') }}" class="btn btn-primary">Создать пост</a>
        </div>
    </div>
@else
    <div class="row g-3">
        @foreach ($posts as $post)
            @php
                $firstMedia = $post->media->first();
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
            <div class="col-md-6 col-xl-4">
                <div class="card h-100">
                    <div class="card-body d-flex flex-column">
                        <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                            <span class="badge {{ $statusMeta['class'] }}">{{ $statusMeta['label'] }}</span>
                            <small class="text-muted">
                                @if ($post->scheduled_at)
                                    <i class="bi bi-clock me-1"></i>{{ $timezoneService->formatForUser($post->scheduled_at, $userTimezone) }}
                                @else
                                    Создан: {{ $timezoneService->formatForUser($post->created_at, $userTimezone) }}
                                @endif
                            </small>
                        </div>

                        <div class="d-flex gap-3 mb-3">
                            @if ($firstMedia)
                                <img src="{{ $mediaStorage->url($firstMedia->path, $firstMedia->disk) }}"
                                     alt="{{ $firstMedia->original_name }}"
                                     class="rounded border thumb-preview flex-shrink-0">
                            @endif
                            <div class="flex-grow-1 overflow-hidden">
                                @if ($post->title)
                                    <h2 class="h6 fw-bold text-truncate mb-1">{{ $post->title }}</h2>
                                @endif
                                <p class="text-muted small mb-0">
                                    {{ \Illuminate\Support\Str::limit(strip_tags($post->body), 130) }}
                                </p>
                                @if ($post->media->count() > 1)
                                    <span class="badge text-bg-light border mt-2">
                                        <i class="bi bi-images me-1"></i>{{ $post->media->count() }} фото
                                    </span>
                                @endif
                            </div>
                        </div>

                        <div class="mt-auto">
                            <div class="d-flex flex-wrap gap-1 mb-3">
                                @foreach ($post->targets as $target)
                                    @php
                                        $platform = $target->channel?->platform ?? 'unknown';
                                        $pMeta = $platforms[$platform] ?? ['label' => $platform, 'icon' => 'bi-broadcast', 'badge_class' => 'bg-secondary'];
                                    @endphp
                                    <span class="badge {{ $pMeta['badge_class'] }}">
                                        <i class="bi {{ $pMeta['icon'] }} me-1"></i>{{ $target->channel?->name ?? $pMeta['label'] }}
                                    </span>
                                @endforeach
                            </div>

                            <div class="d-flex gap-2">
                                <a href="{{ route('posts.show', $post) }}" class="btn btn-sm btn-outline-primary flex-grow-1">
                                    Открыть
                                </a>
                                <a href="{{ route('posts.edit', $post) }}" class="btn btn-sm btn-outline-secondary" title="Редактировать">
                                    <i class="bi bi-pencil"></i>
                                </a>
                                <form method="POST" action="{{ route('posts.destroy', $post) }}" onsubmit="return confirm('Удалить этот пост?');">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn btn-sm btn-outline-danger" title="Удалить">
                                        <i class="bi bi-trash"></i>
                                    </button>
                                </form>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        @endforeach
    </div>

    <div class="mt-4">
        {{ $posts->links('pagination::bootstrap-5') }}
    </div>
@endif
@endsection
