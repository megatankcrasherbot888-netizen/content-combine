<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Контент-комбайн')</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <style>
        body {
            background-color: #f4f6f9;
        }
        .navbar-brand {
            font-weight: 700;
            letter-spacing: -0.02em;
        }
        .card {
            border: 1px solid rgba(15, 23, 42, 0.08);
            box-shadow: 0 2px 10px rgba(15, 23, 42, 0.03);
        }
        .nav-link.active {
            font-weight: 600;
        }
        .thumb-preview {
            width: 96px;
            height: 96px;
            object-fit: cover;
        }
    </style>
    @stack('styles')
</head>
<body>
<nav class="navbar navbar-expand-xl navbar-dark bg-dark border-bottom border-secondary-subtle">
    <div class="container-fluid px-3 px-lg-4">
        <a class="navbar-brand d-flex align-items-center gap-2" href="{{ auth()->check() ? route('posts.index') : route('login') }}">
            <i class="bi bi-broadcast text-primary"></i>
            <span>Контент-комбайн</span>
        </a>
        <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#mainNav">
            <span class="navbar-toggler-icon"></span>
        </button>
        <div class="collapse navbar-collapse" id="mainNav">
            @auth
                <ul class="navbar-nav me-auto mb-2 mb-xl-0">
                    <li class="nav-item">
                        <a class="nav-link {{ request()->routeIs('posts.index', 'posts.show', 'posts.edit') ? 'active' : '' }}" href="{{ route('posts.index') }}">
                            <i class="bi bi-collection me-1"></i>Посты
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link {{ request()->routeIs('posts.create') ? 'active' : '' }}" href="{{ route('posts.create') }}">
                            <i class="bi bi-plus-circle me-1"></i>Создать пост
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link {{ request()->routeIs('channels.*') ? 'active' : '' }}" href="{{ route('channels.index') }}">
                            <i class="bi bi-diagram-3 me-1"></i>Каналы
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link {{ request()->routeIs('calendar.*') ? 'active' : '' }}" href="{{ route('calendar.index') }}">
                            <i class="bi bi-calendar3 me-1"></i>Календарь
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link {{ request()->routeIs('analytics.*') ? 'active' : '' }}" href="{{ route('analytics.index') }}">
                            <i class="bi bi-bar-chart-line me-1"></i>Аналитика
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link {{ request()->routeIs('dlq.*') ? 'active' : '' }}" href="{{ route('dlq.index') }}">
                            <i class="bi bi-exclamation-triangle me-1"></i>Ошибки / DLQ
                        </a>
                    </li>
                </ul>
                <ul class="navbar-nav ms-auto align-items-xl-center gap-xl-2">
                    <li class="nav-item">
                        <a class="nav-link" href="{{ route('api.documentation') }}" target="_blank" rel="noopener">
                            <i class="bi bi-braces me-1"></i>Swagger API
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link {{ request()->routeIs('health.*') ? 'active' : '' }}" href="{{ route('health.index') }}">
                            <i class="bi bi-activity me-1"></i>Health
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link {{ request()->routeIs('profile.*') ? 'active' : '' }}" href="{{ route('profile.edit') }}">
                            <i class="bi bi-person-gear me-1"></i>Профиль / {{ auth()->user()->timezone }}
                        </a>
                    </li>
                    <li class="nav-item">
                        <form method="POST" action="{{ route('logout') }}" class="d-inline">
                            @csrf
                            <button type="submit" class="btn btn-outline-light btn-sm">
                                <i class="bi bi-box-arrow-right me-1"></i>Выход
                            </button>
                        </form>
                    </li>
                </ul>
            @else
                <ul class="navbar-nav ms-auto">
                    <li class="nav-item">
                        <a class="nav-link {{ request()->routeIs('login') ? 'active' : '' }}" href="{{ route('login') }}">Вход</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link {{ request()->routeIs('register') ? 'active' : '' }}" href="{{ route('register') }}">Регистрация</a>
                    </li>
                </ul>
            @endauth
        </div>
    </div>
</nav>

<main class="container py-4">
    @if (session('status'))
        <div class="alert alert-success alert-dismissible fade show" role="alert">
            <i class="bi bi-check-circle me-2"></i>{{ session('status') }}
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    @endif

    @if ($errors->any())
        <div class="alert alert-danger alert-dismissible fade show" role="alert">
            <strong>Проверьте форму:</strong>
            <ul class="mb-0 mt-1">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    @endif

    @yield('content')
</main>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
@stack('scripts')
</body>
</html>
