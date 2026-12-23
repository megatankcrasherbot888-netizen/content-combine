<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Swagger API — Контент-комбайн</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/swagger-ui-dist@5/swagger-ui.css">
    <style>
        body {
            margin: 0;
            background: #fafafa;
            font-family: system-ui, -apple-system, sans-serif;
        }
        .topbar-custom {
            background: #212529;
            color: #fff;
            padding: 12px 24px;
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
        }
        .topbar-custom a {
            color: #fff;
            text-decoration: none;
            border: 1px solid rgba(255,255,255,.35);
            padding: 6px 12px;
            border-radius: 6px;
            font-size: 14px;
        }
        .topbar-custom a:hover {
            background: rgba(255,255,255,.1);
        }
        .hint {
            font-size: 13px;
            color: #cfd8dc;
        }
    </style>
</head>
<body>
<div class="topbar-custom">
    <div>
        <strong>Контент-комбайн — OpenAPI 3.0.3 / Swagger UI</strong>
        <div class="hint">Токен можно выпустить в разделе «Профиль», затем нажать «Authorize» и вставить Bearer-токен.</div>
    </div>
    <div style="display:flex;gap:8px;">
        <a href="{{ url('/profile') }}">Профиль / Токены</a>
        <a href="{{ url('/posts') }}">← Назад в приложение</a>
    </div>
</div>
<div id="swagger-ui"></div>
<script src="https://cdn.jsdelivr.net/npm/swagger-ui-dist@5/swagger-ui-bundle.js"></script>
<script>
window.onload = () => {
    window.ui = SwaggerUIBundle({
        url: '/api/openapi.json',
        dom_id: '#swagger-ui',
        deepLinking: true,
        persistAuthorization: true,
    });
};
</script>
</body>
</html>
