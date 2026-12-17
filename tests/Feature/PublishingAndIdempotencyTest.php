<?php

namespace Tests\Feature;

use App\Jobs\PublishPostTargetJob;
use App\Models\Channel;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\User;
use App\Services\PostDispatchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class PublishingAndIdempotencyTest extends TestCase
{
    use RefreshDatabase;

    public function test_scheduler_dispatches_only_due_posts_in_utc(): void
    {
        Queue::fake();

        $user = $this->createUser();
        $tg = Channel::create([
            'user_id' => $user->id,
            'platform' => 'telegram',
            'name' => 'ТГ',
            'external_id' => '@gryaznulki12',
            'credentials' => ['bot_token' => 'tg-token'],
            'is_active' => true,
        ]);

        $duePost = Post::create([
            'user_id' => $user->id,
            'body' => 'Пора публиковать',
            'status' => 'scheduled',
            'scheduled_at' => now('UTC')->subMinutes(5),
        ]);
        $dueTarget = PostTarget::create([
            'post_id' => $duePost->id,
            'channel_id' => $tg->id,
            'status' => 'pending',
            'idempotency_key' => 'due-key-1',
        ]);

        $futurePost = Post::create([
            'user_id' => $user->id,
            'body' => 'Ещё рано',
            'status' => 'scheduled',
            'scheduled_at' => now('UTC')->addHour(),
        ]);
        $futureTarget = PostTarget::create([
            'post_id' => $futurePost->id,
            'channel_id' => $tg->id,
            'status' => 'pending',
            'idempotency_key' => 'future-key-1',
        ]);

        $this->artisan('posts:dispatch-due')->assertExitCode(0);

        Queue::assertPushed(PublishPostTargetJob::class, function (PublishPostTargetJob $job) use ($dueTarget): bool {
            return $job->postTargetId === $dueTarget->id && $job->queue === 'publishing';
        });
        Queue::assertNotPushed(PublishPostTargetJob::class, function (PublishPostTargetJob $job) use ($futureTarget): bool {
            return $job->postTargetId === $futureTarget->id;
        });

        $this->assertSame('publishing', $duePost->fresh()->status);
        $this->assertSame('scheduled', $futurePost->fresh()->status);
    }

    public function test_partial_failure_and_retry_only_failed_without_telegram_duplicate(): void
    {
        config(['queue.default' => 'database']);

        $user = $this->createUser();
        $tg = Channel::create([
            'user_id' => $user->id,
            'platform' => 'telegram',
            'name' => 'ТГ',
            'external_id' => '@gryaznulki12',
            'credentials' => ['bot_token' => 'tg-token'],
            'is_active' => true,
        ]);
        $vk = Channel::create([
            'user_id' => $user->id,
            'platform' => 'vk',
            'name' => 'ВК',
            'external_id' => 'club244256809',
            'credentials' => ['access_token' => 'vk-token'],
            'settings' => ['vk_mode' => 'wall'],
            'is_active' => true,
        ]);

        $post = Post::create([
            'user_id' => $user->id,
            'body' => 'Кросс-пост с частичным сбоем',
            'status' => 'draft',
        ]);

        $tgTarget = PostTarget::create([
            'post_id' => $post->id,
            'channel_id' => $tg->id,
            'status' => 'pending',
            'idempotency_key' => 'idem-tg-1',
        ]);
        $vkTarget = PostTarget::create([
            'post_id' => $post->id,
            'channel_id' => $vk->id,
            'status' => 'pending',
            'idempotency_key' => 'idem-vk-1',
        ]);

        $telegramCallCount = 0;
        $vkShouldFail = true;

        Http::fake(function ($request) use (&$telegramCallCount, &$vkShouldFail) {
            if (str_contains($request->url(), 'api.telegram.org')) {
                $telegramCallCount++;

                return Http::response([
                    'ok' => true,
                    'result' => ['message_id' => 555],
                ], 200);
            }

            if (str_contains($request->url(), 'api.vk.com/method/wall.post')) {
                if ($vkShouldFail) {
                    return Http::response([
                        'error' => [
                            'error_code' => 27,
                            'error_msg' => 'Group auth failed',
                        ],
                    ], 200);
                }

                return Http::response([
                    'response' => ['post_id' => 777],
                ], 200);
            }

            return Http::response([], 404);
        });

        $dispatcher = app(PostDispatchService::class);
        $count = $dispatcher->dispatchPost($post);
        $this->assertSame(2, $count);

        // Запускаем воркер очередей: TG проходит, VK падает на 3 попытках с backoff [10, 30, 60]
        $this->artisan('queue:work', [
            'connection' => 'database',
            '--queue' => 'publishing',
            '--stop-when-empty' => true,
        ])->assertExitCode(0);

        $this->travel(15)->seconds();
        $this->artisan('queue:work', [
            'connection' => 'database',
            '--queue' => 'publishing',
            '--stop-when-empty' => true,
        ])->assertExitCode(0);

        $this->travel(35)->seconds();
        $this->artisan('queue:work', [
            'connection' => 'database',
            '--queue' => 'publishing',
            '--stop-when-empty' => true,
        ])->assertExitCode(0);

        $tgTarget->refresh();
        $vkTarget->refresh();
        $post->refresh();

        $this->assertSame('published', $tgTarget->status);
        $this->assertSame('555', $tgTarget->external_post_id);
        $this->assertSame('failed', $vkTarget->status);
        $this->assertSame(3, $vkTarget->attempts);
        $this->assertNotEmpty($vkTarget->last_error);
        $this->assertSame('partial_failed', $post->status);
        $this->assertDatabaseCount('failed_jobs', 1);
        $this->assertSame(1, $telegramCallCount);

        // Чиним VK и запускаем докатку только упавших целей
        $vkShouldFail = false;
        $retried = $dispatcher->dispatchPost($post, onlyFailed: true);
        $this->assertSame(1, $retried);

        // Отдельно пробуем перезапустить уже опубликованный TG (не должно сработать и не должно слать запрос)
        $this->assertFalse($dispatcher->dispatchSingleTarget($tgTarget));
        PublishPostTargetJob::dispatchSync($tgTarget->id);

        $this->artisan('queue:work', [
            'connection' => 'database',
            '--queue' => 'publishing',
            '--stop-when-empty' => true,
            '--tries' => 1,
        ])->assertExitCode(0);

        $tgTarget->refresh();
        $vkTarget->refresh();
        $post->refresh();

        $this->assertSame(1, $telegramCallCount, 'Дубль в Telegram не должен отправляться');
        $this->assertSame('published', $vkTarget->status);
        $this->assertSame('777', $vkTarget->external_post_id);
        $this->assertSame('published', $post->status);
    }

    private function createUser(): User
    {
        return User::create([
            'name' => 'Софья',
            'email' => 'sofya-queue+'.uniqid().'@example.com',
            'timezone' => 'Asia/Yekaterinburg',
            'password' => Hash::make('password123'),
        ]);
    }
}
