<?php

namespace App\Jobs;

use App\Integrations\PublisherFactory;
use App\Integrations\Services\ContentAdaptationService;
use App\Models\PostTarget;
use App\Services\PostDispatchService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class PublishPostTargetJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * @var list<int>
     */
    public array $backoff = [10, 30, 60];

    public int $timeout = 60;

    public function __construct(
        public readonly int $postTargetId
    ) {}

    public function handle(
        PublisherFactory $factory,
        ContentAdaptationService $adaptation,
        PostDispatchService $dispatcher
    ): void {
        $initial = PostTarget::query()->find($this->postTargetId);
        if ($initial === null) {
            return;
        }

        Cache::lock("publish_target:{$initial->idempotency_key}", 60)->block(5, function () use (
            $factory,
            $adaptation,
            $dispatcher
        ): void {
            $target = PostTarget::with(['post.media', 'channel'])->find($this->postTargetId);
            if ($target === null || $target->post === null) {
                return;
            }

            if ($target->status === 'published' || ! empty($target->external_post_id)) {
                Log::info('Пропуск повторной публикации: цель уже опубликована', [
                    'post_target_id' => $target->id,
                    'idempotency_key' => $target->idempotency_key,
                ]);
                $dispatcher->recalculatePostStatus($target->post);

                return;
            }

            if ($target->channel === null || ! $target->channel->is_active) {
                throw new RuntimeException('Канал неактивен или удалён.');
            }

            $hasMedia = $target->post->media->isNotEmpty();
            $adaptedBody = $adaptation->adaptForPlatform(
                $target->post->body,
                $target->channel->platform,
                $hasMedia,
                title: $target->post->title
            );

            $target->update([
                'adapted_body' => $adaptedBody,
                'attempts' => $target->attempts + 1,
            ]);

            $result = $factory->for($target->channel->platform)->publish($target);

            if ($result->success) {
                $target->update([
                    'status' => 'published',
                    'external_post_id' => $result->externalPostId,
                    'external_url' => $result->externalUrl,
                    'last_error' => null,
                    'published_at' => now('UTC'),
                ]);

                $dispatcher->recalculatePostStatus($target->post);

                return;
            }

            $errorMessage = $result->errorMessage ?: 'Неизвестная ошибка при публикации.';
            $target->update(['last_error' => $errorMessage]);

            throw new RuntimeException($errorMessage);
        });
    }

    public function failed(Throwable $exception): void
    {
        $target = PostTarget::with('post')->find($this->postTargetId);
        if ($target === null) {
            return;
        }

        if ($target->status === 'published' || ! empty($target->external_post_id)) {
            return;
        }

        $target->update([
            'status' => 'failed',
            'last_error' => $exception->getMessage(),
        ]);

        if ($target->post !== null) {
            app(PostDispatchService::class)->recalculatePostStatus($target->post);
        }
    }
}
