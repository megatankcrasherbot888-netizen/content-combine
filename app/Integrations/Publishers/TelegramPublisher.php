<?php

namespace App\Integrations\Publishers;

use App\Integrations\Contracts\PlatformPublisherInterface;
use App\Integrations\DTO\PostMetricsData;
use App\Integrations\DTO\PublishResult;
use App\Integrations\Services\ContentAdaptationService;
use App\Models\Channel;
use App\Models\Post;
use App\Models\PostTarget;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

class TelegramPublisher implements PlatformPublisherInterface
{
    public function __construct(
        private readonly ContentAdaptationService $adaptation
    ) {}

    public function platform(): string
    {
        return 'telegram';
    }

    public function validate(Post $post, Channel $channel): array
    {
        $post->loadMissing('media');

        $errors = [];
        $token = $this->resolveToken($channel);

        if ($token === '') {
            $errors[] = 'Для Telegram-канала не указан токен бота.';
        }

        if (trim((string) $channel->external_id) === '') {
            $errors[] = 'Не указан chat_id / @username Telegram-канала.';
        }

        $mimes = $post->media->pluck('mime_type')->all();

        return array_merge(
            $errors,
            $this->adaptation->validate($post->body, 'telegram', $post->media->count(), $mimes, $post->title)
        );
    }

    public function publish(PostTarget $target): PublishResult
    {
        $target->loadMissing(['post.media', 'channel']);

        $channel = $target->channel;
        $post = $target->post;
        $botToken = $this->resolveToken($channel);

        if ($botToken === '') {
            return PublishResult::fail('Не задан токен Telegram-бота.');
        }

        $chatId = trim((string) $channel->external_id);
        if ($chatId === '') {
            return PublishResult::fail('Не задан chat_id или @username Telegram-канала.');
        }

        $mediaList = $post->media->take(10)->values();
        $hasMedia = $mediaList->isNotEmpty();
        $text = $target->adapted_body
            ?: $this->adaptation->adaptForPlatform($post->body, 'telegram', $hasMedia, title: $post->title);
        $baseUrl = $this->apiBaseUrl($botToken);

        try {
            if (! $hasMedia) {
                $response = $this->http()->post("{$baseUrl}/sendMessage", [
                    'chat_id' => $chatId,
                    'text' => $text,
                    'parse_mode' => 'HTML',
                ]);
                $json = $response->json() ?? [];

                if (($json['ok'] ?? false) !== true) {
                    $description = $json['description'] ?? ('HTTP '.$response->status());

                    return PublishResult::fail($this->maskSecrets("Telegram API: {$description}"), $json);
                }

                return $this->buildSuccessResult($chatId, (string) ($json['result']['message_id'] ?? ''), $json);
            }

            $gifs = $mediaList->filter(fn ($media) => $this->isGif($media))->values();
            $photos = $mediaList->reject(fn ($media) => $this->isGif($media))->values();

            if ($gifs->isEmpty()) {
                return $this->sendPhotos($baseUrl, $chatId, $photos, $text);
            }

            if ($photos->isNotEmpty()) {
                $primary = $this->sendPhotos($baseUrl, $chatId, $photos, $text);
                if (! $primary->success) {
                    return $primary;
                }

                foreach ($gifs as $gif) {
                    $gifResult = $this->sendAnimation($baseUrl, $chatId, $gif, '');
                    if (! $gifResult->success) {
                        Log::warning('Не удалось отправить дополнительный GIF в Telegram после основного поста', [
                            'post_target_id' => $target->id,
                            'media_id' => $gif->id,
                            'error' => $gifResult->errorMessage,
                        ]);
                    }
                }

                return $primary;
            }

            // Все вложения — GIF (1 или несколько): первый отправляем с подписью, остальные без
            $primary = $this->sendAnimation($baseUrl, $chatId, $gifs->first(), $text);
            if (! $primary->success) {
                return $primary;
            }

            foreach ($gifs->slice(1) as $gif) {
                $gifResult = $this->sendAnimation($baseUrl, $chatId, $gif, '');
                if (! $gifResult->success) {
                    Log::warning('Не удалось отправить дополнительный GIF в Telegram', [
                        'post_target_id' => $target->id,
                        'media_id' => $gif->id,
                        'error' => $gifResult->errorMessage,
                    ]);
                }
            }

            return $primary;
        } catch (Throwable $e) {
            return PublishResult::fail($this->maskSecrets('Ошибка подключения к Telegram API: '.$e->getMessage()));
        }
    }

