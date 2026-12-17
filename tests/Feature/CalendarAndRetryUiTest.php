<?php

namespace Tests\Feature;

use App\Jobs\PublishPostTargetJob;
use App\Models\Channel;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CalendarAndRetryUiTest extends TestCase
{
    use RefreshDatabase;

    public function test_calendar_renders_posts_by_user_timezone_and_supports_month_and_filters(): void
    {
        $user = $this->createUser('Asia/Yekaterinburg');

        $tg = Channel::create([
            'user_id' => $user->id,
            'platform' => 'telegram',
            'name' => 'ТГ Канал',
            'external_id' => '@gryaznulki12',
            'is_active' => true,
        ]);

        $rss = Channel::create([
            'user_id' => $user->id,
            'platform' => 'rss',
            'name' => 'Блог RSS',
            'external_id' => 'main-blog',
            'is_active' => true,
        ]);

        // 2026-12-15 21:00 UTC => 2026-12-16 02:00 Asia/Yekaterinburg
        $decPost = Post::create([
            'user_id' => $user->id,
            'title' => 'Ночной пост в ЕКБ',
            'body' => 'Текст декабрьского поста',
            'status' => 'scheduled',
            'scheduled_at' => '2026-12-15 21:00:00',
        ]);
        PostTarget::create([
            'post_id' => $decPost->id,
            'channel_id' => $tg->id,
            'status' => 'pending',
            'idempotency_key' => 'cal-k1',
        ]);

        $janPost = Post::create([
            'user_id' => $user->id,
            'title' => 'Январский релиз',
            'body' => 'Текст январского поста',
            'status' => 'draft',
            'scheduled_at' => '2027-01-10 10:00:00',
        ]);
        PostTarget::create([
            'post_id' => $janPost->id,
            'channel_id' => $rss->id,
            'status' => 'pending',
            'idempotency_key' => 'cal-k2',
        ]);

        $badPost = Post::create([
            'user_id' => $user->id,
            'title' => 'Упавший пост',
            'body' => 'Ошибка доставки',
            'status' => 'partial_failed',
            'scheduled_at' => '2026-12-10 08:00:00',
        ]);

        $this->actingAs($user);

        $this->get('/calendar?month=2026-12')
            ->assertOk()
            ->assertSee('Декабрь 2026')
            ->assertSee('Ночной пост в ЕКБ')
            ->assertSee('02:00')
            ->assertSee('Упавший пост')
            ->assertDontSee('Январский релиз');

        $this->get('/calendar?month=2027-01')
            ->assertOk()
            ->assertSee('Январь 2027')
            ->assertSee('Январский релиз');

        $this->get('/calendar?month=2026-12&status=scheduled&channel_id='.$tg->id)
            ->assertOk()
            ->assertSee('Ночной пост в ЕКБ');

        $this->get('/calendar?month=2026-12&channel_id='.$rss->id)
            ->assertOk()
            ->assertDontSee('Ночной пост в ЕКБ');
    }

    public function test_publish_now_and_retry_failed_routes_work_and_forbid_other_users(): void
    {
        Queue::fake();

        $owner = $this->createUser();
        $stranger = $this->createUser();

        $tg = Channel::create([
            'user_id' => $owner->id,
            'platform' => 'telegram',
            'name' => 'ТГ',
            'external_id' => '@gryaznulki12',
            'is_active' => true,
        ]);
        $vk = Channel::create([
            'user_id' => $owner->id,
            'platform' => 'vk',
            'name' => 'ВК',
            'external_id' => 'club244256809',
            'is_active' => true,
        ]);

        // 1. Создание с режимом publish_now
        $this->actingAs($owner)->post('/posts', [
            'title' => 'Срочный пост',
            'body' => 'Мгновенная публикация',
            'channels' => [$tg->id],
            'mode' => 'publish_now',
        ])->assertRedirect();

        Queue::assertPushed(PublishPostTargetJob::class, 1);

        // 2. Черновик -> POST /posts/{post}/publish-now
        $draft = Post::create([
            'user_id' => $owner->id,
            'body' => 'Черновик',
            'status' => 'draft',
        ]);
        $draftTarget = PostTarget::create([
            'post_id' => $draft->id,
            'channel_id' => $tg->id,
            'status' => 'pending',
            'idempotency_key' => 'now-k1',
        ]);

        $this->actingAs($stranger)->post(route('posts.publish-now', $draft))->assertForbidden();

        $this->actingAs($owner)
            ->post(route('posts.publish-now', $draft))
            ->assertRedirect(route('posts.show', $draft));

        Queue::assertPushed(PublishPostTargetJob::class, fn (PublishPostTargetJob $j) => $j->postTargetId === $draftTarget->id);

        // 3. Частичный сбой -> retry-failed ставит в очередь только failed-цель
        $partial = Post::create([
            'user_id' => $owner->id,
            'body' => 'Частичный сбой',
            'status' => 'partial_failed',
        ]);
        $okTarget = PostTarget::create([
            'post_id' => $partial->id,
            'channel_id' => $tg->id,
            'status' => 'published',
            'external_post_id' => '999',
            'idempotency_key' => 'part-tg',
        ]);
        $failTarget = PostTarget::create([
            'post_id' => $partial->id,
            'channel_id' => $vk->id,
            'status' => 'failed',
            'last_error' => 'VK API ошибка #27',
            'idempotency_key' => 'part-vk',
        ]);

        $this->actingAs($stranger)->post(route('posts.retry-failed', $partial))->assertForbidden();
        $this->actingAs($stranger)->post(route('post-targets.retry', $failTarget))->assertForbidden();

        $this->actingAs($owner)->post(route('posts.retry-failed', $partial))->assertRedirect();

        Queue::assertPushed(PublishPostTargetJob::class, fn (PublishPostTargetJob $j) => $j->postTargetId === $failTarget->id);
        Queue::assertNotPushed(PublishPostTargetJob::class, fn (PublishPostTargetJob $j) => $j->postTargetId === $okTarget->id);
    }

    public function test_channels_index_shows_rss_link_and_vk_settings_save_cleanly(): void
    {
        $user = $this->createUser();
        $this->actingAs($user);

        $this->post('/channels', [
            'platform' => 'vk',
            'name' => 'ВК Сообщения',
            'external_id' => 'club244256809',
            'vk_mode' => 'messages',
            'peer_id' => '2000000005',
            'is_active' => '1',
        ])->assertRedirect('/channels');

        $vkChannel = Channel::query()->where('platform', 'vk')->firstOrFail();
        $this->assertSame('messages', $vkChannel->settings['vk_mode']);
        $this->assertSame('2000000005', $vkChannel->settings['peer_id']);

        Channel::create([
            'user_id' => $user->id,
            'platform' => 'rss',
            'name' => 'Основной блог',
            'external_id' => 'main-blog',
            'is_active' => true,
        ]);

        $this->get('/channels')
            ->assertOk()
            ->assertSee('/rss/main-blog')
            ->assertSee('Сообщения (messages)');
    }

    private function createUser(string $timezone = 'Asia/Yekaterinburg'): User
    {
        return User::create([
            'name' => 'Илья',
            'email' => 'ilya-ui+'.uniqid().'@example.com',
            'timezone' => $timezone,
            'password' => Hash::make('password123'),
        ]);
    }
}
