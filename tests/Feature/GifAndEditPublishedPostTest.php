<?php

namespace Tests\Feature;

use App\Integrations\Publishers\RssPublisher;
use App\Integrations\Publishers\TelegramPublisher;
use App\Integrations\Publishers\VkPublisher;
use App\Integrations\Publishers\WordPressPublisher;
use App\Jobs\UpdatePublishedTargetJob;
use App\Models\Channel;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class GifAndEditPublishedPostTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('s3');
    }

    public function test_telegram_sends_single_gif_via_send_animation(): void
    {
        config([
            'services.telegram.api_base_url' => 'https://api.telegram.org',
            'services.telegram.proxy' => null,
        ]);

        Http::fake([
            'https://api.telegram.org/*' => Http::response([
                'ok' => true,
                'result' => ['message_id' => 101],
            ], 200),
        ]);

        $target = $this->createTelegramTarget(title: 'Гифка', body: 'Описание GIF');
        Storage::disk('s3')->put('posts/cat.gif', 'GIF89a-fake-bytes');
        $target->post->media()->create([
            'disk' => 's3',
            'path' => 'posts/cat.gif',
            'original_name' => 'cat.gif',
            'mime_type' => 'image/gif',
            'size' => 17,
            'sort_order' => 0,
        ]);

        $result = app(TelegramPublisher::class)->publish($target);

        $this->assertTrue($result->success);
        $this->assertSame('101', $result->externalPostId);
        $this->assertSame('https://t.me/testchannel/101', $result->externalUrl);

        Http::assertSent(function (Request $request): bool {
            return str_ends_with($request->url(), '/sendAnimation')
                && $request->isMultipart()
                && str_contains($request->body(), 'name="animation"')
                && str_contains($request->body(), 'cat.gif');
        });
    }

    public function test_telegram_sends_photo_with_caption_and_separate_gif(): void
    {
        config([
            'services.telegram.api_base_url' => 'https://api.telegram.org',
            'services.telegram.proxy' => null,
        ]);

        $calls = [];
        Http::fake(function (Request $request) use (&$calls) {
            $calls[] = [
                'url' => $request->url(),
                'body' => $request->body(),
            ];

            if (str_ends_with($request->url(), '/sendPhoto')) {
                return Http::response(['ok' => true, 'result' => ['message_id' => 201]], 200);
            }

            return Http::response(['ok' => true, 'result' => ['message_id' => 202]], 200);
        });

        $target = $this->createTelegramTarget(title: 'Микс', body: 'Фото и гифка');
        Storage::disk('s3')->put('posts/pic.jpg', 'jpg-bytes');
        Storage::disk('s3')->put('posts/anim.gif', 'GIF89a-bytes');

        $target->post->media()->create([
            'disk' => 's3',
            'path' => 'posts/pic.jpg',
            'original_name' => 'pic.jpg',
            'mime_type' => 'image/jpeg',
            'size' => 9,
            'sort_order' => 0,
        ]);
        $target->post->media()->create([
            'disk' => 's3',
            'path' => 'posts/anim.gif',
            'original_name' => 'anim.gif',
            'mime_type' => 'image/gif',
            'size' => 12,
            'sort_order' => 1,
        ]);

        $result = app(TelegramPublisher::class)->publish($target);

        $this->assertTrue($result->success);
        $this->assertSame('201', $result->externalPostId);
        $this->assertCount(2, $calls);
        $this->assertStringEndsWith('/sendPhoto', $calls[0]['url']);
        $this->assertStringContainsString('name="caption"', $calls[0]['body']);
        $this->assertStringEndsWith('/sendAnimation', $calls[1]['url']);
        $this->assertStringContainsString('name="animation"', $calls[1]['body']);
        $this->assertStringNotContainsString('name="caption"', $calls[1]['body']);
    }

    public function test_vk_wall_uploads_gif_as_doc_attachment(): void
    {
        Http::fake([
            'https://api.vk.com/method/docs.getWallUploadServer' => Http::response([
                'response' => ['upload_url' => 'https://pu.vk.com/doc-upload'],
            ], 200),
            'https://pu.vk.com/doc-upload' => Http::response([
                'file' => 'uploaded-doc-token',
            ], 200),
            'https://api.vk.com/method/docs.save' => Http::response([
                'response' => [
                    'type' => 'doc',
                    'doc' => ['owner_id' => -244256809, 'id' => 777],
                ],
            ], 200),
            'https://api.vk.com/method/wall.post' => Http::response([
                'response' => ['post_id' => 55],
            ], 200),
        ]);

        $user = User::factory()->create();
        $channel = Channel::query()->create([
            'user_id' => $user->id,
            'platform' => 'vk',
            'name' => 'VK Тест',
            'external_id' => 'club244256809',
            'credentials' => ['access_token' => 'vk-test-token'],
            'settings' => ['vk_mode' => 'wall'],
            'is_active' => true,
        ]);
        $post = Post::query()->create([
            'user_id' => $user->id,
            'title' => 'Пост с GIF',
            'body' => 'Смотрите анимацию',
            'status' => 'publishing',
        ]);
        Storage::disk('s3')->put('posts/funny.gif', 'GIF89a-vk-bytes');
        $post->media()->create([
            'disk' => 's3',
            'path' => 'posts/funny.gif',
            'original_name' => 'funny.gif',
            'mime_type' => 'image/gif',
            'size' => 15,
            'sort_order' => 0,
        ]);
        $target = PostTarget::query()->create([
            'post_id' => $post->id,
            'channel_id' => $channel->id,
            'status' => 'queued',
            'idempotency_key' => hash('sha256', 'vk-gif-wall'),
        ]);

        $result = app(VkPublisher::class)->publish($target);

        $this->assertTrue($result->success);
        $this->assertSame('55', $result->externalPostId);
        $this->assertSame('https://vk.com/wall-244256809_55', $result->externalUrl);

        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.vk.com/method/docs.getWallUploadServer');
        Http::assertSent(fn (Request $r) => $r->url() === 'https://pu.vk.com/doc-upload' && str_contains($r->body(), 'name="file"'));
        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.vk.com/method/docs.save');
        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.vk.com/method/wall.post' && ($r['attachments'] ?? '') === 'doc-244256809_777');
    }

    public function test_telegram_update_uses_edit_message_text_without_media(): void
    {
        config([
            'services.telegram.api_base_url' => 'https://api.telegram.org',
            'services.telegram.proxy' => null,
        ]);

        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 12]], 200),
        ]);

        $target = $this->createTelegramTarget(title: 'Новый заголовок', body: 'Обновлённый текст', externalPostId: '12');

        $result = app(TelegramPublisher::class)->update($target);

        $this->assertTrue($result->success);
        Http::assertSent(function (Request $request): bool {
            return str_ends_with($request->url(), '/editMessageText')
                && (int) ($request['message_id'] ?? 0) === 12
                && str_contains((string) ($request['text'] ?? ''), '<b>Новый заголовок</b>');
        });
    }

    public function test_telegram_update_uses_edit_message_caption_with_media(): void
    {
        config([
            'services.telegram.api_base_url' => 'https://api.telegram.org',
            'services.telegram.proxy' => null,
        ]);

        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 19]], 200),
        ]);

        $target = $this->createTelegramTarget(title: 'Фото', body: 'Новая подпись', externalPostId: '19');
        $target->post->media()->create([
            'disk' => 's3',
            'path' => 'posts/photo.jpg',
            'original_name' => 'photo.jpg',
            'mime_type' => 'image/jpeg',
            'size' => 100,
            'sort_order' => 0,
        ]);

        $result = app(TelegramPublisher::class)->update($target);

        $this->assertTrue($result->success);
        Http::assertSent(function (Request $request): bool {
            return str_ends_with($request->url(), '/editMessageCaption')
                && (int) ($request['message_id'] ?? 0) === 19
                && str_contains((string) ($request['caption'] ?? ''), 'Новая подпись');
        });
    }

    public function test_telegram_update_treats_not_modified_as_success(): void
    {
        config([
            'services.telegram.api_base_url' => 'https://api.telegram.org',
            'services.telegram.proxy' => null,
        ]);

        Http::fake([
            'https://api.telegram.org/*' => Http::response([
                'ok' => false,
                'description' => 'Bad Request: message is not modified',
            ], 400),
        ]);

        $target = $this->createTelegramTarget(title: null, body: 'Тот же текст', externalPostId: '33');

        $result = app(TelegramPublisher::class)->update($target);

        $this->assertTrue($result->success);
        $this->assertSame('33', $result->externalPostId);
    }

    public function test_telegram_update_masks_bot_token_in_error(): void
    {
        config([
            'services.telegram.api_base_url' => 'https://api.telegram.org',
            'services.telegram.proxy' => null,
        ]);

        Http::fake([
            'https://api.telegram.org/*' => function () {
                throw new \RuntimeException('cURL error for https://api.telegram.org/bot123456:SECRET_TOKEN_ABC/editMessageText');
            },
        ]);

        $target = $this->createTelegramTarget(title: null, body: 'Текст', externalPostId: '44');

        $result = app(TelegramPublisher::class)->update($target);

        $this->assertFalse($result->success);
        $this->assertStringNotContainsString('SECRET_TOKEN_ABC', (string) $result->errorMessage);
        $this->assertStringContainsString('bot***', (string) $result->errorMessage);
    }

    public function test_wordpress_and_rss_update_work(): void
    {
        Http::fake([
            'https://blog.example.com/wp-json/wp/v2/posts/88' => Http::response([
                'id' => 88,
                'link' => 'https://blog.example.com/updated-post',
            ], 200),
        ]);

        $user = User::factory()->create();
        $wpChannel = Channel::query()->create([
            'user_id' => $user->id,
            'platform' => 'wordpress',
            'name' => 'WP Blog',
            'external_id' => 'wp-blog',
            'credentials' => [
                'site_url' => 'https://blog.example.com',
                'username' => 'admin',
                'app_password' => 'secret-pass',
            ],
            'is_active' => true,
        ]);
        $rssChannel = Channel::query()->create([
            'user_id' => $user->id,
            'platform' => 'rss',
            'name' => 'RSS Blog',
            'external_id' => 'main-blog',
            'is_active' => true,
        ]);
        $post = Post::query()->create([
            'user_id' => $user->id,
            'title' => 'Обновлённый заголовок',
            'body' => 'Обновлённый контент',
            'status' => 'published',
        ]);
        $wpTarget = PostTarget::query()->create([
            'post_id' => $post->id,
            'channel_id' => $wpChannel->id,
            'status' => 'published',
            'external_post_id' => '88',
            'external_url' => 'https://blog.example.com/old-post',
            'idempotency_key' => hash('sha256', 'wp-upd'),
        ]);
        $rssTarget = PostTarget::query()->create([
            'post_id' => $post->id,
            'channel_id' => $rssChannel->id,
            'status' => 'published',
            'external_post_id' => "rss-{$rssChannel->id}-{$post->id}",
            'external_url' => "http://localhost/rss/main-blog#post-{$post->id}",
            'idempotency_key' => hash('sha256', 'rss-upd'),
        ]);

        $wpResult = app(WordPressPublisher::class)->update($wpTarget);
        $this->assertTrue($wpResult->success);
        $this->assertSame('https://blog.example.com/updated-post', $wpResult->externalUrl);
        Http::assertSent(fn (Request $r) => $r->url() === 'https://blog.example.com/wp-json/wp/v2/posts/88'
            && ($r['title'] ?? '') === 'Обновлённый заголовок'
            && ($r['content'] ?? '') === 'Обновлённый контент');

        $rssResult = app(RssPublisher::class)->update($rssTarget);
        $this->assertTrue($rssResult->success);
        $this->assertSame($rssTarget->external_post_id, $rssResult->externalPostId);
        $this->assertSame($rssTarget->external_url, $rssResult->externalUrl);
    }

    public function test_put_published_post_updates_text_and_dispatches_sync_job(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $channel = Channel::query()->create([
            'user_id' => $user->id,
            'platform' => 'telegram',
            'name' => 'TG канал',
            'external_id' => '@testchannel',
            'credentials' => ['bot_token' => '123456:FAKE_TEST_TOKEN'],
            'is_active' => true,
        ]);
        $post = Post::query()->create([
            'user_id' => $user->id,
            'title' => 'Старый заголовок',
            'body' => 'Старый текст',
            'status' => 'published',
            'published_at' => now('UTC'),
        ]);
        $target = PostTarget::query()->create([
            'post_id' => $post->id,
            'channel_id' => $channel->id,
            'status' => 'published',
            'adapted_body' => "<b>Старый заголовок</b>\n\nСтарый текст",
            'external_post_id' => '99',
            'external_url' => 'https://t.me/testchannel/99',
            'idempotency_key' => hash('sha256', 'edit-pub'),
            'published_at' => now('UTC'),
        ]);

        $response = $this->actingAs($user)->put(route('posts.update', $post), [
            'title' => 'Новый заголовок',
            'body' => 'Новый текст поста',
        ]);

        $response->assertRedirect(route('posts.show', $post));
        $response->assertSessionHas('status', 'Изменения сохранены. Обновление текста на опубликованных площадках отправлено в очередь.');

        $post->refresh();
        $target->refresh();

        $this->assertSame('published', $post->status);
        $this->assertSame('Новый заголовок', $post->title);
        $this->assertSame('Новый текст поста', $post->body);
        $this->assertSame('published', $target->status);
        $this->assertSame('99', $target->external_post_id);
        $this->assertSame("<b>Новый заголовок</b>\n\nНовый текст поста", $target->adapted_body);

        Queue::assertPushedOn('publishing', UpdatePublishedTargetJob::class, function (UpdatePublishedTargetJob $job) use ($target) {
            return $job->postTargetId === $target->id;
        });
    }

    private function createTelegramTarget(?string $title, string $body, ?string $externalPostId = null): PostTarget
    {
        $user = User::factory()->create();
        $channel = Channel::query()->create([
            'user_id' => $user->id,
            'platform' => 'telegram',
            'name' => 'TG Тест',
            'external_id' => '@testchannel',
            'credentials' => ['bot_token' => '123456:FAKE_TEST_TOKEN'],
            'is_active' => true,
        ]);
        $post = Post::query()->create([
            'user_id' => $user->id,
            'title' => $title,
            'body' => $body,
            'status' => $externalPostId ? 'published' : 'publishing',
        ]);

        return PostTarget::query()->create([
            'post_id' => $post->id,
            'channel_id' => $channel->id,
            'status' => $externalPostId ? 'published' : 'queued',
            'external_post_id' => $externalPostId,
            'external_url' => $externalPostId ? "https://t.me/testchannel/{$externalPostId}" : null,
            'idempotency_key' => hash('sha256', uniqid('tg-', true)),
        ]);
    }
}
