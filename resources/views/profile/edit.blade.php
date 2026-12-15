@extends('layouts.app')

@section('title', 'Профиль и часовой пояс')

@section('content')
<div class="row justify-content-center">
    <div class="col-lg-7">
        <div class="card">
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
    </div>
</div>
@endsection