    /**
     * @param  \Illuminate\Support\Collection<int, \App\Models\PostMedia>  $photos
     */
    private function sendPhotos(string $baseUrl, string $chatId, $photos, string $caption): PublishResult
    {
        if ($photos->count() === 1) {
            $media = $photos->first();
            $bytes = Storage::disk($media->disk)->get($media->path);
            if ($bytes === null) {
                return PublishResult::fail("Медиафайл {$media->path} не найден в хранилище.");
            }

            $params = [
                'chat_id' => $chatId,
                'parse_mode' => 'HTML',
            ];
            if ($caption !== '') {
                $params['caption'] = $caption;
            }

            $response = $this->http()
                ->attach('photo', $bytes, $media->original_name)
                ->post("{$baseUrl}/sendPhoto", $params);

            $json = $response->json() ?? [];
            if (($json['ok'] ?? false) !== true) {
                $description = $json['description'] ?? ('HTTP '.$response->status());

                return PublishResult::fail($this->maskSecrets("Telegram API: {$description}"), $json);
            }

            return $this->buildSuccessResult($chatId, (string) ($json['result']['message_id'] ?? ''), $json);
        }

        $request = $this->http();
        $payload = [];

        foreach ($photos as $index => $media) {
            $bytes = Storage::disk($media->disk)->get($media->path);
            if ($bytes === null) {
                return PublishResult::fail("Медиафайл {$media->path} не найден в хранилище.");
            }

            $field = "photo_{$index}";
            $request = $request->attach($field, $bytes, $media->original_name);

            $item = [
                'type' => 'photo',
                'media' => "attach://{$field}",
            ];

            if ($index === 0 && $caption !== '') {
                $item['caption'] = $caption;
                $item['parse_mode'] = 'HTML';
            }

            $payload[] = $item;
        }

        $response = $request->post("{$baseUrl}/sendMediaGroup", [
            'chat_id' => $chatId,
            'media' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]);

        $json = $response->json() ?? [];
        if (($json['ok'] ?? false) !== true) {
            $description = $json['description'] ?? ('HTTP '.$response->status());

            return PublishResult::fail($this->maskSecrets("Telegram API: {$description}"), $json);
        }

        return $this->buildSuccessResult($chatId, (string) ($json['result'][0]['message_id'] ?? ''), $json);
    }

    private function sendAnimation(string $baseUrl, string $chatId, $media, string $caption): PublishResult
    {
        $bytes = Storage::disk($media->disk)->get($media->path);
        if ($bytes === null) {
            return PublishResult::fail("Медиафайл {$media->path} не найден в хранилище.");
        }

        $params = [
            'chat_id' => $chatId,
            'parse_mode' => 'HTML',
        ];
        if ($caption !== '') {
            $params['caption'] = $caption;
        }

        $response = $this->http()
            ->attach('animation', $bytes, $media->original_name)
            ->post("{$baseUrl}/sendAnimation", $params);

        $json = $response->json() ?? [];
        if (($json['ok'] ?? false) !== true) {
            $description = $json['description'] ?? ('HTTP '.$response->status());

            return PublishResult::fail($this->maskSecrets("Telegram API: {$description}"), $json);
        }

        return $this->buildSuccessResult($chatId, (string) ($json['result']['message_id'] ?? ''), $json);
    }

    /**
     * @param  array<string, mixed>  $rawResponse
     */
    private function buildSuccessResult(string $chatId, string $messageId, array $rawResponse): PublishResult
    {
        $externalUrl = null;
        if ($messageId !== '' && str_starts_with($chatId, '@')) {
            $username = ltrim($chatId, '@');
            $externalUrl = "https://t.me/{$username}/{$messageId}";
        }

        return PublishResult::ok(
            externalPostId: $messageId !== '' ? $messageId : null,
            externalUrl: $externalUrl,
            rawResponse: $rawResponse,
        );
    }

    private function isGif($media): bool
    {
        if (strtolower((string) ($media->mime_type ?? '')) === 'image/gif') {
            return true;
        }

        $origExt = strtolower(pathinfo((string) ($media->original_name ?? ''), PATHINFO_EXTENSION));
        $pathExt = strtolower(pathinfo((string) ($media->path ?? ''), PATHINFO_EXTENSION));

        return $origExt === 'gif' || $pathExt === 'gif';
    }

