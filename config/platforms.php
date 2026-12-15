<?php

return [
    'telegram' => [
        'label' => 'Telegram',
        'icon' => 'bi-telegram',
        'badge_class' => 'bg-info text-dark',
        'max_text_length' => 4096,
        'max_caption_length' => 1024,
        'max_media' => 10,
        'allowed_mimes' => ['image/jpeg', 'image/png', 'image/webp', 'image/gif'],
    ],
    'vk' => [
        'label' => 'ВКонтакте',
        'icon' => 'bi-people-fill',
        'badge_class' => 'bg-primary',
        'max_text_length' => 15000,
        'max_caption_length' => 15000,
        'max_media' => 10,
        'allowed_mimes' => ['image/jpeg', 'image/png', 'image/gif'],
    ],
    'rss' => [
        'label' => 'RSS-лента',
        'icon' => 'bi-rss-fill',
        'badge_class' => 'bg-warning text-dark',
        'max_text_length' => 50000,
        'max_caption_length' => 50000,
        'max_media' => 10,
        'allowed_mimes' => ['image/jpeg', 'image/png', 'image/webp', 'image/gif'],
    ],
    'wordpress' => [
        'label' => 'WordPress',
        'icon' => 'bi-wordpress',
        'badge_class' => 'bg-secondary',
        'max_text_length' => 65000,
        'max_caption_length' => 65000,
        'max_media' => 20,
        'allowed_mimes' => ['image/jpeg', 'image/png', 'image/webp', 'image/gif'],
    ],
];
