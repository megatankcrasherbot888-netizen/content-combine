@extends('layouts.app')

@section('title', 'Аналитика публикаций — Контент-комбайн')

@section('content')
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h1 class="h3 fw-bold mb-1"><i class="bi bi-bar-chart-line me-2 text-primary"></i>Аналитика публикаций</h1>
        <p class="text-muted small mb-0">
            Срезы просмотров, реакций и подписчиков · Часовой пояс: <strong>{{ $userTimezone }}</strong>
        </p>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <button type="button" class="btn btn-outline-primary" id="aiInsightsBtn">
            <i class="bi bi-stars me-1"></i>AI-разбор аналитики (GigaChat)
        </button>
        <form method="POST" action="{{ route('analytics.collect') }}">
            @csrf
            <button type="submit" class="btn btn-primary">
                <i class="bi bi-arrow-repeat me-1"></i>Собрать метрики сейчас
            </button>
        </form>
    </div>
</div>

<div id="aiInsightsCard" class="card border-primary-subtle mb-4 d-none">
    <div class="card-header bg-primary-subtle py-2 px-3 d-flex justify-content-between align-items-center">
        <span class="fw-semibold small text-primary-emphasis"><i class="bi bi-stars me-1"></i>Рекомендации GigaChat</span>
        <span id="aiInsightsSpinner" class="spinner-border spinner-border-sm text-primary d-none" role="status"></span>
    </div>
    <div class="card-body small" id="aiInsightsBody"></div>
</div>

<div class="card mb-4">
    <div class="card-body py-2 px-3">
        <form method="GET" action="{{ route('analytics.index') }}" class="d-flex flex-wrap align-items-center gap-2">
            <span class="small text-muted me-1">Период:</span>
            @foreach ([7 => '7 дней', 30 => '30 дней', 90 => '90 дней'] as $d => $label)
                <a href="{{ route('analytics.index', array_filter(['days' => $d, 'channel_id' => $currentChannelId])) }}"
                   class="btn btn-sm {{ $days === $d ? 'btn-dark' : 'btn-outline-secondary' }}">
                    {{ $label }}
                </a>
            @endforeach

            <input type="hidden" name="days" value="{{ $days }}">
            <select name="channel_id" class="form-select form-select-sm ms-md-auto" style="width: auto;" onchange="this.form.submit()">
                <option value="">Все каналы</option>
                @foreach ($channels as $ch)
                    <option value="{{ $ch->id }}" @selected($currentChannelId === $ch->id)>{{ $ch->name }}</option>
                @endforeach
            </select>
        </form>
    </div>
</div>

<div class="row g-3 mb-4">
    <div class="col-sm-6 col-xl-3">
        <div class="card h-100">
            <div class="card-body">
                <div class="text-muted small mb-1"><i class="bi bi-send-check me-1 text-primary"></i>Опубликовано целей</div>
                <div class="display-6 fw-bold">{{ $kpis['published_count'] }}</div>
            </div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="card h-100">
            <div class="card-body">
                <div class="text-muted small mb-1"><i class="bi bi-eye me-1 text-info"></i>Суммарные просмотры</div>
                <div class="display-6 fw-bold">{{ number_format($kpis['total_views'], 0, ',', ' ') }}</div>
            </div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="card h-100">
            <div class="card-body">
                <div class="text-muted small mb-1"><i class="bi bi-heart me-1 text-danger"></i>Вовлечённость</div>
                <div class="display-6 fw-bold">{{ number_format($kpis['total_engagement'], 0, ',', ' ') }}</div>
                <div class="small text-muted">лайки + репосты + комменты</div>
            </div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="card h-100">
            <div class="card-body">
                <div class="text-muted small mb-1"><i class="bi bi-people me-1 text-success"></i>Подписчики по каналам</div>
                <div class="display-6 fw-bold">{{ number_format($kpis['total_subscribers'], 0, ',', ' ') }}</div>
            </div>
        </div>
    </div>
</div>

@if (! $hasMetrics)
    <div class="alert alert-info d-flex flex-wrap align-items-center justify-content-between gap-2 mb-4">
        <div>
            <i class="bi bi-info-circle me-1"></i>
            По выбранному периоду пока нет сохранённых срезов метрик. Нажмите кнопку справа, чтобы подтянуть свежие просмотры и подписчиков.
        </div>
        <form method="POST" action="{{ route('analytics.collect') }}">
            @csrf
            <button type="submit" class="btn btn-sm btn-primary">Собрать метрики сейчас</button>
        </form>
    </div>
@endif

<div class="row g-4 mb-4">
    <div class="col-lg-7">
        <div class="card h-100">
            <div class="card-header bg-white py-3">
                <h2 class="h6 fw-bold mb-0">Динамика просмотров по датам ({{ $userTimezone }})</h2>
            </div>
            <div class="card-body">
                @if (count($chartTimelineLabels) > 0)
                    <canvas id="viewsTimelineChart" height="120"></canvas>
                @else
                    <p class="text-muted small mb-0 text-center py-5">Недостаточно данных для построения графика динамики.</p>
                @endif
            </div>
        </div>
    </div>

    <div class="col-lg-5">
        <div class="card h-100">
            <div class="card-header bg-white py-3">
                <h2 class="h6 fw-bold mb-0">Охваты в разрезе площадок</h2>
            </div>
            <div class="card-body">
                <canvas id="platformsChart" height="165"></canvas>
            </div>
        </div>
    </div>
</div>