    /**
     * Обновляет текст или подпись уже опубликованного сообщения в Telegram.
     */
    public function update(PostTarget $target): PublishResult
    {
        $target->loadMissing(['post.media', 'channel']);

        $channel = $target->channel;
        $post = $target->post;
        $messageId = trim((string) $target->external_post_id);

        if ($messageId === '') {
            return PublishResult::fail('Невозможно обновить пост в Telegram: отсутствует external_post_id.');
        }

        $botToken = $this->resolveToken($channel);
        if ($botToken === '') {
            return PublishResult::fail('Не задан токен Telegram-бота.');
        }

        $chatId = trim((string) $channel->external_id);
        if ($chatId === '') {
            return PublishResult::fail('Не задан chat_id или @username Telegram-канала.');
        }

        $hasMedia = $post->media->isNotEmpty();
        $text = $target->adapted_body
            ?: $this->adaptation->adaptForPlatform($post->body, 'telegram', $hasMedia, title: $post->title);
        $baseUrl = $this->apiBaseUrl($botToken);

        try {
            if ($hasMedia) {
                $response = $this->http()->post("{$baseUrl}/editMessageCaption", [
                    'chat_id' => $chatId,
                    'message_id' => (int) $messageId,
                    'caption' => $text,
                    'parse_mode' => 'HTML',
                ]);
            } else {
                $response = $this->http()->post("{$baseUrl}/editMessageText", [
                    'chat_id' => $chatId,
                    'message_id' => (int) $messageId,
                    'text' => $text,
                    'parse_mode' => 'HTML',
                ]);
            }
        } catch (Throwable $e) {
            return PublishResult::fail($this->maskSecrets('Ошибка подключения к Telegram API: '.$e->getMessage()));
        }

        $json = $response->json() ?? [];

        if (($json['ok'] ?? false) !== true) {
            $description = (string) ($json['description'] ?? ('HTTP '.$response->status()));

            if (stripos($description, 'message is not modified') !== false) {
                return PublishResult::ok(
                    externalPostId: $messageId,
                    externalUrl: $target->external_url,
                    rawResponse: $json,
                );
            }

            return PublishResult::fail($this->maskSecrets("Telegram API: {$description}"), $json);
        }

        return PublishResult::ok(
            externalPostId: $messageId,
            externalUrl: $target->external_url,
            rawResponse: $json,
        );
    }

    /**
     * Выполняет проверку бота через getMe.
     *
     * @return array<string, mixed>
     */
    public function getMe(?string $botToken = null): array
    {
        $token = is_string($botToken) && trim($botToken) !== ''
            ? trim($botToken)
            : (string) config('services.telegram.bot_token', '');

        if ($token === '') {
            return ['ok' => false, 'description' => 'Не задан токен Telegram-бота.'];
        }

        try {
            $response = $this->http()->get($this->apiBaseUrl($token).'/getMe');

            return $response->json() ?? ['ok' => false, 'description' => 'HTTP '.$response->status()];
        } catch (Throwable $e) {
            return ['ok' => false, 'description' => $this->maskSecrets($e->getMessage())];
        }
    }

