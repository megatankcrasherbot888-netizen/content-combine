@extends('layouts.app')

@section('title', $channel->exists ? 'Редактировать канал' : 'Добавить канал')

@section('content')
<div class="row justify-content-center">
    <div class="col-lg-7">
        <div class="d-flex justify-content-between align-items-center mb-3">
            <h1 class="h4 fw-bold mb-0">
                {{ $channel->exists ? 'Редактирование канала' : 'Новый канал' }}
            </h1>
            <a href="{{ route('channels.index') }}" class="btn btn-outline-secondary btn-sm">
                <i class="bi bi-arrow-left me-1"></i>К списку каналов
            </a>
        </div>

        <div class="card">
            <div class="card-body p-4">
                <form method="POST" action="{{ $channel->exists ? route('channels.update', $channel) : route('channels.store') }}">
                    @csrf
                    @if ($channel->exists)
                        @method('PUT')
                    @endif

                    <div class="mb-3">
                        <label for="platform" class="form-label">Площадка</label>
                        <select name="platform" id="platformSelect" class="form-select" required>
                            @foreach ($platforms as $key => $info)
                                <option value="{{ $key }}" @selected(old('platform', $channel->platform) === $key)>
                                    {{ $info['label'] }}
                                </option>
                            @endforeach
                        </select>
                    </div>

                    <div class="mb-3">
                        <label for="name" class="form-label">Название в интерфейсе</label>
                        <input type="text" name="name" id="name" value="{{ old('name', $channel->name) }}" class="form-control" placeholder="Например: Основной Telegram" required>
                    </div>

                    <div class="mb-3">
                        <label for="external_id" class="form-label">ID канала / группы / slug</label>
                        <input type="text" name="external_id" id="external_id" value="{{ old('external_id', $channel->external_id) }}" class="form-control" placeholder="@gryaznulki12, club244256809 или main-blog" required>
                    </div>

                    <div id="creds-telegram" class="platform-creds border rounded p-3 bg-light mb-3 d-none">
                        <h2 class="h6 fw-bold mb-3"><i class="bi bi-telegram me-1 text-info"></i>Учётные данные Telegram</h2>
                        <div class="mb-0">
                            <label for="bot_token" class="form-label">Bot Token</label>
                            <input type="password" name="bot_token" id="bot_token" class="form-control" autocomplete="new-password" data-lpignore="true" readonly onfocus="this.removeAttribute('readonly');"
                                placeholder="{{ isset($maskedCredentials['bot_token']) ? 'Текущий: '.$maskedCredentials['bot_token'].' (оставьте пустым, чтобы не менять)' : '123456:ABC-DEF...' }}">
                        </div>
                    </div>

                    <div id="creds-vk" class="platform-creds border rounded p-3 bg-light mb-3 d-none">
                        <h2 class="h6 fw-bold mb-3"><i class="bi bi-people-fill me-1 text-primary"></i>Учётные данные ВКонтакте</h2>
                        <div class="mb-3">
                            <label for="vk_mode" class="form-label">Режим публикации ВК</label>
                            @php
                                $vkMode = old('vk_mode', $channel->settings['vk_mode'] ?? 'wall');
                            @endphp
                            <select name="vk_mode" id="vk_mode" class="form-select">
                                <option value="wall" @selected($vkMode === 'wall')>Стена сообщества (wall)</option>
                                <option value="messages" @selected($vkMode === 'messages')>Сообщения сообщества (ключ группы)</option>
                            </select>
                            <div class="form-text">
                                Для стены нужен user-токен, а с обычным ключом сообщества работает режим «Сообщения сообщества».
                            </div>
                        </div>
                        <div class="mb-3">
                            <label for="peer_id" class="form-label">peer_id для режима сообщений (опционально)</label>
                            <input type="text" name="peer_id" id="peer_id" value="{{ old('peer_id', $channel->settings['peer_id'] ?? '') }}" class="form-control" placeholder="Например: 2000000001 или ID получателя">
                            <div class="form-text">
                                Указывается, если выбран режим «Сообщения сообщества» (ID беседы или пользователя, написавшего сообществу).
                            </div>
                        </div>
                        <div class="mb-3">
                            <label for="group_id" class="form-label">ID сообщества (число без club)</label>
                            <input type="text" name="group_id" id="group_id" value="{{ old('group_id', $maskedCredentials['group_id'] ?? '') }}" class="form-control" placeholder="244256809">
                        </div>
                        <div class="mb-0">
                            <label for="access_token" class="form-label">Access Token</label>
                            <input type="password" name="access_token" id="access_token" class="form-control" autocomplete="new-password" data-lpignore="true" readonly onfocus="this.removeAttribute('readonly');"
                                placeholder="{{ isset($maskedCredentials['access_token']) ? 'Текущий: '.$maskedCredentials['access_token'].' (оставьте пустым, чтобы не менять)' : 'Токен доступа ВК' }}">
                        </div>
                    </div>

                    <div id="creds-wordpress" class="platform-creds border rounded p-3 bg-light mb-3 d-none">
                        <h2 class="h6 fw-bold mb-3"><i class="bi bi-wordpress me-1 text-secondary"></i>Учётные данные WordPress</h2>
                        <div class="mb-3">
                            <label for="site_url" class="form-label">URL сайта</label>
                            <input type="url" name="site_url" id="site_url" value="{{ old('site_url', $maskedCredentials['site_url'] ?? '') }}" class="form-control" placeholder="https://example.com">
                        </div>
                        <div class="mb-3">
                            <label for="username" class="form-label">Логин пользователя WP</label>
                            <input type="text" name="username" id="username" value="{{ old('username', $maskedCredentials['username'] ?? '') }}" class="form-control">
                        </div>
                        <div class="mb-0">
                            <label for="app_password" class="form-label">Application Password</label>
                            <input type="password" name="app_password" id="app_password" class="form-control" autocomplete="new-password" data-lpignore="true" readonly onfocus="this.removeAttribute('readonly');"
                                placeholder="{{ isset($maskedCredentials['app_password']) ? 'Текущий: '.$maskedCredentials['app_password'].' (оставьте пустым, чтобы не менять)' : 'xxxx xxxx xxxx xxxx' }}">
                        </div>
                    </div>

                    <div id="creds-rss" class="platform-creds alert alert-light border small mb-3 d-none">
                        <i class="bi bi-rss me-1 text-warning"></i>Для RSS-ленты токены и пароли не требуются — фид генерируется автоматически.
                    </div>

                    <div class="form-check form-switch mb-4">
                        <input type="checkbox" name="is_active" id="is_active" class="form-check-input" value="1" @checked(old('is_active', $channel->is_active))>
                        <label for="is_active" class="form-check-label">Канал активен и доступен при создании постов</label>
                    </div>

                    <button type="submit" class="btn btn-primary">
                        <i class="bi bi-check2 me-1"></i>{{ $channel->exists ? 'Сохранить изменения' : 'Создать канал' }}
                    </button>
                </form>
            </div>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', () => {
    const select = document.getElementById('platformSelect');
    const panels = document.querySelectorAll('.platform-creds');

    function toggleCredentials() {
        const current = select.value;
        panels.forEach(panel => {
            panel.classList.toggle('d-none', panel.id !== 'creds-' + current);
        });
    }

    select.addEventListener('change', toggleCredentials);
    toggleCredentials();
});
</script>
@endpush
