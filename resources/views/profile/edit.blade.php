@extends('layouts.app')

@section('title', 'Профиль и часовой пояс')

@section('content')
<div class="row justify-content-center g-4">
    <div class="col-lg-7">
        <div class="card mb-4">
            <div class="card-header bg-white py-3">
                <h1 class="h5 mb-0 fw-bold"><i class="bi bi-person-gear me-2 text-primary"></i>Настройки профиля</h1>
            </div>
            <div class="card-body p-4">
                <div class="alert alert-info d-flex align-items-center justify-content-between small">
                    <div>
                        <i class="bi bi-clock me-1"></i>
                        Текущий часовой пояс: <strong>{{ $user->timezone }} ({{ $offsetLabel }})</strong>
                    </div>
                    <div>Местное время: <strong>{{ $currentLocalTime }}</strong></div>
                </div>

                <form method="POST" action="{{ route('profile.update') }}">
                    @csrf
                    @method('PUT')

                    <div class="mb-3">
                        <label for="name" class="form-label">Имя</label>
                        <input type="text" name="name" id="name" value="{{ old('name', $user->name) }}" class="form-control" required>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">Email</label>
                        <input type="email" value="{{ $user->email }}" class="form-control" disabled>
                    </div>

                    <div class="mb-4">
                        <label for="timezone" class="form-label">Часовой пояс для расписания и отображения дат</label>
                        <select name="timezone" id="timezone" class="form-select" required>
                            @foreach ($timezones as $tz => $label)
                                <option value="{{ $tz }}" @selected(old('timezone', $user->timezone) === $tz)>{{ $label }}</option>
                            @endforeach
                        </select>
                        <div class="form-text">
                            Все даты публикаций сохраняются в базе данных в UTC и автоматически переводятся в выбранный часовой пояс.
                        </div>
                    </div>

                    <button type="submit" class="btn btn-primary">
                        <i class="bi bi-check2 me-1"></i>Сохранить настройки
                    </button>
                </form>
            </div>
        </div>

        <div class="card">
            <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                <h2 class="h5 mb-0 fw-bold"><i class="bi bi-key me-2 text-primary"></i>API-токены (для Swagger и внешних клиентов)</h2>
                <a href="{{ route('api.documentation') }}" target="_blank" rel="noopener" class="btn btn-sm btn-outline-primary">
                    <i class="bi bi-box-arrow-up-right me-1"></i>Открыть Swagger UI
                </a>
            </div>
            <div class="card-body p-4">
                @if (session('new_api_token'))
                    <div class="alert alert-success">
                        <div class="fw-semibold mb-1">
                            Токен «{{ session('new_api_token_name') }}» выпущен! Скопируйте его сейчас — повторно он показан не будет:
                        </div>
                        <div class="input-group input-group-sm my-2">
                            <input type="text" id="newApiTokenValue" class="form-control font-monospace" value="{{ session('new_api_token') }}" readonly>
                            <button type="button" class="btn btn-success" id="copyApiTokenBtn">
                                <i class="bi bi-clipboard me-1"></i>Скопировать
                            </button>
                        </div>
                        <a href="{{ route('api.documentation') }}" target="_blank" rel="noopener" class="small fw-semibold">
                            Открыть Swagger UI →
                        </a>
                    </div>
                @endif

                <form method="POST" action="{{ route('profile.tokens.store') }}" class="row g-2 align-items-end mb-4">
                    @csrf
                    <div class="col-sm-8">
                        <label for="token_name" class="form-label small fw-semibold">Название токена</label>
                        <input type="text" name="token_name" id="token_name" value="{{ old('token_name', 'Swagger') }}" class="form-control" required>
                    </div>
                    <div class="col-sm-4">
                        <button type="submit" class="btn btn-primary w-100">
                            <i class="bi bi-plus-lg me-1"></i>Выпустить токен
                        </button>
                    </div>
                </form>

                @if ($apiTokens->isEmpty())
                    <p class="text-muted small mb-0">У вас пока нет активных API-токенов.</p>
                @else
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th>Название</th>
                                    <th>Создан</th>
                                    <th>Последнее использование</th>
                                    <th class="text-end">Действие</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($apiTokens as $token)
                                    <tr>
                                        <td class="fw-semibold">{{ $token->name }}</td>
                                        <td class="small text-muted">{{ $timezoneService->formatForUser($token->created_at, $user->timezone) }}</td>
                                        <td class="small text-muted">
                                            {{ $token->last_used_at ? $timezoneService->formatForUser($token->last_used_at, $user->timezone) : 'Не использовался' }}
                                        </td>
                                        <td class="text-end">
                                            <form method="POST" action="{{ route('profile.tokens.destroy', $token) }}" onsubmit="return confirm('Отозвать этот токен?');">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="btn btn-sm btn-outline-danger">Отозвать</button>
                                            </form>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script>
document.getElementById('copyApiTokenBtn')?.addEventListener('click', (e) => {
    const btn = e.currentTarget;
    const input = document.getElementById('newApiTokenValue');
    if (!input) return;
    input.select();
    if (navigator.clipboard?.writeText) {
        navigator.clipboard.writeText(input.value).catch(() => document.execCommand('copy'));
    } else {
        document.execCommand('copy');
    }
    const original = btn.innerHTML;
    btn.innerHTML = '<i class="bi bi-check2 me-1"></i>Скопировано!';
    setTimeout(() => { btn.innerHTML = original; }, 2000);
});
</script>
@endpush
