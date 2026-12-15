@extends('layouts.app')

@section('title', 'Вход в систему — Контент-комбайн')

@section('content')
<div class="row justify-content-center py-4">
    <div class="col-md-5 col-lg-4">
        <div class="card">
            <div class="card-body p-4">
                <h1 class="h4 fw-bold mb-1">Вход</h1>
                <p class="text-muted small mb-4">Кросс-постинг и аналитика публикаций</p>

                <form method="POST" action="{{ route('login') }}">
                    @csrf
                    <div class="mb-3">
                        <label for="email" class="form-label">Email</label>
                        <input type="email" name="email" id="email" value="{{ old('email') }}" class="form-control" required autofocus>
                    </div>
                    <div class="mb-3">
                        <label for="password" class="form-label">Пароль</label>
                        <input type="password" name="password" id="password" class="form-control" required>
                    </div>
                    <div class="form-check mb-3">
                        <input type="checkbox" name="remember" id="remember" class="form-check-input" value="1">
                        <label for="remember" class="form-check-label small">Запомнить меня</label>
                    </div>
                    <button type="submit" class="btn btn-primary w-100">Войти</button>
                </form>

                <div class="alert alert-light border mt-4 mb-0 small">
                    <div class="fw-semibold mb-1"><i class="bi bi-info-circle me-1"></i>Демо-доступ:</div>
                    <div>Email: <code>demo@example.com</code></div>
                    <div>Пароль: <code>password123</code></div>
                </div>
            </div>
        </div>
        <div class="text-center mt-3 small">
            Нет аккаунта? <a href="{{ route('register') }}">Зарегистрироваться</a>
        </div>
    </div>
</div>
@endsection
