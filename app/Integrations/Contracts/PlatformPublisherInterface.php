<?php

namespace App\Integrations\Contracts;

use App\Integrations\DTO\PostMetricsData;
use App\Integrations\DTO\PublishResult;
use App\Models\Channel;
use App\Models\Post;
use App\Models\PostTarget;

interface PlatformPublisherInterface
{
    public function platform(): string;

    /**
     * Проверяет пост и настройки канала перед публикацией.
     *
     * @return list<string>
     */
    public function validate(Post $post, Channel $channel): array;

    public function publish(PostTarget $target): PublishResult;

    public function update(PostTarget $target): PublishResult;

    public function fetchMetrics(PostTarget $target): ?PostMetricsData;
}
