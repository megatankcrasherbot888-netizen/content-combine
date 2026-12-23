<?php

namespace Database\Seeders;

use App\Models\Channel;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $user = User::query()->updateOrCreate(
            ['email' => 'demo@example.com'],
            [
                'name' => 'Демо Пользователь',
                'timezone' => 'Asia/Yekaterinburg',
                'password' => Hash::make('password123'),
            ]
        );

        $telegramToken = config('services.telegram.bot_token');
        $vkToken = config('services.vk.access_token');
        $vkGroupId = config('services.vk.group_id', '244256809');

        Channel::query()->updateOrCreate(
            [
                'user_id' => $user->id,
                'platform' => 'telegram',
                'external_id' => config('services.telegram.default_channel', '@gryaznulki12'),
            ],
            [
                'name' => 'Telegram Грязнульки',
                'credentials' => $telegramToken ? ['bot_token' => $telegramToken] : null,
                'settings' => ['parse_mode' => 'HTML'],
                'is_active' => true,
            ]
        );

        Channel::query()->updateOrCreate(
            [
                'user_id' => $user->id,
                'platform' => 'vk',
                'external_id' => 'club'.$vkGroupId,
            ],
            [
                'name' => 'Сообщество ВК',
                'credentials' => array_filter([
                    'group_id' => $vkGroupId,
                    'access_token' => $vkToken ?: null,
                ], static fn ($value) => $value !== null && $value !== ''),
                'settings' => [
                    'from_group' => true,
                    'vk_mode' => config('services.vk.mode', 'wall'),
                    'peer_id' => config('services.vk.peer_id'),
                ],
                'is_active' => true,
            ]
        );

        Channel::query()->updateOrCreate(
            [
                'user_id' => $user->id,
                'platform' => 'rss',
                'external_id' => 'main-blog',
            ],
            [
                'name' => 'Основной блог',
                'credentials' => null,
                'settings' => ['language' => 'ru'],
                'is_active' => true,
            ]
        );
    }
}
