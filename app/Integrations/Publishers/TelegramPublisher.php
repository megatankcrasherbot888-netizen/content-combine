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
            $this->adaptation->validate($post->body, 'telegram', $post->media->count(), $mimes)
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
            ?: $this->adaptation->adaptForPlatform($post->body, 'telegram', $hasMedia);
        $baseUrl = "https://api.telegram.org/bot{$botToken}";

        try {
            if (! $hasMedia) {
                $response = $this->http()->post("{$baseUrl}/sendMessage", [
                    'chat_id' => $chatId,
                    'text' => $text,
                    'parse_mode' => 'HTML',
                ]);
            } elseif ($mediaList->count() === 1) {
                $media = $mediaList->first();
                $bytes = Storage::disk($media->disk)->get($media->path);
                if ($bytes === null) {
                    return PublishResult::fail("Медиафайл {$media->path} не найден в хранилище.");
                }

                $response = $this->http()
                    ->attach('photo', $bytes, $media->original_name)
                    ->post("{$baseUrl}/sendPhoto", [
                        'chat_id' => $chatId,
                        'caption' => $text,
                        'parse_mode' => 'HTML',
                    ]);
            } else {
                $request = $this->http();
                $payload = [];

                foreach ($mediaList as $index => $media) {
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

                    if ($index === 0 && $text !== '') {
                        $item['caption'] = $text;
                        $item['parse_mode'] = 'HTML';
                    }

                    $payload[] = $item;
                }

                $response = $request->post("{$baseUrl}/sendMediaGroup", [
                    'chat_id' => $chatId,
                    'media' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                ]);
            }
        } catch (Throwable $e) {
            return PublishResult::fail('Ошибка подключения к Telegram API: '.$e->getMessage());
        }

        $json = $response->json() ?? [];

        if (($json['ok'] ?? false) !== true) {
            $description = $json['description'] ?? ('HTTP '.$response->status());

            return PublishResult::fail("Telegram API: {$description}", $json);
        }

        $messageId = $mediaList->count() >= 2
            ? (string) ($json['result'][0]['message_id'] ?? '')
            : (string) ($json['result']['message_id'] ?? '');

        $externalUrl = null;
        if ($messageId !== '' && str_starts_with($chatId, '@')) {
            $username = ltrim($chatId, '@');
            $externalUrl = "https://t.me/{$username}/{$messageId}";
        }

        return PublishResult::ok(
            externalPostId: $messageId !== '' ? $messageId : null,
            externalUrl: $externalUrl,
            rawResponse: $json,
        );
    }

    public function fetchMetrics(PostTarget $target): ?PostMetricsData
    {
        return null;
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
        return Http::connectTimeout(5)
            ->timeout(10)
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
