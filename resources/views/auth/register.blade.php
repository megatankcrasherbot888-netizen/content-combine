@extends('layouts.app')

@section('title', 'Регистрация — Контент-комбайн')

@section('content')
<div class="row justify-content-center py-3">
    <div class="col-md-6 col-lg-5">
        <div class="card">
            <div class="card-body p-4">
                <h1 class="h4 fw-bold mb-1">Регистрация</h1>
                <p class="text-muted small mb-4">Создайте аккаунт и выберите свой часовой пояс</p>

                <form method="POST" action="{{ route('register') }}">
                    @csrf
                    <div class="mb-3">
                        <label for="name" class="form-label">Имя</label>
                        <input type="text" name="name" id="name" value="{{ old('name') }}" class="form-control" required autofocus>
                    </div>
                    <div class="mb-3">
                        <label for="email" class="form-label">Email</label>
                        <input type="email" name="email" id="email" value="{{ old('email') }}" class="form-control" required>
                    </div>
                    <div class="mb-3">
                        <label for="timezone" class="form-label">Часовой пояс</label>
                        <select name="timezone" id="timezone" class="form-select" required>
                            @foreach ($timezones as $tz => $label)
                                <option value="{{ $tz }}" @selected(old('timezone', 'Asia/Yekaterinburg') === $tz)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="mb-3">
                        <label for="password" class="form-label">Пароль</label>
                        <input type="password" name="password" id="password" class="form-control" required>
                    </div>
                    <div class="mb-3">
                        <label for="password_confirmation" class="form-label">Повтор пароля</label>
                        <input type="password" name="password_confirmation" id="password_confirmation" class="form-control" required>
                    </div>
                    <button type="submit" class="btn btn-primary w-100">Создать аккаунт</button>
                </form>
            </div>
        </div>
        <div class="text-center mt-3 small">
            Уже есть аккаунт? <a href="{{ route('login') }}">Войти</a>
        </div>
    </div>
</div>
@endsection
