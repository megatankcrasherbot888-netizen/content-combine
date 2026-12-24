<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\View\View;

class SwaggerController extends Controller
{
    public function ui(): View
    {
        return view('api.swagger');
    }

    public function spec(): JsonResponse
    {
        $spec = [
            'openapi' => '3.0.3',
            'info' => [
                'title' => 'Content Combine API',
                'version' => '1.0.0',
                'description' => 'REST API для кросс-постинга, управления каналами, идемпотентной докатки ошибок, аналитики и диагностики системы. Bearer-токен выпускается в разделе «Профиль».',
            ],
            'servers' => [
                ['url' => url('/'), 'description' => 'Текущий сервер'],
            ],
            'components' => [
                'securitySchemes' => [
                    'bearerAuth' => [
                        'type' => 'http',
                        'scheme' => 'bearer',
                        'bearerFormat' => 'API Token',
                    ],
                ],
                'schemas' => [
                    'Channel' => [
                        'type' => 'object',
                        'properties' => [
                            'id' => ['type' => 'integer', 'example' => 1],
                            'platform' => ['type' => 'string', 'enum' => ['telegram', 'vk', 'rss', 'wordpress'], 'example' => 'telegram'],
                            'name' => ['type' => 'string', 'example' => 'Telegram Грязнульки'],
                            'external_id' => ['type' => 'string', 'example' => '@gryaznulki12'],
                            'credentials_masked' => ['type' => 'object'],
                            'is_active' => ['type' => 'boolean', 'example' => true],
                        ],
                    ],
                    'Post' => [
                        'type' => 'object',
                        'properties' => [
                            'id' => ['type' => 'integer', 'example' => 10],
                            'title' => ['type' => 'string', 'nullable' => true, 'example' => 'Анонс недели'],
                            'body' => ['type' => 'string', 'example' => 'Текст публикации для всех площадок'],
                            'status' => ['type' => 'string', 'enum' => ['draft', 'scheduled', 'publishing', 'published', 'partial_failed', 'failed']],
                            'scheduled_at' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
                            'published_at' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
                            'targets' => ['type' => 'array', 'items' => ['type' => 'object']],
                            'media' => ['type' => 'array', 'items' => ['type' => 'object']],
                        ],
                    ],
                    'PostCreateRequest' => [
                        'type' => 'object',
                        'required' => ['body', 'channel_ids'],
                        'properties' => [
                            'title' => ['type' => 'string', 'nullable' => true, 'example' => 'Новый релиз'],
                            'body' => ['type' => 'string', 'example' => 'Привет! Это тестовый пост через REST API.'],
                            'channel_ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'example' => [1, 3]],
                            'action' => ['type' => 'string', 'enum' => ['draft', 'schedule', 'publish_now'], 'example' => 'draft'],
                            'scheduled_at' => ['type' => 'string', 'nullable' => true, 'example' => '2026-12-30T15:00'],
                        ],
                    ],
                ],
            ],
            'paths' => [
                '/api/health' => [
                    'get' => [
                        'tags' => ['System'],
                        'summary' => 'Проверка состояния PostgreSQL, Redis, MinIO S3 и очередей',
                        'responses' => [
                            '200' => ['description' => 'Сервисы работают штатно'],
                            '503' => ['description' => 'Обнаружена деградация критичного сервиса'],
                        ],
                    ],
                ],
                '/api/v1/channels' => [
                    'get' => [
                        'tags' => ['Channels'],
                        'summary' => 'Список каналов пользователя (токены замаскированы)',
                        'security' => [['bearerAuth' => []]],
                        'responses' => [
                            '200' => ['description' => 'OK'],
                            '401' => ['description' => 'Unauthenticated'],
                        ],
                    ],
                    'post' => [
                        'tags' => ['Channels'],
                        'summary' => 'Создать канал',
                        'security' => [['bearerAuth' => []]],
                        'requestBody' => [
                            'required' => true,
                            'content' => [
                                'application/json' => [
                                    'schema' => [
                                        'type' => 'object',
                                        'required' => ['platform', 'name', 'external_id'],
                                        'properties' => [
                                            'platform' => ['type' => 'string', 'enum' => ['telegram', 'vk', 'rss', 'wordpress']],
                                            'name' => ['type' => 'string', 'example' => 'RSS Блог'],
                                            'external_id' => ['type' => 'string', 'example' => 'api-blog'],
                                            'is_active' => ['type' => 'boolean', 'example' => true],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                        'responses' => [
                            '201' => ['description' => 'Канал создан'],
                            '401' => ['description' => 'Unauthenticated'],
                        ],
                    ],
                ],
                '/api/v1/channels/{channel}' => [
                    'delete' => [
                        'tags' => ['Channels'],
                        'summary' => 'Удалить канал',
                        'security' => [['bearerAuth' => []]],
                        'parameters' => [
                            ['name' => 'channel', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
                        ],
                        'responses' => [
                            '200' => ['description' => 'Удалено'],
                            '403' => ['description' => 'Forbidden'],
                        ],
                    ],
                ],
                '/api/v1/posts' => [
                    'get' => [
                        'tags' => ['Posts'],
                        'summary' => 'Список постов с пагинацией и фильтром по статусу',
                        'security' => [['bearerAuth' => []]],
                        'parameters' => [
                            ['name' => 'status', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'string']],
                        ],
                        'responses' => [
                            '200' => ['description' => 'OK'],
                            '401' => ['description' => 'Unauthenticated'],
                        ],
                    ],
                    'post' => [
                        'tags' => ['Posts'],
                        'summary' => 'Создать пост (черновик, отложенный или мгновенная отправка)',
                        'security' => [['bearerAuth' => []]],
                        'requestBody' => [
                            'required' => true,
                            'content' => [
                                'application/json' => [
                                    'schema' => ['$ref' => '#/components/schemas/PostCreateRequest'],
                                ],
                            ],
                        ],
                        'responses' => [
                            '201' => ['description' => 'Пост создан'],
                            '401' => ['description' => 'Unauthenticated'],
                        ],
                    ],
                ],
                '/api/v1/posts/{post}' => [
                    'get' => [
                        'tags' => ['Posts'],
                        'summary' => 'Детали поста с targets и media',
                        'security' => [['bearerAuth' => []]],
                        'parameters' => [
                            ['name' => 'post', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
                        ],
                        'responses' => [
                            '200' => ['description' => 'OK'],
                            '403' => ['description' => 'Forbidden'],
                        ],
                    ],
                    'delete' => [
                        'tags' => ['Posts'],
                        'summary' => 'Удалить пост и его медиа из S3',
                        'security' => [['bearerAuth' => []]],
                        'parameters' => [
                            ['name' => 'post', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
                        ],
                        'responses' => [
                            '200' => ['description' => 'Удалено'],
                            '403' => ['description' => 'Forbidden'],
                        ],
                    ],
                ],
                '/api/v1/posts/{post}/publish' => [
                    'post' => [
                        'tags' => ['Posts'],
                        'summary' => 'Мгновенная отправка поста в очередь публикаций',
                        'security' => [['bearerAuth' => []]],
                        'parameters' => [
                            ['name' => 'post', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
                        ],
                        'responses' => [
                            '200' => ['description' => 'Поставлено в очередь'],
                        ],
                    ],
                ],
                '/api/v1/posts/{post}/retry-failed' => [
                    'post' => [
                        'tags' => ['Posts'],
                        'summary' => 'Идемпотентная докатка только упавших целей без дублей',
                        'security' => [['bearerAuth' => []]],
                        'parameters' => [
                            ['name' => 'post', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
                        ],
                        'responses' => [
                            '200' => ['description' => 'Упавшие цели поставлены в очередь'],
                        ],
                    ],
                ],
                '/api/v1/analytics/summary' => [
                    'get' => [
                        'tags' => ['Analytics'],
                        'summary' => 'Сводка KPI и охватов по публикациям',
                        'security' => [['bearerAuth' => []]],
                        'parameters' => [
                            ['name' => 'days', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'integer', 'enum' => [7, 30, 90]]],
                        ],
                        'responses' => [
                            '200' => ['description' => 'OK'],
                        ],
                    ],
                ],
                '/api/v1/dlq' => [
                    'get' => [
                        'tags' => ['DLQ'],
                        'summary' => 'Список упавших задач failed_jobs и упавших целей пользователя',
                        'security' => [['bearerAuth' => []]],
                        'responses' => [
                            '200' => ['description' => 'OK'],
                        ],
                    ],
                ],
                '/api/v1/ai/assist' => [
                    'post' => [
                        'tags' => ['AI'],
                        'summary' => 'AI-ассистент GigaChat (генерация, улучшение, сжатие под медиа, хештеги)',
                        'security' => [['bearerAuth' => []]],
                        'requestBody' => [
                            'required' => true,
                            'content' => [
                                'application/json' => [
                                    'schema' => [
                                        'type' => 'object',
                                        'required' => ['action'],
                                        'properties' => [
                                            'action' => ['type' => 'string', 'enum' => ['generate', 'improve', 'compress', 'hashtags'], 'example' => 'generate'],
                                            'prompt' => ['type' => 'string', 'nullable' => true, 'example' => 'Анонс нового обновления'],
                                            'text' => ['type' => 'string', 'nullable' => true, 'example' => 'Черновик поста'],
                                            'tone' => ['type' => 'string', 'enum' => ['friendly', 'informative', 'official'], 'example' => 'friendly'],
                                            'has_media' => ['type' => 'boolean', 'example' => false],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                        'responses' => [
                            '200' => ['description' => 'Успешный ответ GigaChat'],
                            '401' => ['description' => 'Unauthenticated'],
                            '422' => ['description' => 'Ошибка валидации'],
                            '503' => ['description' => 'GigaChat не настроен или недоступен'],
                        ],
                    ],
                ],
            ],
        ];

        return response()->json($spec);
    }
}
