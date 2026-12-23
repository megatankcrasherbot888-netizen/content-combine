<?php

namespace App\Integrations\Publishers;

use App\Integrations\Contracts\PlatformPublisherInterface;
use App\Integrations\DTO\PostMetricsData;
use App\Integrations\DTO\PublishResult;
use App\Integrations\Services\ContentAdaptationService;
use App\Models\Channel;
use App\Models\Post;
use App\Models\PostTarget;

class RssPublisher implements PlatformPublisherInterface
{
    public function __construct(
        private readonly ContentAdaptationService $adaptation
    ) {}

    public function platform(): string
    {
        return 'rss';
    }

    public function validate(Post $post, Channel $channel): array
    {
        $post->loadMissing('media');

        $errors = [];
        if (trim((string) $channel->external_id) === '') {
            $errors[] = 'Для RSS-канала должен быть указан slug.';
        }

        $mimes = $post->media->pluck('mime_type')->all();

        return array_merge(
            $errors,
            $this->adaptation->validate($post->body, 'rss', $post->media->count(), $mimes)
        );
    }

    public function publish(PostTarget $target): PublishResult
    {
        $target->loadMissing(['post', 'channel']);

        $channel = $target->channel;
        $post = $target->post;
        $slug = trim((string) $channel->external_id);

        if ($slug === '') {
            return PublishResult::fail('У RSS-канала не указан slug.');
        }

        return PublishResult::ok(
            externalPostId: "rss-{$channel->id}-{$post->id}",
            externalUrl: url("/rss/{$slug}#post-{$post->id}"),
        );
    }

    public function update(PostTarget $target): PublishResult
    {
        return PublishResult::ok(
            externalPostId: $target->external_post_id,
            externalUrl: $target->external_url,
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
}
