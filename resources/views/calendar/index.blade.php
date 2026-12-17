@extends('layouts.app')

@section('title', 'Календарь публикаций — Контент-комбайн')

@push('styles')
<style>
    .calendar-table th {
        width: 14.28%;
        font-size: 0.8rem;
        text-transform: uppercase;
        letter-spacing: 0.03em;
    }
    .calendar-cell {
        height: 140px;
        vertical-align: top;
        padding: 0.45rem !important;
    }
    .calendar-cell.out-month {
        background-color: #f8f9fa;
        opacity: 0.65;
    }
    .calendar-cell.is-today {
        background-color: #eef5ff;
        outline: 2px solid #0d6efd;
        outline-offset: -2px;
    }
    .calendar-event {
        display: block;
        border-left: 3px solid #6c757d;
        background: #fff;
        border-radius: 0.25rem;
        padding: 0.25rem 0.4rem;
        margin-bottom: 0.35rem;
        text-decoration: none;
        color: inherit;
        box-shadow: 0 1px 2px rgba(0, 0, 0, 0.05);
        font-size: 0.78rem;
    }
    .calendar-event:hover {
        background-color: #f1f5f9;
    }
    .status-border-draft { border-left-color: #6c757d; }
    .status-border-scheduled { border-left-color: #0d6efd; }
    .status-border-publishing { border-left-color: #ffc107; }
    .status-border-published { border-left-color: #198754; }
    .status-border-partial_failed { border-left-color: #fd7e14; }
    .status-border-failed { border-left-color: #dc3545; }
</style>
@endpush

@section('content')
@php
    $statusMeta = [
        'draft' => ['label' => 'Черновик', 'dot' => 'bg-secondary'],
        'scheduled' => ['label' => 'Запланирован', 'dot' => 'bg-primary'],
        'publishing' => ['label' => 'Публикуется', 'dot' => 'bg-warning'],
        'published' => ['label' => 'Опубликован', 'dot' => 'bg-success'],
        'partial_failed' => ['label' => 'Частичный сбой', 'dot' => 'bg-warning text-dark'],
        'failed' => ['label' => 'Ошибка', 'dot' => 'bg-danger'],
    ];
@endphp

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h1 class="h3 fw-bold mb-1"><i class="bi bi-calendar3 me-2 text-primary"></i>Календарь публикаций</h1>
        <p class="text-muted small mb-0">
            Часовой пояс: <strong>{{ $userTimezone }} ({{ $timezoneOffset }})</strong>
        </p>
    </div>
    <a href="{{ route('posts.create') }}" class="btn btn-primary">
        <i class="bi bi-plus-lg me-1"></i>Создать пост
    </a>
</div>

<div class="card mb-4">
    <div class="card-body py-2 px-3">
        <div class="row g-2 align-items-center">
            <div class="col-md-5 d-flex align-items-center gap-2">
                <a href="{{ route('calendar.index', array_filter(['month' => $prevMonth, 'status' => $currentStatus, 'channel_id' => $currentChannelId])) }}"
                   class="btn btn-sm btn-outline-secondary">
                    <i class="bi bi-arrow-left"></i> Пред. месяц
                </a>
                <a href="{{ route('calendar.index', array_filter(['month' => $todayMonth, 'status' => $currentStatus, 'channel_id' => $currentChannelId])) }}"
                   class="btn btn-sm btn-outline-primary">
                    Текущий месяц
                </a>
                <a href="{{ route('calendar.index', array_filter(['month' => $nextMonth, 'status' => $currentStatus, 'channel_id' => $currentChannelId])) }}"
                   class="btn btn-sm btn-outline-secondary">
                    След. месяц <i class="bi bi-arrow-right"></i>
                </a>
                <span class="fw-bold ms-2">{{ $monthTitle }}</span>
            </div>

            <div class="col-md-7">
                <form method="GET" action="{{ route('calendar.index') }}" class="d-flex flex-wrap justify-content-md-end gap-2">
                    <input type="hidden" name="month" value="{{ $currentMonth }}">
                    <select name="status" class="form-select form-select-sm" style="width: auto;" onchange="this.form.submit()">
                        <option value="">Все статусы</option>
                        @foreach ($statusMeta as $key => $meta)
                            <option value="{{ $key }}" @selected($currentStatus === $key)>{{ $meta['label'] }}</option>
                        @endforeach
                    </select>
                    <select name="channel_id" class="form-select form-select-sm" style="width: auto;" onchange="this.form.submit()">
                        <option value="">Все каналы</option>
                        @foreach ($channels as $ch)
                            <option value="{{ $ch->id }}" @selected($currentChannelId === $ch->id)>{{ $ch->name }}</option>
                        @endforeach
                    </select>
                    @if ($currentStatus || $currentChannelId)
                        <a href="{{ route('calendar.index', ['month' => $currentMonth]) }}" class="btn btn-sm btn-link text-decoration-none">Сбросить</a>
                    @endif
                </form>
            </div>
        </div>
    </div>
</div>

<div class="row g-4">
    <div class="col-xl-9">
        <div class="card">
            <div class="table-responsive">
                <table class="table table-bordered calendar-table mb-0">
                    <thead class="table-light text-center">
                        <tr>
                            <th>Пн</th>
                            <th>Вт</th>
                            <th>Ср</th>
                            <th>Чт</th>
                            <th>Пт</th>
                            <th>Сб</th>
                            <th>Вс</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($weeks as $week)
                            <tr>
                                @foreach ($week as $day)
                                    <td class="calendar-cell {{ $day['in_month'] ? '' : 'out-month' }} {{ $day['is_today'] ? 'is-today' : '' }}">
                                        <div class="d-flex justify-content-between align-items-center mb-1">
                                            <span class="small fw-semibold {{ $day['is_today'] ? 'text-primary' : 'text-muted' }}">
                                                {{ $day['date']->day }}
                                            </span>
                                            @if (count($day['events']) > 0)
                                                <span class="badge text-bg-light border">{{ count($day['events']) }}</span>
                                            @endif
                                        </div>

                                        @foreach ($day['events'] as $event)
                                            @php
                                                $p = $event['post'];
                                                $title = $p->title ?: \Illuminate\Support\Str::limit(strip_tags($p->body), 32);
                                            @endphp
                                            <a href="{{ route('posts.show', $p) }}" class="calendar-event status-border-{{ $p->status }}">
                                                <div class="d-flex justify-content-between align-items-center mb-1">
                                                    <span class="fw-bold">{{ $event['local_time'] }}</span>
                                                    <span class="d-inline-flex gap-1">
                                                        @foreach ($p->targets as $t)
                                                            @php
                                                                $plat = $t->channel?->platform ?? '';
                                                                $icon = $platforms[$plat]['icon'] ?? 'bi-broadcast';
                                                            @endphp
                                                            <i class="bi {{ $icon }} text-muted" title="{{ $t->channel?->name }}"></i>
                                                        @endforeach
                                                    </span>
                                                </div>
                                                <div class="text-truncate">{{ $title }}</div>
                                            </a>
                                        @endforeach
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="col-xl-3">
        <div class="card">
            <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                <h2 class="h6 fw-bold mb-0"><i class="bi bi-exclamation-triangle text-danger me-1"></i>Требуют внимания</h2>
                <span class="badge text-bg-danger">{{ $attentionPosts->count() }}</span>
            </div>
            <div class="card-body">
                @if ($attentionPosts->isEmpty())
                    <p class="text-muted small mb-0">Нет постов с ошибками или частичным сбоем.</p>
                @else
                    <div class="d-flex flex-column gap-3">
                        @foreach ($attentionPosts as $badPost)
                            <div class="border rounded p-2 bg-light">
                                <div class="d-flex justify-content-between align-items-center mb-1">
                                    <span class="badge {{ $badPost->status === 'partial_failed' ? 'text-bg-warning' : 'text-bg-danger' }}">
                                        {{ $badPost->status === 'partial_failed' ? 'Частичный сбой' : 'Ошибка' }}
                                    </span>
                                    <small class="text-muted">#{{ $badPost->id }}</small>
                                </div>
                                <a href="{{ route('posts.show', $badPost) }}" class="fw-semibold small d-block text-truncate text-decoration-none mb-2">
                                    {{ $badPost->title ?: \Illuminate\Support\Str::limit(strip_tags($badPost->body), 48) }}
                                </a>
                                <form method="POST" action="{{ route('posts.retry-failed', $badPost) }}">
                                    @csrf
                                    <button type="submit" class="btn btn-sm btn-warning w-100">
                                        <i class="bi bi-arrow-repeat me-1"></i>Докатить
                                    </button>
                                </form>
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>
        </div>
    </div>
</div>
@endsection
