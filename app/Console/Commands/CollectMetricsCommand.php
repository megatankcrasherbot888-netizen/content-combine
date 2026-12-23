<?php

namespace App\Console\Commands;

use App\Jobs\CollectPostMetricsJob;
use App\Models\PostTarget;
use App\Services\MetricsCollectionService;
use Illuminate\Console\Command;

class CollectMetricsCommand extends Command
{
    protected $signature = 'metrics:collect {--sync : Собрать метрики синхронно без постановки в очередь}';

    protected $description = 'Собирает охваты, реакции и подписчиков по опубликованным целям за последние 30 дней';

    public function handle(MetricsCollectionService $collector): int
    {
        if ($this->option('sync')) {
            $count = $collector->collectAll();
            $this->info("Собрано срезов метрик: {$count}");

            return self::SUCCESS;
        }

        $since = now('UTC')->subDays(30);

        $targetIds = PostTarget::query()
            ->where('status', 'published')
            ->where(function ($q) use ($since): void {
                $q->where('published_at', '>=', $since)
                    ->orWhere(function ($q2) use ($since): void {
                        $q2->whereNull('published_at')
                            ->where('updated_at', '>=', $since);
                    });
            })
            ->pluck('id');

        foreach ($targetIds as $targetId) {
            CollectPostMetricsJob::dispatch((int) $targetId);
        }

        $this->info("Поставлено задач сбора метрик в очередь: {$targetIds->count()}");

        return self::SUCCESS;
    }
}
