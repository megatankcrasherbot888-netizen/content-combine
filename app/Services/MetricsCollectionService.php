<?php

namespace App\Services;

use App\Integrations\PublisherFactory;
use App\Jobs\CollectPostMetricsJob;
use App\Models\PostMetric;
use App\Models\PostTarget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Throwable;

class MetricsCollectionService
{
    public function __construct(
        private readonly PublisherFactory $factory
    ) {}

    /**
     * Собирает свежий срез метрик по одной опубликованной цели.
     */
    public function collectForTarget(PostTarget $target): ?PostMetric
    {
        $target->loadMissing(['channel', 'post']);

        if ($target->channel === null || $target->status !== 'published') {
            return null;
        }

        try {
            $data = $this->factory->for($target->channel->platform)->fetchMetrics($target);
        } catch (Throwable $e) {
            Log::warning('Ошибка сбора метрик для цели публикации', [
                'post_target_id' => $target->id,
                'platform' => $target->channel->platform,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        if ($data === null) {
            return null;
        }

        return PostMetric::create([
            'post_target_id' => $target->id,
            'views' => max(0, $data->views),
            'likes' => max(0, $data->likes),
            'reposts' => max(0, $data->reposts),
            'comments' => max(0, $data->comments),
            'subscribers_count' => $data->subscribersCount !== null ? max(0, $data->subscribersCount) : null,
            'collected_at' => now('UTC'),
        ]);
    }

    /**
     * Собирает метрики синхронно по всем опубликованным целям за последние 30 дней.
     */
    public function collectAll(?int $userId = null): int
    {
        $targets = $this->eligibleTargetsQuery($userId)
            ->with(['channel', 'post'])
            ->get();

        $collected = 0;

        foreach ($targets as $target) {
            if ($this->collectForTarget($target) !== null) {
                $collected++;
            }
        }

        return $collected;
    }

    /**
     * Ставит задачи сбора метрик в очередь и возвращает число поставленных целей.
     */
    public function dispatchAll(?int $userId = null): int
    {
        $targetIds = $this->eligibleTargetsQuery($userId)->pluck('id');

        foreach ($targetIds as $targetId) {
            CollectPostMetricsJob::dispatch((int) $targetId);
        }

        return $targetIds->count();
    }

    /**
     * @return Builder<PostTarget>
     */
    private function eligibleTargetsQuery(?int $userId = null): Builder
    {
        $since = now('UTC')->subDays(30);

        $query = PostTarget::query()
            ->where('status', 'published')
            ->where(function ($q) use ($since): void {
                $q->where('published_at', '>=', $since)
                    ->orWhere(function ($q2) use ($since): void {
                        $q2->whereNull('published_at')
                            ->where('updated_at', '>=', $since);
                    });
            });

        if ($userId !== null) {
            $query->whereHas('post', fn ($q) => $q->where('user_id', $userId));
        }

        return $query;
    }
}
