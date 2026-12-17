<?php

namespace App\Services;

use App\Jobs\PublishPostTargetJob;
use App\Models\Post;
use App\Models\PostTarget;

class PostDispatchService
{
    /**
     * Ставит в очередь публикации цели поста и возвращает число отправленных задач.
     */
    public function dispatchPost(Post $post, bool $onlyFailed = false): int
    {
        $query = $post->targets()->whereNull('external_post_id');

        if ($onlyFailed) {
            $query->where('status', 'failed');
        } else {
            $query->whereIn('status', ['pending', 'failed']);
        }

        $targets = $query->get();

        if ($targets->isEmpty()) {
            $this->recalculatePostStatus($post);

            return 0;
        }

        $post->update(['status' => 'publishing']);

        foreach ($targets as $target) {
            $target->update([
                'status' => 'queued',
                'last_error' => null,
            ]);

            PublishPostTargetJob::dispatch($target->id)->onQueue('publishing');
        }

        return $targets->count();
    }

    /**
     * Повторно запускает публикацию одной упавшей цели.
     */
    public function dispatchSingleTarget(PostTarget $target): bool
    {
        $target->refresh();

        if ($target->status === 'published' || ! empty($target->external_post_id)) {
            return false;
        }

        $target->update([
            'status' => 'queued',
            'last_error' => null,
        ]);

        $target->post()->update(['status' => 'publishing']);

        PublishPostTargetJob::dispatch($target->id)->onQueue('publishing');

        return true;
    }

    /**
     * Пересчитывает общий статус поста по статусам всех его целевых площадок.
     */
    public function recalculatePostStatus(Post $post): void
    {
        $targets = $post->targets()->get();

        if ($targets->isEmpty()) {
            return;
        }

        $statuses = $targets->pluck('status');

        if ($statuses->every(fn (string $status) => $status === 'published')) {
            $post->update([
                'status' => 'published',
                'published_at' => $post->published_at ?? now('UTC'),
            ]);

            return;
        }

        if ($statuses->contains('queued') || $statuses->contains('pending')) {
            $post->update(['status' => 'publishing']);

            return;
        }

        if ($statuses->contains('published') && $statuses->contains('failed')) {
            $post->update(['status' => 'partial_failed']);

            return;
        }

        $post->update(['status' => 'failed']);
    }
}
