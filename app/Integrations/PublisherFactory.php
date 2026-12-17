<?php

namespace App\Integrations;

use App\Integrations\Contracts\PlatformPublisherInterface;
use App\Integrations\Publishers\RssPublisher;
use App\Integrations\Publishers\TelegramPublisher;
use App\Integrations\Publishers\VkPublisher;
use App\Integrations\Publishers\WordPressPublisher;
use InvalidArgumentException;

class PublisherFactory
{
    public function for(string $platform): PlatformPublisherInterface
    {
        return match ($platform) {
            'telegram' => app(TelegramPublisher::class),
            'vk' => app(VkPublisher::class),
            'rss' => app(RssPublisher::class),
            'wordpress' => app(WordPressPublisher::class),
            default => throw new InvalidArgumentException("Адаптер публикации для площадки '{$platform}' не найден."),
        };
    }
}
