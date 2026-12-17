@extends('layouts.app')

@section('title', 'Каналы — Контент-комбайн')

@section('content')
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <div>
        <h1 class="h3 fw-bold mb-1">Подключённые каналы</h1>
        <p class="text-muted small mb-0">Управляйте площадками для кросс-постинга и их учётными данными</p>
    </div>
    <a href="{{ route('channels.create') }}" class="btn btn-primary">
        <i class="bi bi-plus-lg me-1"></i>Добавить канал
    </a>
</div>

@if ($channels->isEmpty())
    <div class="card">
        <div class="card-body text-center py-5">
            <i class="bi bi-diagram-3 display-5 text-muted"></i>
            <h2 class="h5 mt-3">Каналы ещё не добавлены</h2>
            <p class="text-muted small mb-3">Подключите Telegram, ВКонтакте, RSS или WordPress, чтобы публиковать посты.</p>
            <a href="{{ route('channels.create') }}" class="btn btn-primary">Добавить первый канал</a>
        </div>
    </div>
@else
    <div class="card">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Площадка</th>
                        <th>Название</th>
                        <th>ID / Slug</th>
                        <th>Учётные данные</th>
                        <th>Статус</th>
                        <th class="text-end">Действия</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($channels as $channel)
                        @php
                            $meta = $platforms[$channel->platform] ?? ['label' => $channel->platform, 'icon' => 'bi-broadcast', 'badge_class' => 'bg-secondary'];
                            $creds = $channel->credentials ?? [];
                        @endphp
                        <tr>
                            <td>
                                <span class="badge {{ $meta['badge_class'] }}">
                                    <i class="bi {{ $meta['icon'] }} me-1"></i>{{ $meta['label'] }}
                                </span>
                            </td>
                            <td class="fw-semibold">{{ $channel->name }}</td>
                            <td><code>{{ $channel->external_id }}</code></td>
                            <td class="small text-muted">
                                @if ($channel->platform === 'telegram')
                                    Токен: <code>{{ \App\Http\Controllers\ChannelController::maskToken($creds['bot_token'] ?? null) }}</code>
                                @elseif ($channel->platform === 'vk')
                                    @php
                                        $vkMode = $channel->settings['vk_mode'] ?? 'wall';
                                    @endphp
                                    <span class="badge text-bg-light border me-1">
                                        {{ $vkMode === 'messages' ? 'Сообщения (messages)' : 'Стена (wall)' }}
                                    </span>
                                    Группа: <code>{{ $creds['group_id'] ?? $channel->external_id }}</code>,
                                    токен: <code>{{ \App\Http\Controllers\ChannelController::maskToken($creds['access_token'] ?? null) }}</code>
                                @elseif ($channel->platform === 'wordpress')
                                    URL: <code>{{ $creds['site_url'] ?? 'не задан' }}</code>,
                                    пароль: <code>{{ \App\Http\Controllers\ChannelController::maskToken($creds['app_password'] ?? null) }}</code>
                                @else
                                    <a href="{{ route('rss.feed', ['slug' => $channel->external_id]) }}" target="_blank" rel="noopener" class="text-decoration-none">
                                        <i class="bi bi-rss me-1 text-warning"></i>/rss/{{ $channel->external_id }}
                                        <i class="bi bi-box-arrow-up-right ms-1 small"></i>
                                    </a>
                                @endif
                            </td>
                            <td>
                                @if ($channel->is_active)
                                    <span class="badge text-bg-success">Активен</span>
                                @else
                                    <span class="badge text-bg-secondary">Отключён</span>
                                @endif
                            </td>
                            <td class="text-end">
                                <div class="d-inline-flex gap-1">
                                    <a href="{{ route('channels.edit', $channel) }}" class="btn btn-sm btn-outline-primary" title="Редактировать">
                                        <i class="bi bi-pencil"></i>
                                    </a>
                                    <form method="POST" action="{{ route('channels.destroy', $channel) }}" onsubmit="return confirm('Удалить этот канал?');">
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
    </div>
@endif
@endsection
