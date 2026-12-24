<?php

namespace App\Integrations\Publishers;

use App\Integrations\Contracts\PlatformPublisherInterface;
use App\Integrations\DTO\PostMetricsData;
use App\Integrations\DTO\PublishResult;
use App\Integrations\Services\ContentAdaptationService;
use App\Models\Channel;
use App\Models\Post;
use App\Models\PostTarget;
use App\Services\TextFormattingService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

class WordPressPublisher implements PlatformPublisherInterface
{
    public function __construct(
        private readonly ContentAdaptationService $adaptation,
        private readonly ?TextFormattingService $formatter = null
    ) {}

    private function formatter(): TextFormattingService
    {
        return $this->formatter ?? app(TextFormattingService::class);
    }

    public function platform(): string
    {
        return 'wordpress';
    }

    public function validate(Post $post, Channel $channel): array
    {
        $post->loadMissing('media');
        $creds = $channel->credentials ?? [];
        $errors = [];

        if (empty($creds['site_url']) || empty($creds['username']) || empty($creds['app_password'])) {
            $errors[] = 'Для WordPress-канала должны быть заполнены site_url, username и app_password.';
        }

        $mimes = $post->media->pluck('mime_type')->all();

        return array_merge(
            $errors,
            $this->adaptation->validate($post->body, 'wordpress', $post->media->count(), $mimes)
        );
    }

    public function publish(PostTarget $target): PublishResult
    {
        $target->loadMissing(['post.media', 'channel']);

        $channel = $target->channel;
        $post = $target->post;
        $creds = $channel->credentials ?? [];

        $siteUrl = rtrim((string) ($creds['site_url'] ?? ''), '/');
        $username = (string) ($creds['username'] ?? '');
        $appPassword = (string) ($creds['app_password'] ?? '');

        if ($siteUrl === '' || $username === '' || $appPassword === '') {
            return PublishResult::fail('Не заданы учётные данные WordPress (site_url, username, app_password).');
        }

        $rawBody = $target->adapted_body
            ?: $this->adaptation->adaptForPlatform($post->body, 'wordpress', $post->media->isNotEmpty());
        $body = $this->formatter()->toHtml($rawBody);
        $title = $post->title ?: Str::limit(trim(strip_tags($body)), 80);

        $featuredMediaId = null;

        try {
            $firstMedia = $post->media->first();
            if ($firstMedia !== null) {
                $bytes = Storage::disk($firstMedia->disk)->get($firstMedia->path);
                if ($bytes === null) {
                    return PublishResult::fail("Медиафайл {$firstMedia->path} не найден в хранилище.");
                }

                $mediaResponse = $this->http($username, $appPassword)
                    ->attach('file', $bytes, $firstMedia->original_name)
                    ->post("{$siteUrl}/wp-json/wp/v2/media");

                if (! $mediaResponse->successful()) {
                    $msg = $mediaResponse->json('message') ?? ('HTTP '.$mediaResponse->status());

                    return PublishResult::fail("WordPress media API: {$msg}", $mediaResponse->json() ?? []);
                }

                $featuredMediaId = $mediaResponse->json('id');
            }

            $payload = [
                'title' => $title,
                'content' => $body,
                'status' => 'publish',
            ];

            if ($featuredMediaId !== null) {
                $payload['featured_media'] = $featuredMediaId;
            }

            $response = $this->http($username, $appPassword)
                ->post("{$siteUrl}/wp-json/wp/v2/posts", $payload);
        } catch (Throwable $e) {
            return PublishResult::fail('Ошибка подключения к WordPress API: '.$e->getMessage());
        }

        $json = $response->json() ?? [];

        if (! $response->successful()) {
            $msg = $json['message'] ?? ('HTTP '.$response->status());

            return PublishResult::fail("WordPress API: {$msg}", $json);
        }

        return PublishResult::ok(
            externalPostId: isset($json['id']) ? (string) $json['id'] : null,
            externalUrl: $json['link'] ?? null,
            rawResponse: $json,
        );
    }

    public function update(PostTarget $target): PublishResult
    {
        $target->loadMissing(['post.media', 'channel']);

        $externalPostId = trim((string) $target->external_post_id);
        if ($externalPostId === '') {
            return PublishResult::fail('Невозможно обновить пост в WordPress: отсутствует external_post_id.');
        }

        $channel = $target->channel;
        $post = $target->post;
        $creds = $channel->credentials ?? [];

        $siteUrl = rtrim((string) ($creds['site_url'] ?? ''), '/');
        $username = (string) ($creds['username'] ?? '');
        $appPassword = (string) ($creds['app_password'] ?? '');

        if ($siteUrl === '' || $username === '' || $appPassword === '') {
            return PublishResult::fail('Не заданы учётные данные WordPress (site_url, username, app_password).');
        }

        $rawBody = $target->adapted_body
            ?: $this->adaptation->adaptForPlatform($post->body, 'wordpress', $post->media->isNotEmpty());
        $body = $this->formatter()->toHtml($rawBody);
        $title = $post->title ?: Str::limit(trim(strip_tags($body)), 80);

        try {
            $response = $this->http($username, $appPassword)
                ->post("{$siteUrl}/wp-json/wp/v2/posts/{$externalPostId}", [
                    'title' => $title,
                    'content' => $body,
                ]);
        } catch (Throwable $e) {
            return PublishResult::fail('Ошибка подключения к WordPress API: '.$e->getMessage());
        }

        $json = $response->json() ?? [];

        if (! $response->successful()) {
            $msg = $json['message'] ?? ('HTTP '.$response->status());

            return PublishResult::fail("WordPress API: {$msg}", $json);
        }

        return PublishResult::ok(
            externalPostId: isset($json['id']) ? (string) $json['id'] : $externalPostId,
            externalUrl: $json['link'] ?? $target->external_url,
            rawResponse: $json,
        );
    }

    public function fetchMetrics(PostTarget $target): ?PostMetricsData
    {
        return new PostMetricsData(
            views: 0,
            likes: 0,
            reposts: 0,
            comments: 0,
            subscribersCount: null,
        );
    }

    private function http(string $username, string $appPassword): PendingRequest
    {
        return Http::withBasicAuth($username, $appPassword)
            ->acceptJson()
            ->connectTimeout(5)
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
