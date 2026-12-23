# Content Combine — Кросс-постинг и контент-комбайн с аналитикой

Учебный командный проект на Laravel 12 для отложенного и мгновенного кросс-постинга в Telegram, ВКонтакте, RSS и WordPress с единым редактором, проверкой лимитов, очередями в Redis, хранилищем медиа в MinIO S3, идемпотентной докаткой ошибок, аналитикой и Swagger API.

## Стек
- **Backend**: PHP 8.3 (FPM), Laravel 12, PostgreSQL 16, Redis 7, MinIO S3
- **Frontend**: Blade, Bootstrap 5, Bootstrap Icons, Chart.js
- **Инфраструктура**: Docker Compose, Nginx (включая проксирование `/media/` в MinIO)

## Сервисы Docker Compose и лимиты памяти (~1.6 ГБ RAM)

| Сервис | Образ | Назначение | Порты | Лимит RAM |
|--------|-------|------------|-------|-----------|
| `nginx` | `nginx:alpine` | Веб-сервер и прокси `/media/` в MinIO | `8080:80` | `64m` |
| `app` | `docker/php/Dockerfile` | PHP-FPM приложение | внутренний `9000` | `384m` |
| `worker` | `docker/php/Dockerfile` | `queue:work redis --queue=publishing,default` | — | `256m` |
| `scheduler` | `docker/php/Dockerfile` | `schedule:work` (отложенные посты и сбор метрик) | — | `128m` |
| `postgres` | `postgres:16-alpine` | Основная база данных | внутренний `5432` | `384m` |
| `redis` | `redis:7-alpine` | Очереди, кэш, блокировки (`maxmemory 96mb`) | внутренний `6379` | `128m` |
| `minio` | `pgsty/minio:latest` | S3-совместимое хранилище изображений | `9000`, `9001` | `256m` |
| `minio-init` | `pgsty/mc:latest` | Одноразовая инициализация бакета `media` | — | `64m` |

> Медиафайлы отдаются браузеру по относительному пути `/media/...` через Nginx, поэтому превью работают при любом IP или домене сервера без пересборки.

## Развёртывание на чистой Ubuntu VM

```bash
git clone https://github.com/megatankcrasherbot888-netizen/content-combine.git
cd content-combine
cp .env.example .env
# При необходимости заполните TELEGRAM_BOT_TOKEN, TELEGRAM_PROXY, VK_ACCESS_TOKEN в .env
docker compose up -d --build
docker compose exec app composer install --no-interaction --optimize-autoloader
docker compose exec app php artisan key:generate
docker compose exec app php artisan migrate --seed --force
docker compose restart app worker scheduler
```

Демо-доступ после сидера:
- Email: `demo@example.com`
- Пароль: `password123`

## Ключевые URL
- `/` — вход и список публикаций
- `/calendar` — календарь публикаций по часовому поясу пользователя
- `/analytics` — дашборд аналитики с графиками Chart.js
- `/dlq` — управление ошибками и упавшими задачами (`failed_jobs`)
- `/health` — HTML/JSON диагностика системы (`GET /api/health`)
- `/api/documentation` — интерактивный Swagger UI (спецификация `/api/openapi.json`)
- `/rss/main-blog` — публичный RSS 2.0 XML фид
