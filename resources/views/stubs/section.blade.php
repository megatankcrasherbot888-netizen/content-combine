@extends('layouts.app')

@section('title', $title.' — Контент-комбайн')

@section('content')
<div class="row justify-content-center py-4">
    <div class="col-lg-7">
        <div class="card">
            <div class="card-body text-center p-5">
                <i class="bi {{ $icon }} display-4 text-primary"></i>
                <h1 class="h4 fw-bold mt-3 mb-2">{{ $title }}</h1>
                <span class="badge text-bg-info mb-3">Запланировано: {{ $week }}</span>
                <p class="text-muted mb-4">{{ $description }}</p>
                <a href="{{ route('posts.index') }}" class="btn btn-outline-primary">
                    <i class="bi bi-arrow-left me-1"></i>Вернуться к постам
                </a>
            </div>
        </div>
    </div>
</div>
@endsection
