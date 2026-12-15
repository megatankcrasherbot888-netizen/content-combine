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

        $telegramToken = env('TELEGRAM_BOT_TOKEN');
        $vkToken = env('VK_ACCESS_TOKEN');

        Channel::query()->updateOrCreate(
            [
                'user_id' => $user->id,
                'platform' => 'telegram',
                'external_id' => env('TELEGRAM_DEFAULT_CHANNEL', '@gryaznulki12'),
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
                'external_id' => 'club244256809',
            ],
            [
                'name' => 'Сообщество ВК',
                'credentials' => [
                    'group_id' => env('VK_GROUP_ID', '244256809'),
                    'access_token' => $vkToken ?: null,
                ],
                'settings' => ['from_group' => true],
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
