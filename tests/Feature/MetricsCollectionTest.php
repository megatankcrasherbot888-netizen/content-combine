<?php

namespace Tests\Feature;

use App\Integrations\Publishers\RssPublisher;
use App\Integrations\Publishers\TelegramPublisher;
use App\Integrations\Publishers\VkPublisher;
use App\Models\Channel;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MetricsCollectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_telegram_fetch_metrics_parses_members_and_compact_views(): void
    {
        $user = $this->createUser();
        $channel = Channel::create([
            'user_id' => $user->id,
            'platform' => 'telegram',
            'name' => 'ТГ',
            'external_id' => '@gryaznulki12',
            'credentials' => ['bot_token' => '123456:TEST_TOKEN'],
            'is_active' => true,
        ]);
        $post = Post::create(['user_id' => $user->id, 'body' => 'Пост TG', 'status' => 'published']);
        $target = PostTarget::create([
            'post_id' => $post->id,
            'channel_id' => $channel->id,
            'status' => 'published',
            'external_post_id' => '42',
            'published_at' => now('UTC'),
            'idempotency_key' => 'm-tg-1',
        ]);

        Http::fake([
            'https://api.telegram.org/bot*/getChatMemberCount*' => Http::response(['ok' => true, 'result' => 315], 200),
            'https://t.me/gryaznulki12/42*' => Http::response(
                '<div class="tgme_widget_message_footer"><span class="tgme_widget_message_views">1.5K</span></div>',
                200
            ),
        ]);

        $metrics = app(TelegramPublisher::class)->fetchMetrics($target);
        $this->assertNotNull($metrics);
        $this->assertSame(1500, $metrics->views);
        $this->assertSame(315, $metrics->subscribersCount);
    }

    public function test_telegram_fetch_metrics_parses_plain_views(): void
    {
        $user = $this->createUser();
        $channel = Channel::create([
            'user_id' => $user->id,
            'platform' => 'telegram',
            'name' => 'ТГ',
            'external_id' => '@gryaznulki12',
            'credentials' => ['bot_token' => '123456:TEST_TOKEN'],
            'is_active' => true,
        ]);
        $post = Post::create(['user_id' => $user->id, 'body' => 'Пост TG plain', 'status' => 'published']);
        $target = PostTarget::create([
            'post_id' => $post->id,
            'channel_id' => $channel->id,
            'status' => 'published',
            'external_post_id' => '43',
            'published_at' => now('UTC'),
            'idempotency_key' => 'm-tg-2',
        ]);

        Http::fake([
            'https://api.telegram.org/bot*/getChatMemberCount*' => Http::response(['ok' => true, 'result' => 120], 200),
            'https://t.me/gryaznulki12/43*' => Http::response(
                '<span class="tgme_widget_message_views">248</span>',
                200
            ),
        ]);

        $metricsPlain = app(TelegramPublisher::class)->fetchMetrics($target);
        $this->assertSame(248, $metricsPlain->views);
        $this->assertSame(120, $metricsPlain->subscribersCount);
    }

    public function test_vk_fetch_metrics_collects_stats_and_falls_back_safely_on_error(): void
    {
        $user = $this->createUser();
        $channel = Channel::create([
            'user_id' => $user->id,
            'platform' => 'vk',
            'name' => 'ВК',
            'external_id' => 'club244256809',
            'credentials' => ['access_token' => 'vk-token'],
            'settings' => ['vk_mode' => 'wall'],
            'is_active' => true,
        ]);
        $post = Post::create(['user_id' => $user->id, 'body' => 'Пост VK', 'status' => 'published']);
        $target = PostTarget::create([
            'post_id' => $post->id,
            'channel_id' => $channel->id,
            'status' => 'published',
            'external_post_id' => '777',
            'published_at' => now('UTC'),
            'idempotency_key' => 'm-vk-1',
        ]);

        Http::fake([
            'https://api.vk.com/method/groups.getById' => Http::response([
                'response' => ['groups' => [['id' => 244256809, 'members_count' => 890]]],
            ], 200),
            'https://api.vk.com/method/wall.getById' => Http::response([
                'response' => [
                    'items' => [[
                        'id' => 777,
                        'views' => ['count' => 420],
                        'likes' => ['count' => 35],
                        'reposts' => ['count' => 7],
                        'comments' => ['count' => 11],
                    ]],
                ],
            ], 200),
        ]);

        $metrics = app(VkPublisher::class)->fetchMetrics($target);
        $this->assertSame(420, $metrics->views);
        $this->assertSame(35, $metrics->likes);
        $this->assertSame(7, $metrics->reposts);
        $this->assertSame(11, $metrics->comments);
        $this->assertSame(890, $metrics->subscribersCount);
    }

    public function test_vk_fetch_metrics_falls_back_safely_on_error(): void
    {
        $user = $this->createUser();
        $channel = Channel::create([
            'user_id' => $user->id,
            'platform' => 'vk',
            'name' => 'ВК',
            'external_id' => 'club244256809',
            'credentials' => ['access_token' => 'vk-token'],
            'settings' => ['vk_mode' => 'wall'],
            'is_active' => true,
        ]);
        $post = Post::create(['user_id' => $user->id, 'body' => 'Пост VK err', 'status' => 'published']);
        $target = PostTarget::create([
            'post_id' => $post->id,
            'channel_id' => $channel->id,
            'status' => 'published',
            'external_post_id' => '778',
            'published_at' => now('UTC'),
            'idempotency_key' => 'm-vk-2',
        ]);

        Http::fake([
            'https://api.vk.com/method/*' => Http::response([
                'error' => ['error_code' => 15, 'error_msg' => 'Access denied'],
            ], 200),
        ]);

        $fallback = app(VkPublisher::class)->fetchMetrics($target);
        $this->assertSame(0, $fallback->views);
        $this->assertNull($fallback->subscribersCount);
    }

    public function test_metrics_collect_sync_command_saves_snapshots_to_database(): void
    {
        $user = $this->createUser();
        $tg = Channel::create([
            'user_id' => $user->id,
            'platform' => 'telegram',
            'name' => 'ТГ',
            'external_id' => '@gryaznulki12',
            'credentials' => ['bot_token' => '123456:TEST_TOKEN'],
            'is_active' => true,
        ]);
        $rss = Channel::create([
            'user_id' => $user->id,
            'platform' => 'rss',
            'name' => 'RSS',
            'external_id' => 'main-blog',
            'is_active' => true,
        ]);

        $post = Post::create(['user_id' => $user->id, 'body' => 'Пост для метрик', 'status' => 'published']);
        $tgTarget = PostTarget::create([
            'post_id' => $post->id,
            'channel_id' => $tg->id,
            'status' => 'published',
            'external_post_id' => '10',
            'published_at' => now('UTC')->subDay(),
            'idempotency_key' => 'cmd-tg',
        ]);
        $rssTarget = PostTarget::create([
            'post_id' => $post->id,
            'channel_id' => $rss->id,
            'status' => 'published',
            'external_post_id' => 'rss-1',
            'published_at' => now('UTC')->subDay(),
            'idempotency_key' => 'cmd-rss',
        ]);

        Http::fake([
            'https://api.telegram.org/bot*/getChatMemberCount*' => Http::response(['ok' => true, 'result' => 50], 200),
            'https://t.me/gryaznulki12/10*' => Http::response('<span class="tgme_widget_message_views">2.5M</span>', 200),
        ]);

        $this->artisan('metrics:collect --sync')->assertExitCode(0);

        $this->assertDatabaseHas('post_metrics', [
            'post_target_id' => $tgTarget->id,
            'views' => 2500000,
            'subscribers_count' => 50,
        ]);
        $this->assertDatabaseHas('post_metrics', [
            'post_target_id' => $rssTarget->id,
            'views' => 0,
        ]);

        $rssMetrics = app(RssPublisher::class)->fetchMetrics($rssTarget);
        $this->assertSame(0, $rssMetrics->views);
    }

    public function test_telegram_fetch_metrics_falls_back_to_direct_when_proxy_fails(): void
    {
        config(['services.telegram.proxy' => 'http://dead-proxy:10809']);

        $user = $this->createUser();
        $channel = Channel::create([
            'user_id' => $user->id,
            'platform' => 'telegram',
            'name' => 'ТГ Fallback',
            'external_id' => '@gryaznulki12',
            'credentials' => ['bot_token' => '123456:TEST_TOKEN'],
            'is_active' => true,
        ]);
        $post = Post::create(['user_id' => $user->id, 'body' => 'Пост TG', 'status' => 'published']);
        $target = PostTarget::create([
            'post_id' => $post->id,
            'channel_id' => $channel->id,
            'status' => 'published',
            'external_post_id' => '99',
            'published_at' => now('UTC'),
            'idempotency_key' => 'm-tg-fb',
        ]);

        Http::fake(function (\Illuminate\Http\Client\Request $request, array $options) {
            if (! empty($options['proxy'])) {
                throw new \Illuminate\Http\Client\ConnectionException('Connection reset by peer');
            }

            if (str_contains($request->url(), 'getChatMemberCount')) {
                return Http::response(['ok' => true, 'result' => 77], 200);
            }

            return Http::response('<span class="tgme_widget_message_views">321</span>', 200);
        });

        $metrics = app(TelegramPublisher::class)->fetchMetrics($target);
        $this->assertNotNull($metrics);
        $this->assertSame(321, $metrics->views);
        $this->assertSame(77, $metrics->subscribersCount);
    }

    private function createUser(): User
    {
        return User::create([
            'name' => 'Софья',
            'email' => 'sofya-metrics+'.uniqid().'@example.com',
            'timezone' => 'Asia/Yekaterinburg',
            'password' => Hash::make('password123'),
        ]);
    }
}
