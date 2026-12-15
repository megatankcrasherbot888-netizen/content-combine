<?php

namespace App\Integrations\DTO;

readonly class PostMetricsData
{
    public function __construct(
        public int $views,
        public int $likes,
        public int $reposts,
        public int $comments,
        public ?int $subscribersCount = null,
    ) {}
}
