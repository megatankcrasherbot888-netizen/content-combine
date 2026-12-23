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
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class VkPublisher implements PlatformPublisherInterface
{
    private const BASE_URL = 'https://api.vk.com/method';

    public function __construct(
        private readonly ContentAdaptationService $adaptation
    ) {}

    public function platform(): string
    {
        return 'vk';
    }

    public function validate(Post $post, Channel $channel): array
    {
        $post->loadMissing('media');
        $errors = [];

        if ($this->resolveToken($channel) === '') {
            $errors[] = 'Для канала ВКонтакте не указан access_token.';
        }

        $mode = $this->resolveMode($channel);
        if ($mode === 'wall' && $this->resolveGroupId($channel) === '') {
            $errors[] = 'Для публикации на стену ВКонтакте требуется числовой ID сообщества.';
        }

        if ($mode === 'messages' && $this->resolvePeerId($channel) === '') {
            $errors[] = 'Для режима сообщений ВКонтакте необходимо указать peer_id.';
        }

        $mimes = $post->media->pluck('mime_type')->all();

        return array_merge(
            $errors,
            $this->adaptation->validate($post->body, 'vk', $post->media->count(), $mimes, $post->title)
        );
    }

    public function publish(PostTarget $target): PublishResult
    {
        $target->loadMissing(['post.media', 'channel']);

        $channel = $target->channel;
        $post = $target->post;
        $token = $this->resolveToken($channel);

        if ($token === '') {
            return PublishResult::fail('Не задан access_token для канала ВКонтакте.');
        }

        $mediaList = $post->media->take(10)->values();
        $text = $target->adapted_body
            ?: $this->adaptation->adaptForPlatform($post->body, 'vk', $mediaList->isNotEmpty(), title: $post->title);
        $mode = $this->resolveMode($channel);

        try {
            if ($mode === 'messages') {
                return $this->publishToMessages($channel, $target, $token, $text, $mediaList);
            }

            return $this->publishToWall($channel, $token, $text, $mediaList);
        } catch (RuntimeException $e) {
            return PublishResult::fail($this->maskSecrets($e->getMessage()));
        } catch (Throwable $e) {
            return PublishResult::fail($this->maskSecrets('Ошибка подключения к VK API: '.$e->getMessage()));
        }
    }

    public function update(PostTarget $target): PublishResult
    {
        $target->loadMissing(['post.media', 'channel']);

        $channel = $target->channel;
        $post = $target->post;
        $externalPostId = trim((string) $target->external_post_id);

        if ($externalPostId === '') {
            return PublishResult::fail('Невозможно обновить пост в VK: отсутствует external_post_id.');
        }

        $token = $this->resolveToken($channel);
        if ($token === '') {
            return PublishResult::fail('Не задан access_token для канала ВКонтакте.');
        }

        $text = $target->adapted_body
            ?: $this->adaptation->adaptForPlatform($post->body, 'vk', $post->media->isNotEmpty(), title: $post->title);
        $mode = $this->resolveMode($channel);

        try {
            if ($mode === 'messages') {
                $peerId = $this->resolvePeerId($channel);
                if ($peerId === '') {
                    return PublishResult::fail('Для режима сообщений VK не указан peer_id в настройках канала или VK_PEER_ID.');
                }

                $response = $this->callApi('messages.edit', [
                    'peer_id' => $peerId,
                    'message_id' => $externalPostId,
                    'message' => $text,
                ], $token);

                if (isset($response['error'])) {
                    return $this->formatVkError($response, forEdit: true);
                }

                return PublishResult::ok(
                    externalPostId: $externalPostId,
                    externalUrl: $target->external_url,
                    rawResponse: $response,
                );
            }

            $groupId = $this->resolveGroupId($channel);
            if ($groupId === '') {
                return PublishResult::fail('Не удалось определить числовой ID сообщества ВКонтакте.');
            }

            $response = $this->callApi('wall.edit', [
                'owner_id' => "-{$groupId}",
                'post_id' => $externalPostId,
                'message' => $text,
            ], $token);

            if (isset($response['error'])) {
                return $this->formatVkError($response, forEdit: true);
            }

            return PublishResult::ok(
                externalPostId: $externalPostId,
                externalUrl: $target->external_url,
                rawResponse: $response,
            );
        } catch (RuntimeException $e) {
            return PublishResult::fail($this->maskSecrets($e->getMessage()));
        } catch (Throwable $e) {
            return PublishResult::fail($this->maskSecrets('Ошибка подключения к VK API: '.$e->getMessage()));
        }
    }

    public function fetchMetrics(PostTarget $target): ?PostMetricsData
    {
        $target->loadMissing('channel');
        $channel = $target->channel;

        $views = 0;
        $likes = 0;
        $reposts = 0;
        $comments = 0;
        $subscribersCount = null;

        if ($channel === null) {
            return new PostMetricsData(0, 0, 0, 0, null);
        }

        $token = $this->resolveToken($channel);
        $groupId = $this->resolveGroupId($channel);

        if ($token === '' || $groupId === '') {
            return new PostMetricsData(0, 0, 0, 0, null);
        }

        try {
            $groupResponse = $this->callApi('groups.getById', [
                'group_id' => $groupId,
                'fields' => 'members_count',
            ], $token);

            if (isset($groupResponse['error'])) {
                Log::warning('VK groups.getById вернул ошибку при сборе метрик', [
                    'channel_id' => $channel->id,
                    'error_code' => $groupResponse['error']['error_code'] ?? null,
                ]);
            } else {
                $group = $groupResponse['response']['groups'][0]
                    ?? $groupResponse['response'][0]
                    ?? null;
                if (is_array($group) && isset($group['members_count'])) {
                    $subscribersCount = (int) $group['members_count'];
                }
            }
        } catch (Throwable $e) {
            Log::warning('Не удалось получить подписчиков VK', [
                'channel_id' => $channel->id,
                'error' => $this->maskSecrets($e->getMessage()),
            ]);
        }

        $mode = $this->resolveMode($channel);
        $externalPostId = trim((string) $target->external_post_id);

        if ($mode === 'wall' && $externalPostId !== '' && ctype_digit($externalPostId)) {
            try {
                $wallResponse = $this->callApi('wall.getById', [
                    'posts' => "-{$groupId}_{$externalPostId}",
                ], $token);

                if (isset($wallResponse['error'])) {
                    Log::warning('VK wall.getById вернул ошибку при сборе метрик', [
                        'post_target_id' => $target->id,
                        'error_code' => $wallResponse['error']['error_code'] ?? null,
                    ]);
                } else {
                    $wallPost = $wallResponse['response']['items'][0]
                        ?? $wallResponse['response'][0]
                        ?? null;
                    if (is_array($wallPost)) {
                        $views = (int) ($wallPost['views']['count'] ?? 0);
                        $likes = (int) ($wallPost['likes']['count'] ?? 0);
                        $reposts = (int) ($wallPost['reposts']['count'] ?? 0);
                        $comments = (int) ($wallPost['comments']['count'] ?? 0);
                    }
                }
            } catch (Throwable $e) {
                Log::warning('Не удалось получить метрики поста VK wall.getById', [
                    'post_target_id' => $target->id,
                    'error' => $this->maskSecrets($e->getMessage()),
                ]);
            }
        }

        return new PostMetricsData(
            views: $views,
            likes: $likes,
            reposts: $reposts,
            comments: $comments,
            subscribersCount: $subscribersCount,
        );
    }

    private function publishToWall(
        Channel $channel,
        string $token,
        string $text,
        Collection $mediaList
    ): PublishResult {
        $groupId = $this->resolveGroupId($channel);
        if ($groupId === '') {
            return PublishResult::fail('Не удалось определить числовой ID сообщества ВКонтакте.');
        }

        $attachments = [];
        foreach ($mediaList as $media) {
            if ($this->isGif($media)) {
                $uploadServer = $this->callApi('docs.getWallUploadServer', [
                    'group_id' => $groupId,
                ], $token);

                if (isset($uploadServer['error'])) {
                    return $this->formatVkError($uploadServer);
                }

                $uploadUrl = (string) ($uploadServer['response']['upload_url'] ?? '');
                if ($uploadUrl === '') {
                    return PublishResult::fail('VK API не вернул upload_url для загрузки GIF на стену.', $uploadServer);
                }

                $uploaded = $this->uploadMediaBytes($uploadUrl, 'file', $media->disk, $media->path, $media->original_name);

                $saved = $this->callApi('docs.save', [
                    'file' => $uploaded['file'] ?? '',
                    'title' => $media->original_name,
                ], $token);

                if (isset($saved['error'])) {
                    return $this->formatVkError($saved);
                }

                $item = $saved['response']['doc'] ?? $saved['response'][0] ?? null;
                if (is_array($item) && isset($item['owner_id'], $item['id'])) {
                    $attachments[] = "doc{$item['owner_id']}_{$item['id']}";
                }

                continue;
            }

            $uploadServer = $this->callApi('photos.getWallUploadServer', [
                'group_id' => $groupId,
            ], $token);

            if (isset($uploadServer['error'])) {
                return $this->formatVkError($uploadServer);
            }

            $uploadUrl = (string) ($uploadServer['response']['upload_url'] ?? '');
            if ($uploadUrl === '') {
                return PublishResult::fail('VK API не вернул upload_url для загрузки фото на стену.', $uploadServer);
            }

            $uploaded = $this->uploadMediaBytes($uploadUrl, 'photo', $media->disk, $media->path, $media->original_name);

            $saved = $this->callApi('photos.saveWallPhoto', [
                'group_id' => $groupId,
                'photo' => $uploaded['photo'] ?? '',
                'server' => $uploaded['server'] ?? '',
                'hash' => $uploaded['hash'] ?? '',
            ], $token);

            if (isset($saved['error'])) {
                return $this->formatVkError($saved);
            }

            $item = $saved['response'][0] ?? null;
            if (is_array($item) && isset($item['owner_id'], $item['id'])) {
                $attachments[] = "photo{$item['owner_id']}_{$item['id']}";
            }
        }

        $params = [
            'owner_id' => "-{$groupId}",
            'from_group' => 1,
            'message' => $text,
        ];

        if ($attachments !== []) {
            $params['attachments'] = implode(',', $attachments);
        }

        $response = $this->callApi('wall.post', $params, $token);
        if (isset($response['error'])) {
            return $this->formatVkError($response);
        }

        $postId = (string) ($response['response']['post_id'] ?? '');

        return PublishResult::ok(
            externalPostId: $postId !== '' ? $postId : null,
            externalUrl: $postId !== '' ? "https://vk.com/wall-{$groupId}_{$postId}" : null,
            rawResponse: $response,
        );
    }

    private function publishToMessages(
        Channel $channel,
        PostTarget $target,
        string $token,
        string $text,
        Collection $mediaList
    ): PublishResult {
        $peerId = $this->resolvePeerId($channel);
        if ($peerId === '') {
            return PublishResult::fail('Для режима сообщений VK не указан peer_id в настройках канала или VK_PEER_ID.');
        }

        $attachments = [];
        foreach ($mediaList as $media) {
            if ($this->isGif($media)) {
                $uploadServer = $this->callApi('docs.getMessagesUploadServer', [
                    'type' => 'doc',
                    'peer_id' => $peerId,
                ], $token);

                if (isset($uploadServer['error'])) {
                    return $this->formatVkError($uploadServer);
                }

                $uploadUrl = (string) ($uploadServer['response']['upload_url'] ?? '');
                if ($uploadUrl === '') {
                    return PublishResult::fail('VK API не вернул upload_url для GIF в сообщения.', $uploadServer);
                }

                $uploaded = $this->uploadMediaBytes($uploadUrl, 'file', $media->disk, $media->path, $media->original_name);

                $saved = $this->callApi('docs.save', [
                    'file' => $uploaded['file'] ?? '',
                    'title' => $media->original_name,
                ], $token);

                if (isset($saved['error'])) {
                    return $this->formatVkError($saved);
                }

                $item = $saved['response']['doc'] ?? $saved['response'][0] ?? null;
                if (is_array($item) && isset($item['owner_id'], $item['id'])) {
                    $attachments[] = "doc{$item['owner_id']}_{$item['id']}";
                }

                continue;
            }

            $uploadServer = $this->callApi('photos.getMessagesUploadServer', [
                'peer_id' => $peerId,
            ], $token);

            if (isset($uploadServer['error'])) {
                return $this->formatVkError($uploadServer);
            }

            $uploadUrl = (string) ($uploadServer['response']['upload_url'] ?? '');
            if ($uploadUrl === '') {
                return PublishResult::fail('VK API не вернул upload_url для фото в сообщения.', $uploadServer);
            }

            $uploaded = $this->uploadMediaBytes($uploadUrl, 'photo', $media->disk, $media->path, $media->original_name);

            $saved = $this->callApi('photos.saveMessagesPhoto', [
                'photo' => $uploaded['photo'] ?? '',
                'server' => $uploaded['server'] ?? '',
                'hash' => $uploaded['hash'] ?? '',
            ], $token);

            if (isset($saved['error'])) {
                return $this->formatVkError($saved);
            }

            $item = $saved['response'][0] ?? null;
            if (is_array($item) && isset($item['owner_id'], $item['id'])) {
                $attachments[] = "photo{$item['owner_id']}_{$item['id']}";
            }
        }

        $randomId = crc32($target->idempotency_key) & 0x7FFFFFFF;
        $params = [
            'peer_id' => $peerId,
            'message' => $text,
            'random_id' => $randomId,
        ];

        if ($attachments !== []) {
            $params['attachment'] = implode(',', $attachments);
        }

        $response = $this->callApi('messages.send', $params, $token);
        if (isset($response['error'])) {
            return $this->formatVkError($response);
        }

        $messageId = (string) ($response['response'] ?? '');

        return PublishResult::ok(
            externalPostId: $messageId !== '' ? $messageId : null,
            externalUrl: null,
            rawResponse: $response,
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function callApi(string $method, array $params, string $token): array
    {
        $response = $this->http()
            ->asForm()
            ->post(self::BASE_URL.'/'.$method, array_merge($params, [
                'access_token' => $token,
                'v' => config('services.vk.api_version', '5.199'),
            ]));

        $json = $response->json();

        if (! is_array($json)) {
            throw new RuntimeException("VK API вернул некорректный ответ (HTTP {$response->status()}).");
        }

        return $json;
    }

    /**
     * @return array<string, mixed>
     */
    private function uploadMediaBytes(string $uploadUrl, string $field, string $disk, string $path, string $originalName): array
    {
        $bytes = Storage::disk($disk)->get($path);
        if ($bytes === null) {
            throw new RuntimeException("Медиафайл {$path} не найден в хранилище.");
        }

        $response = $this->http()
            ->attach($field, $bytes, $originalName)
            ->post($uploadUrl);

        $json = $response->json();
        if (! $response->successful() || ! is_array($json)) {
            throw new RuntimeException("Не удалось загрузить файл на сервер VK (HTTP {$response->status()}).");
        }

        return $json;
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
     * @param  array<string, mixed>  $response
     */
    private function formatVkError(array $response, bool $forEdit = false): PublishResult
    {
        $code = (int) ($response['error']['error_code'] ?? 0);
        $msg = (string) ($response['error']['error_msg'] ?? 'Неизвестная ошибка VK API');
        $message = "VK API ошибка #{$code}: {$msg}";

        if ($code === 27) {
            $message .= $forEdit
                ? ' (Для wall.edit требуется user-токен, либо переключите канал в режим messages для ключа сообщества).'
                : ' (Для wall.post требуется user-токен, либо переключите канал в режим messages для ключа сообщества).';
        } elseif ($forEdit && in_array($code, [214, 909, 920], true)) {
            $message .= ' (Возможно, истекло окно времени для редактирования записи в VK).';
        }

        return PublishResult::fail($this->maskSecrets($message), $response);
    }

    public function maskSecrets(string $message): string
    {
        $masked = preg_replace('/vk1\.a\.[A-Za-z0-9._-]+/', 'vk1.a.***', $message) ?? $message;

        return preg_replace('/access_token=[^&\s]+/', 'access_token=***', $masked) ?? $masked;
    }

    private function resolveMode(Channel $channel): string
    {
        $mode = $channel->settings['vk_mode'] ?? null;

        if (! is_string($mode) || trim($mode) === '') {
            $mode = config('services.vk.mode', 'wall');
        }

        return is_string($mode) && trim($mode) !== '' ? trim($mode) : 'wall';
    }

    private function resolvePeerId(Channel $channel): string
    {
        $peerId = $channel->settings['peer_id'] ?? null;

        if ((! is_string($peerId) && ! is_int($peerId)) || trim((string) $peerId) === '') {
            $peerId = config('services.vk.peer_id');
        }

        return (is_string($peerId) || is_int($peerId)) ? trim((string) $peerId) : '';
    }

    private function resolveToken(Channel $channel): string
    {
        $token = $channel->credentials['access_token'] ?? null;

        if (! is_string($token) || trim($token) === '') {
            $token = config('services.vk.access_token');
        }

        return is_string($token) ? trim($token) : '';
    }

    private function resolveGroupId(Channel $channel): string
    {
        $raw = trim((string) $channel->external_id);
        $cleaned = preg_replace('/^(club|public|-)+/i', '', $raw) ?? $raw;

        if ($cleaned === '' || ! ctype_digit($cleaned)) {
            $fallback = trim((string) ($channel->credentials['group_id'] ?? ''));
            $cleaned = preg_replace('/^(club|public|-)+/i', '', $fallback) ?? $fallback;
        }

        return ctype_digit($cleaned) ? $cleaned : '';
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
