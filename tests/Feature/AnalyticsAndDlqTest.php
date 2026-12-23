<?php

namespace Tests\Feature;

use App\Jobs\CollectPostMetricsJob;
use App\Models\Channel;
use App\Models\Post;
use App\Models\PostMetric;
use App\Models\PostTarget;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class AnalyticsAndDlqTest extends TestCase
{
    use RefreshDatabase;

    public function test_analytics_dashboard_displays_kpis_filters_and_collects_metrics(): void
    {
        $user = $this->createUser();
        $tg = Channel::create([
            'user_id' => $user->id,
            'platform' => 'telegram',
            'name' => 'ТГ Аналитика',
            'external_id' => '@gryaznulki12',
            'credentials' => ['bot_token' => '123456:TEST_TOKEN'],
            'is_active' => true,
        ]);

        $post = Post::create([
            'user_id' => $user->id,
            'title' => 'Пост с охватами',
            'body' => 'Текст',
            'status' => 'published',
            'published_at' => now('UTC')->subDays(2),
        ]);
        $target = PostTarget::create([
            'post_id' => $post->id,
            'channel_id' => $tg->id,
            'status' => 'published',
            'external_post_id' => '55',
            'published_at' => now('UTC')->subDays(2),
            'idempotency_key' => 'an-k1',
        ]);

        PostMetric::create([
            'post_target_id' => $target->id,
            'views' => 1200,
            'likes' => 45,
            'reposts' => 10,
            'comments' => 5,
            'subscribers_count' => 300,
            'collected_at' => now('UTC')->subDay(),
        ]);

        $this->actingAs($user);

        $this->get('/analytics?days=7&channel_id='.$tg->id)
            ->assertOk()
            ->assertSee('Пост с охватами')
            ->assertSee('1 200')
            ->assertSee('300')
            ->assertSee('60'); // 45 + 10 + 5

        Queue::fake();

        $this->post('/analytics/collect')->assertRedirect();
        Queue::assertPushed(CollectPostMetricsJob::class, fn (CollectPostMetricsJob $job) => $job->postTargetId === $target->id);

        Http::fake([
            'https://api.telegram.org/bot*/getChatMemberCount*' => Http::response(['ok' => true, 'result' => 310], 200),
            'https://t.me/gryaznulki12/55*' => Http::response('<span class="tgme_widget_message_views">1.4K</span>', 200),
        ]);

        $this->post('/analytics/collect?sync=1')->assertRedirect();
        $this->assertDatabaseHas('post_metrics', [
            'post_target_id' => $target->id,
            'views' => 1400,
            'subscribers_count' => 310,
        ]);
    }

    public function test_dlq_lists_masked_failed_jobs_retries_and_deletes(): void
    {
        $user = $this->createUser();
        $channel = Channel::create([
            'user_id' => $user->id,
            'platform' => 'telegram',
            'name' => 'ТГ DLQ',
            'external_id' => '@gryaznulki12',
            'is_active' => true,
        ]);
        $post = Post::create(['user_id' => $user->id, 'title' => 'Сбойный пост', 'body' => 'Текст', 'status' => 'failed']);
        PostTarget::create([
            'post_id' => $post->id,
            'channel_id' => $channel->id,
            'status' => 'failed',
            'attempts' => 3,
            'last_error' => 'Timeout error',
            'idempotency_key' => 'dlq-t1',
        ]);

        $uuid = (string) Str::uuid();
        DB::table('failed_jobs')->insert([
            'uuid' => $uuid,
            'connection' => 'database',
            'queue' => 'publishing',
            'payload' => json_encode([
                'displayName' => 'App\\Jobs\\PublishPostTargetJob',
                'job' => 'Illuminate\\Queue\\CallQueuedHandler@call',
                'data' => [
                    'commandName' => 'App\\Jobs\\PublishPostTargetJob',
                    'command' => serialize(new \App\Jobs\PublishPostTargetJob(1)),
                ],
            ]),
            'exception' => "RuntimeException: Error at https://api.telegram.org/bot123456:VERY_SECRET_TOKEN/sendMessage\n#0 stack",
            'failed_at' => now('UTC'),
        ]);

        $this->actingAs($user);

        $this->get('/dlq')
            ->assertOk()
            ->assertSee('PublishPostTargetJob')
            ->assertSee('bot***')
            ->assertDontSee('VERY_SECRET_TOKEN')
            ->assertSee('Сбойный пост');

        // Проверка удаления записи
        $this->delete(route('dlq.destroy', $uuid))->assertRedirect();
        $this->assertDatabaseMissing('failed_jobs', ['uuid' => $uuid]);

        // Проверка retry с валидной записью
        $uuid2 = (string) Str::uuid();
        DB::table('failed_jobs')->insert([
            'uuid' => $uuid2,
            'connection' => 'database',
            'queue' => 'publishing',
            'payload' => json_encode([
                'uuid' => $uuid2,
                'displayName' => 'App\\Jobs\\PublishPostTargetJob',
                'job' => 'Illuminate\\Queue\\CallQueuedHandler@call',
                'data' => [
                    'commandName' => 'App\\Jobs\\PublishPostTargetJob',
                    'command' => serialize(new \App\Jobs\PublishPostTargetJob(1)),
                ],
            ]),
            'exception' => 'RuntimeException: temporary failure',
            'failed_at' => now('UTC'),
        ]);

        $this->post(route('dlq.retry', $uuid2))->assertRedirect();
        $this->assertDatabaseMissing('failed_jobs', ['uuid' => $uuid2]);
    }

    private function createUser(): User
    {
        return User::create([
            'name' => 'Илья',
            'email' => 'ilya-an+'.uniqid().'@example.com',
            'timezone' => 'Asia/Yekaterinburg',
            'password' => Hash::make('password123'),
        ]);
    }
}
