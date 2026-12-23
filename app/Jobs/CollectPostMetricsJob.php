<?php

namespace App\Jobs;

use App\Models\PostTarget;
use App\Services\MetricsCollectionService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class CollectPostMetricsJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /**
     * @var list<int>
     */
    public array $backoff = [30, 60];

    public int $timeout = 60;

    public function __construct(
        public readonly int $postTargetId
    ) {}

    public function handle(MetricsCollectionService $collector): void
    {
        $target = PostTarget::with(['channel', 'post'])->find($this->postTargetId);
        if ($target === null || $target->status !== 'published') {
            return;
        }

        $collector->collectForTarget($target);
    }
}
