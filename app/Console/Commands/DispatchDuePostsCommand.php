<?php

namespace App\Console\Commands;

use App\Models\Post;
use App\Services\PostDispatchService;
use Illuminate\Console\Command;

class DispatchDuePostsCommand extends Command
{
    protected $signature = 'posts:dispatch-due';

    protected $description = 'Отправляет в очередь запланированные посты, время публикации которых наступило (UTC)';

    public function handle(PostDispatchService $dispatcher): int
    {
        $duePosts = Post::query()
            ->where('status', 'scheduled')
            ->whereNotNull('scheduled_at')
            ->where('scheduled_at', '<=', now('UTC'))
            ->orderBy('scheduled_at')
            ->get();

        $dispatched = 0;

        foreach ($duePosts as $post) {
            if ($dispatcher->dispatchPost($post) > 0) {
                $dispatched++;
            }
        }

        $this->info("Отправлено в очередь постов: {$dispatched}");

        return self::SUCCESS;
    }
}
