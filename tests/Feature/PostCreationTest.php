<?php

namespace Tests\Feature;

use App\Integrations\Services\ContentAdaptationService;
use App\Models\Channel;
use App\Models\Post;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PostCreationTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_is_redirected_from_protected_pages(): void
    {
        $this->get('/posts')->assertRedirect('/login');
        $this->get('/posts/create')->assertRedirect('/login');
        $this->get('/channels')->assertRedirect('/login');
    }

    public function test_authenticated_user_can_view_all_pages_and_masked_channel_tokens(): void
    {
        $user = User::create([
            'name' => 'Илья',
            'email' => 'ilya@example.com',
            'timezone' => 'Asia/Yekaterinburg',
            'password' => Hash::make('password123'),
        ]);

        $channel = Channel::create([
            'user_id' => $user->id,
            'platform' => 'telegram',
            'name' => 'Тест ТГ',
            'external_id' => '@test_chan',
            'credentials' => ['bot_token' => '999999:SECRET_TOKEN_XYZ123'],
            'is_active' => true,
        ]);

        $this->actingAs($user);

        $this->get('/posts')->assertOk();
        $this->get('/posts/create')->assertOk();
        $this->get('/channels')->assertOk()->assertDontSee('SECRET_TOKEN_XYZ123')->assertSee('••••••Z123');
        $this->get("/channels/{$channel->id}/edit")->assertOk()->assertDontSee('SECRET_TOKEN_XYZ123');
        $this->get('/calendar')->assertOk();
        $this->get('/analytics')->assertOk();
        $this->get('/dlq')->assertOk();
        $this->get('/profile')->assertOk();
    }

    public function test_post_creation_converts_scheduled_time_to_utc_uploads_media_and_creates_targets(): void
    {
        Storage::fake('s3');

        $user = User::create([
            'name' => 'Илья',
            'email' => 'creator@example.com',
            'timezone' => 'Asia/Yekaterinburg',
            'password' => Hash::make('password123'),
        ]);

        $tg = Channel::create([
            'user_id' => $user->id,
            'platform' => 'telegram',
            'name' => 'ТГ Канал',
            'external_id' => '@gryaznulki12',
            'is_active' => true,
        ]);

        $vk = Channel::create([
            'user_id' => $user->id,
            'platform' => 'vk',
            'name' => 'ВК Группа',
            'external_id' => 'club244256809',
            'is_active' => true,
        ]);

        $file = UploadedFile::fake()->image('photo.jpg', 100, 100);

        $response = $this->actingAs($user)->post('/posts', [
            'title' => 'Утренний анонс',
            'body' => '<p>Привет из <b>Екатеринбурга</b>!</p>',
            'channels' => [$tg->id, $vk->id],
            'mode' => 'scheduled',
            'scheduled_at' => '2026-12-20T15:00',
            'media' => [$file],
        ]);

        $post = Post::query()->firstOrFail();
        $response->assertRedirect(route('posts.show', $post));

        $this->assertSame('scheduled', $post->status);
        $this->assertSame('2026-12-20 10:00:00', $post->scheduled_at->format('Y-m-d H:i:s'));

        $this->assertDatabaseCount('post_media', 1);
        $media = $post->media()->firstOrFail();
        Storage::disk('s3')->assertExists($media->path);

        $this->assertDatabaseCount('post_targets', 2);

        $adaptation = new ContentAdaptationService();
        $tgTarget = $post->targets()->where('channel_id', $tg->id)->firstOrFail();
        $vkTarget = $post->targets()->where('channel_id', $vk->id)->firstOrFail();

        $this->assertSame($adaptation->makeIdempotencyKey($post->id, $tg->id), $tgTarget->idempotency_key);
        $this->assertSame($adaptation->makeIdempotencyKey($post->id, $vk->id), $vkTarget->idempotency_key);
        $this->assertStringContainsString('<b>Утренний анонс</b>', $tgTarget->adapted_body);
        $this->assertStringContainsString('<b>Екатеринбурга</b>', $tgTarget->adapted_body);
        $this->assertStringStartsWith('Утренний анонс', $vkTarget->adapted_body);
        $this->assertStringNotContainsString('<b>', $vkTarget->adapted_body);

        $this->get(route('posts.show', $post))->assertOk()->assertSee('Утренний анонс');
        $this->get(route('posts.edit', $post))->assertOk();
    }
}
