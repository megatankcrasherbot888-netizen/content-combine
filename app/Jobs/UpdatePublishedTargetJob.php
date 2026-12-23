<?php

namespace App\Jobs;

use App\Integrations\PublisherFactory;
use App\Integrations\Services\ContentAdaptationService;
use App\Models\PostTarget;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

class UpdatePublishedTargetJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    /** @var array<int, int> */
    public array $backoff = [10, 30];

    public int $timeout = 30;

    public function __construct(
        public readonly int $postTargetId
    ) {}

    public function handle(PublisherFactory $publisherFactory, ContentAdaptationService $adaptation): void
    {
        $target = PostTarget::query()->with(['post.media', 'channel'])->find($this->postTargetId);

        if ($target === null || $target->post === null || $target->channel === null) {
            return;
        }

        if ($target->status !== 'published' || empty($target->external_post_id)) {
            return;
        }

        $post = $target->post;
        $channel = $target->channel;
        $hasMedia = $post->media->isNotEmpty();

        $adaptedBody = $adaptation->adaptForPlatform(
            $post->body,
            $channel->platform,
            $hasMedia,
            title: $post->title
        );

        $target->adapted_body = $adaptedBody;
        $target->save();

        try {
            $result = $publisherFactory->for($channel->platform)->update($target);
        } catch (Throwable $e) {
            $message = 'Ошибка обновления на площадке: '.$this->sanitizeError($e->getMessage());
            $target->update(['last_error' => $message]);

            Log::warning('Исключение при обновлении опубликованного поста', [
                'post_target_id' => $target->id,
                'platform' => $channel->platform,
                'error' => $message,
            ]);

            return;
        }

        if ($result->success) {
            $target->update(['last_error' => null]);

            return;
        }

        $target->update([
            'last_error' => 'Ошибка обновления на площадке: '.$this->sanitizeError((string) $result->errorMessage),
        ]);
    }

    public function failed(Throwable $e): void
    {
        $target = PostTarget::query()->find($this->postTargetId);
        if ($target === null) {
            return;
        }

        // Статус published и external_post_id не трогаем, чтобы не потерять ссылку и не получить дубль
        $target->update([
            'last_error' => 'Ошибка обновления на площадке: '.$this->sanitizeError($e->getMessage()),
        ]);
    }

    private function sanitizeError(string $message): string
    {
        return preg_replace('/bot\d+:[A-Za-z0-9_-]+/', 'bot***', $message) ?? $message;
    }
}
