<?php

namespace Tests\Feature;

use App\Jobs\PublishPostTargetJob;
use App\Models\Channel;
use App\Models\Post;
use App\Models\PostMetric;
use App\Models\PostTarget;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ApiAndSwaggerTest extends TestCase
{
    use RefreshDatabase;

    public function test_api_v1_requires_bearer_token(): void
    {
        $this->getJson('/api/v1/channels')->assertUnauthorized();
        $this->getJson('/api/v1/posts')->assertUnauthorized();
        $this->getJson('/api/v1/analytics/summary')->assertUnauthorized();
        $this->getJson('/api/v1/dlq')->assertUnauthorized();
    }

    public function test_token_issuance_and_full_api_v1_crud_with_authorization(): void
    {
        Queue::fake();

        $owner = $this->createUser();
        $other = $this->createUser();

        // Выпуск токена через профиль
        $issueResponse = $this->actingAs($owner)
            ->post('/profile/tokens', ['token_name' => 'Swagger Test']);
        $issueResponse->assertRedirect('/profile');

        $plainToken = session('new_api_token');
        $this->assertNotEmpty($plainToken);
        $this->assertStringStartsWith('cc_', $plainToken);

        $headers = ['Authorization' => "Bearer {$plainToken}"];

        // Каналы: POST + GET + маскировка секретов + DELETE
        $channelResp = $this->withHeaders($headers)->postJson('/api/v1/channels', [
            'platform' => 'telegram',
            'name' => 'API ТГ Канал',
            'external_id' => '@api_chan',
            'credentials' => ['bot_token' => '999999:SUPER_SECRET_API_TOKEN'],
        ])->assertCreated();

        $channelId = $channelResp->json('data.id');
        $this->assertStringNotContainsString('SUPER_SECRET_API_TOKEN', $channelResp->getContent());

        $this->withHeaders($headers)
            ->getJson('/api/v1/channels')
            ->assertOk()
            ->assertDontSee('SUPER_SECRET_API_TOKEN')
            ->assertJsonPath('data.0.name', 'API ТГ Канал');

        // Посты: POST + GET + publish + retry-failed + DELETE
        $postResp = $this->withHeaders($headers)->postJson('/api/v1/posts', [
            'title' => 'Пост из API',
            'body' => 'Текст поста из REST API',
            'channel_ids' => [$channelId],
            'action' => 'draft',
        ])->assertCreated();

        $postId = $postResp->json('data.id');

        $this->withHeaders($headers)
            ->getJson('/api/v1/posts')
            ->assertOk()
            ->assertJsonPath('data.0.id', $postId);

        $this->withHeaders($headers)
            ->getJson("/api/v1/posts/{$postId}")
            ->assertOk()
            ->assertJsonPath('data.title', 'Пост из API');

        // Чужой пользователь получает 403 при обращении к чужим ресурсам
        $otherChannel = Channel::create([
            'user_id' => $other->id,
            'platform' => 'rss',
            'name' => 'Чужой',
            'external_id' => 'alien',
            'is_active' => true,
        ]);
        $otherPost = Post::create(['user_id' => $other->id, 'body' => 'Чужой пост', 'status' => 'draft']);

        $this->withHeaders($headers)->deleteJson("/api/v1/channels/{$otherChannel->id}")->assertForbidden();
        $this->withHeaders($headers)->getJson("/api/v1/posts/{$otherPost->id}")->assertForbidden();
        $this->withHeaders($headers)->deleteJson("/api/v1/posts/{$otherPost->id}")->assertForbidden();

        // Retry-failed ставит только failed-цель
        $target = PostTarget::where('post_id', $postId)->firstOrFail();
        $target->update(['status' => 'failed', 'last_error' => 'Temporary']);

        $this->withHeaders($headers)
            ->postJson("/api/v1/posts/{$postId}/retry-failed")
            ->assertOk()
            ->assertJsonPath('queued_targets', 1);

        Queue::assertPushed(PublishPostTargetJob::class, fn ($job) => $job->postTargetId === $target->id);

        // Analytics summary
        $target->update(['status' => 'published', 'published_at' => now('UTC')]);
        PostMetric::create([
            'post_target_id' => $target->id,
            'views' => 500,
            'likes' => 20,
            'reposts' => 5,
            'comments' => 3,
            'subscribers_count' => 100,
            'collected_at' => now('UTC'),
        ]);

        $this->withHeaders($headers)
            ->getJson('/api/v1/analytics/summary?days=30')
            ->assertOk()
            ->assertJsonPath('kpis.total_views', 500)
            ->assertJsonPath('kpis.total_engagement', 28)
            ->assertJsonPath('kpis.total_subscribers', 100);

        // DLQ
        $this->withHeaders($headers)
            ->getJson('/api/v1/dlq')
            ->assertOk()
            ->assertJsonStructure(['failed_jobs', 'failed_targets']);

        // Удаление своих ресурсов
        $this->withHeaders($headers)->deleteJson("/api/v1/posts/{$postId}")->assertOk();
        $this->withHeaders($headers)->deleteJson("/api/v1/channels/{$channelId}")->assertOk();
    }

    public function test_openapi_spec_and_swagger_ui_are_accessible(): void
    {
        $specResponse = $this->getJson('/api/openapi.json');
        $specResponse->assertOk()
            ->assertJsonPath('openapi', '3.0.3')
            ->assertJsonStructure([
                'info',
                'components' => ['securitySchemes' => ['bearerAuth']],
                'paths' => [
                    '/api/health',
                    '/api/v1/channels',
                    '/api/v1/posts',
                    '/api/v1/posts/{post}/retry-failed',
                    '/api/v1/analytics/summary',
                    '/api/v1/dlq',
                ],
            ]);

        $this->get('/api/documentation')
            ->assertOk()
            ->assertSee('swagger-ui')
            ->assertSee('/api/openapi.json');
    }

    private function createUser(): User
    {
        return User::create([
            'name' => 'Илья',
            'email' => 'ilya-api+'.uniqid().'@example.com',
            'timezone' => 'Asia/Yekaterinburg',
            'password' => Hash::make('password123'),
        ]);
    }
}