    public function fetchMetrics(PostTarget $target): ?PostMetricsData
    {
        $target->loadMissing('channel');
        $channel = $target->channel;

        $views = 0;
        $subscribersCount = null;

        if ($channel === null) {
            return new PostMetricsData(0, 0, 0, 0, null);
        }

        $chatId = trim((string) $channel->external_id);
        $botToken = $this->resolveToken($channel);

        $gotSubscribers = false;
        $gotViews = false;

        if ($botToken !== '' && $chatId !== '') {
            try {
                $response = $this->fetchUrlWithFallback(
                    $this->apiBaseUrl($botToken).'/getChatMemberCount',
                    ['chat_id' => $chatId],
                    'getChatMemberCount'
                );
                $json = $response->json() ?? [];
                if (($json['ok'] ?? false) === true && isset($json['result'])) {
                    $subscribersCount = (int) $json['result'];
                    $gotSubscribers = true;
                }
            } catch (Throwable $e) {
                Log::warning('Не удалось получить getChatMemberCount из Telegram', [
                    'channel_id' => $channel->id,
                    'error' => $this->maskSecrets($e->getMessage()),
                ]);
            }
        }

        $postId = trim((string) $target->external_post_id);
        if (str_starts_with($chatId, '@') && $postId !== '') {
            $username = ltrim($chatId, '@');
            try {
                $embedResponse = $this->fetchUrlWithFallback(
                    "https://t.me/{$username}/{$postId}",
                    ['embed' => 1],
                    'embed'
                );

                if ($embedResponse->successful()) {
                    $html = (string) $embedResponse->body();
                    if (preg_match('/<span[^>]*class="[^"]*tgme_widget_message_views[^"]*"[^>]*>([^<]+)<\/span>/i', $html, $matches)) {
                        $views = $this->parseCompactCount($matches[1]);
                        $gotViews = true;
                    }
                }
            } catch (Throwable $e) {
                Log::warning('Не удалось получить просмотры поста из Telegram embed', [
                    'post_target_id' => $target->id,
                    'error' => $this->maskSecrets($e->getMessage()),
                ]);
            }
        }

        if (! $gotSubscribers && ! $gotViews) {
            return null;
        }

        return new PostMetricsData(
            views: $views,
            likes: 0,
            reposts: 0,
            comments: 0,
            subscribersCount: $subscribersCount,
        );
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function fetchUrlWithFallback(string $url, array $query, string $context): \Illuminate\Http\Client\Response
    {
        $proxy = config('services.telegram.proxy');
        $hasProxy = is_string($proxy) && trim($proxy) !== '';

        if (! $hasProxy) {
            return $this->metricsHttp(false)->get($url, $query);
        }

        try {
            return $this->metricsHttp(true)->get($url, $query);
        } catch (ConnectionException $e) {
            Log::warning("Прокси Telegram недоступен ({$context}), пробую прямое подключение", [
                'error' => $this->maskSecrets($e->getMessage()),
            ]);

            return $this->metricsHttp(false)->get($url, $query);
        }
    }

    private function metricsHttp(bool $useProxy): PendingRequest
    {
        $options = [
            'force_ip_resolve' => 'v4',
        ];

        if ($useProxy) {
            $proxy = config('services.telegram.proxy');
            if (is_string($proxy) && trim($proxy) !== '') {
                $options['proxy'] = trim($proxy);
            }
        }

        return Http::withOptions($options)
            ->connectTimeout(4)
            ->timeout(6);
    }

    private function parseCompactCount(string $raw): int
    {
        $clean = trim(html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $clean = str_replace([' ', "\xc2\xa0"], '', $clean);
        $clean = str_replace(',', '.', $clean);

        if (preg_match('/^(\d+(?:\.\d+)?)([KMB])$/i', $clean, $m)) {
            $number = (float) $m[1];
            $multiplier = match (strtoupper($m[2])) {
                'K' => 1_000,
                'M' => 1_000_000,
                'B' => 1_000_000_000,
                default => 1,
            };

            return (int) round($number * $multiplier);
        }

        $digits = preg_replace('/[^\d]/', '', $clean) ?? '';

        return $digits !== '' ? (int) $digits : 0;
    }

    public function maskSecrets(string $message): string
    {
        return preg_replace('/bot\d+:[A-Za-z0-9_-]+/', 'bot***', $message) ?? $message;
    }

    private function apiBaseUrl(string $botToken): string
    {
        $base = rtrim((string) config('services.telegram.api_base_url', 'https://api.telegram.org'), '/');

        return "{$base}/bot{$botToken}";
    }

    private function resolveToken(Channel $channel): string
    {
        $credentials = $channel->credentials ?? [];
        $token = $credentials['bot_token'] ?? null;

        if (! is_string($token) || trim($token) === '') {
            $token = config('services.telegram.bot_token');
        }

        return is_string($token) ? trim($token) : '';
    }

    private function http(): PendingRequest
    {
        $options = [
            'force_ip_resolve' => 'v4',
        ];

        $proxy = config('services.telegram.proxy');
        if (is_string($proxy) && trim($proxy) !== '') {
            $options['proxy'] = trim($proxy);
        }

        return Http::withOptions($options)
            ->connectTimeout(10)
            ->timeout(25)
            ->retry(
                3,
                fn (int $attempt) => $attempt * 1000,
                function (Throwable $exception): bool {
                    if ($exception instanceof ConnectionException) {
                        return true;
                    }

                    if ($exception instanceof RequestException) {
                        $status = $exception->response->status();

                        return $status === 429 || $status >= 500;
                    }

                    return false;
                },
                throw: false
            );
    }
}