<div class="card">
    <div class="card-header bg-white py-3">
        <h2 class="h6 fw-bold mb-0">Охваты по публикациям</h2>
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light">
                <tr>
                    <th>Пост</th>
                    <th>Площадка / Канал</th>
                    <th class="text-end">Просмотры</th>
                    <th class="text-end">Лайки</th>
                    <th class="text-end">Репосты</th>
                    <th class="text-end">Комменты</th>
                    <th class="text-end">Подписчики</th>
                    <th>Замер ({{ $userTimezone }})</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($targets as $target)
                    @php
                        $p = $target->post;
                        $ch = $target->channel;
                        $plat = $ch?->platform ?? 'unknown';
                        $pMeta = $platforms[$plat] ?? ['label' => $plat, 'icon' => 'bi-broadcast', 'badge_class' => 'bg-secondary'];
                        $m = $target->latestMetric;
                    @endphp
                    <tr>
                        <td>
                            @if ($p)
                                <a href="{{ route('posts.show', $p) }}" class="fw-semibold text-decoration-none">
                                    {{ $p->title ?: \Illuminate\Support\Str::limit(strip_tags($p->body), 50) }}
                                </a>
                            @else
                                <span class="text-muted">Удалённый пост</span>
                            @endif
                        </td>
                        <td>
                            <span class="badge {{ $pMeta['badge_class'] }}">
                                <i class="bi {{ $pMeta['icon'] }} me-1"></i>{{ $ch?->name ?? $pMeta['label'] }}
                            </span>
                        </td>
                        <td class="text-end fw-semibold">{{ $m ? number_format($m->views, 0, ',', ' ') : '—' }}</td>
                        <td class="text-end">{{ $m ? $m->likes : '—' }}</td>
                        <td class="text-end">{{ $m ? $m->reposts : '—' }}</td>
                        <td class="text-end">{{ $m ? $m->comments : '—' }}</td>
                        <td class="text-end">{{ $m && $m->subscribers_count !== null ? number_format($m->subscribers_count, 0, ',', ' ') : '—' }}</td>
                        <td class="small text-muted">
                            {{ $m ? $timezoneService->formatForUser($m->collected_at, $userTimezone) : 'Ещё не собирались' }}
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8" class="text-center text-muted py-4">
                            Опубликованных постов за выбранный период не найдено.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection

@push('scripts')
<script src="https://cdn.jsdelivr.net/npm/chart.js@4/dist/chart.umd.min.js"></script>
<script>
document.addEventListener('DOMContentLoaded', () => {
    const timelineLabels = @json($chartTimelineLabels);
    const timelineValues = @json($chartTimelineValues);
    const platformLabels = @json($chartPlatformLabels);
    const platformValues = @json($chartPlatformValues);

    const timelineEl = document.getElementById('viewsTimelineChart');
    if (timelineEl && timelineLabels.length > 0) {
        new Chart(timelineEl, {
            type: 'line',
            data: {
                labels: timelineLabels,
                datasets: [{
                    label: 'Просмотры',
                    data: timelineValues,
                    borderColor: '#0d6efd',
                    backgroundColor: 'rgba(13, 110, 253, 0.12)',
                    fill: true,
                    tension: 0.3,
                }]
            },
            options: {
                responsive: true,
                plugins: { legend: { display: false } },
                scales: { y: { beginAtZero: true } }
            }
        });
    }

    const platformEl = document.getElementById('platformsChart');
    if (platformEl) {
        new Chart(platformEl, {
            type: 'bar',
            data: {
                labels: platformLabels,
                datasets: [{
                    label: 'Просмотры',
                    data: platformValues,
                    backgroundColor: ['#0dcaf0', '#0d6efd', '#ffc107', '#6c757d'],
                    borderRadius: 6,
                }]
            },
            options: {
                responsive: true,
                plugins: { legend: { display: false } },
                scales: { y: { beginAtZero: true } }
            }
        });
    }

    // AI-разбор аналитики (GigaChat)
    const aiBtn = document.getElementById('aiInsightsBtn');
    const aiCard = document.getElementById('aiInsightsCard');
    const aiSpinner = document.getElementById('aiInsightsSpinner');
    const aiBody = document.getElementById('aiInsightsBody');
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content')
        || document.querySelector('input[name="_token"]')?.value
        || '';

    aiBtn?.addEventListener('click', async () => {
        if (!aiCard || !aiBody) return;
        aiCard.classList.remove('d-none');
        aiSpinner?.classList.remove('d-none');
        aiBody.innerHTML = '<span class="text-muted">Анализирую показатели публикаций через GigaChat…</span>';
        aiBtn.disabled = true;

        try {
            const resp = await fetch('{{ route('analytics.ai-insights') }}', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                },
                body: JSON.stringify({
                    days: {{ (int) $days }},
                    channel_id: @json($currentChannelId),
                }),
            });
            const data = await resp.json();

            if (!resp.ok || !data.ok) {
                aiBody.innerHTML = '';
                const err = document.createElement('div');
                err.className = 'text-danger';
                err.textContent = data.message || 'Не удалось получить рекомендации от GigaChat.';
                aiBody.appendChild(err);
                return;
            }

            aiBody.innerHTML = data.insights_html || '';
        } catch (err) {
            aiBody.innerHTML = '<div class="text-danger">Ошибка сети при обращении к GigaChat.</div>';
        } finally {
            aiSpinner?.classList.add('d-none');
            aiBtn.disabled = false;
        }
    });
});
</script>
@endpush
