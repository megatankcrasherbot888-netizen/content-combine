<?php

namespace Tests\Feature;

use App\Integrations\PublisherFactory;
use App\Integrations\Publishers\RssPublisher;
use App\Integrations\Publishers\TelegramPublisher;
use App\Integrations\Publishers\WordPressPublisher;
use App\Models\Channel;
use App\Models\Post;
use App\Models\PostMedia;
use App\Models\PostTarget;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TelegramAndRssPublisherTest extends TestCase
{
    use RefreshDatabase;

    public function test_publisher_factory_resolves_telegram_rss_and_wordpress(): void
    {
        $factory = app(PublisherFactory::class);

        $this->assertInstanceOf(TelegramPublisher::class, $factory->for('telegram'));
        $this->assertInstanceOf(RssPublisher::class, $factory->for('rss'));
        $this->assertInstanceOf(WordPressPublisher::class, $factory->for('wordpress'));
    }

    public function test_telegram_publisher_sends_text_single_photo_album_and_handles_error(): void
    {
        Storage::fake('s3');
        Storage::disk('s3')->put('posts/2026/12/one.jpg', 'img-bytes-1');
        Storage::disk('s3')->put('posts/2026/12/two.jpg', 'img-bytes-2');

        $user = $this->createUser();
        $channel = Channel::create([
            'user_id' => $user->id,
            'platform' => 'telegram',
            'name' => 'ТГ Тест',
            'external_id' => '@gryaznulki12',
            'credentials' => ['bot_token' => 'test-bot-token'],
            'is_active' => true,
        ]);

        // 1. Текст без медиа
        Http::fake([
            'https://api.telegram.org/bot*/sendMessage' => Http::response([
                'ok' => true,
                'result' => ['message_id' => 101],
            ], 200),
        ]);

        $post1 = Post::create([
            'user_id' => $user->id,
            'body' => 'Привет, Telegram!',
            'status' => 'publishing',
        ]);
        $target1 = PostTarget::create([
            'post_id' => $post1->id,
            'channel_id' => $channel->id,
            'status' => 'queued',
            'adapted_body' => 'Привет, Telegram!',
            'idempotency_key' => 'k1',
        ]);

        $res1 = app(TelegramPublisher::class)->publish($target1);
        $this->assertTrue($res1->success);
        $this->assertSame('101', $res1->externalPostId);
        $this->assertSame('https://t.me/gryaznulki12/101', $res1->externalUrl);

        // 2. Одно фото через multipart
        Http::fake([
            'https://api.telegram.org/bot*/sendPhoto' => Http::response([
                'ok' => true,
                'result' => ['message_id' => 102],
            ], 200),
        ]);

        $post2 = Post::create([
            'user_id' => $user->id,
            'body' => 'Пост с фото',
            'status' => 'publishing',
        ]);
        PostMedia::create([
            'post_id' => $post2->id,
            'disk' => 's3',
            'path' => 'posts/2026/12/one.jpg',
            'original_name' => 'one.jpg',
            'mime_type' => 'image/jpeg',
            'size' => 11,
            'sort_order' => 0,
        ]);
        $target2 = PostTarget::create([
            'post_id' => $post2->id,
            'channel_id' => $channel->id,
            'status' => 'queued',
            'adapted_body' => 'Пост с фото',
            'idempotency_key' => 'k2',
        ]);

        $res2 = app(TelegramPublisher::class)->publish($target2);
        $this->assertTrue($res2->success);
        $this->assertSame('102', $res2->externalPostId);
        Http::assertSent(fn (Request $req) => str_contains($req->url(), '/sendPhoto') && $req->isMultipart());

        // 3. Альбом из 2 фото через sendMediaGroup
        Http::fake([
            'https://api.telegram.org/bot*/sendMediaGroup' => Http::response([
                'ok' => true,
                'result' => [['message_id' => 201], ['message_id' => 202]],
            ], 200),
        ]);

        $post3 = Post::create([
            'user_id' => $user->id,
            'body' => 'Альбом',
            'status' => 'publishing',
        ]);
        PostMedia::create([
            'post_id' => $post3->id,
            'disk' => 's3',
            'path' => 'posts/2026/12/one.jpg',
            'original_name' => 'one.jpg',
            'mime_type' => 'image/jpeg',
            'size' => 11,
            'sort_order' => 0,
        ]);
        PostMedia::create([
            'post_id' => $post3->id,
            'disk' => 's3',
            'path' => 'posts/2026/12/two.jpg',
            'original_name' => 'two.jpg',
            'mime_type' => 'image/jpeg',
            'size' => 11,
            'sort_order' => 1,
        ]);
        $target3 = PostTarget::create([
            'post_id' => $post3->id,
            'channel_id' => $channel->id,
            'status' => 'queued',
            'adapted_body' => 'Альбом',
            'idempotency_key' => 'k3',
        ]);

        $res3 = app(TelegramPublisher::class)->publish($target3);
        $this->assertTrue($res3->success);
        $this->assertSame('201', $res3->externalPostId);
        $this->assertSame('https://t.me/gryaznulki12/201', $res3->externalUrl);
    }

    public function test_telegram_publisher_handles_api_error(): void
    {
        $user = $this->createUser();
        $channel = Channel::create([
            'user_id' => $user->id,
            'platform' => 'telegram',
            'name' => 'ТГ Ошибка',
            'external_id' => '@gryaznulki12',
            'credentials' => ['bot_token' => 'test-bot-token'],
            'is_active' => true,
        ]);

        $post = Post::create([
            'user_id' => $user->id,
            'body' => 'Ошибка',
            'status' => 'publishing',
        ]);
        $target = PostTarget::create([
            'post_id' => $post->id,
            'channel_id' => $channel->id,
            'status' => 'queued',
            'adapted_body' => 'Ошибка',
            'idempotency_key' => 'k-err',
        ]);

        Http::fake([
            'https://api.telegram.org/bot*/sendMessage' => Http::response([
                'ok' => false,
                'description' => 'Bad Request: chat not found',
            ], 400),
        ]);

        $res = app(TelegramPublisher::class)->publish($target);
        $this->assertFalse($res->success);
        $this->assertStringContainsString('chat not found', (string) $res->errorMessage);
    }

    public function test_telegram_publisher_uses_proxy_custom_base_url_and_masks_bot_token_in_errors(): void
    {
        config([
            'services.telegram.proxy' => 'http://vpn-proxy:10809',
            'services.telegram.api_base_url' => 'https://tg-mirror.example.org',
        ]);

        $user = $this->createUser();
        $channel = Channel::create([
            'user_id' => $user->id,
            'platform' => 'telegram',
            'name' => 'ТГ Прокси',
            'external_id' => '@gryaznulki12',
            'credentials' => ['bot_token' => '123456:SECRET_BOT_TOKEN_XYZ'],
            'is_active' => true,
        ]);

        $post = Post::create([
            'user_id' => $user->id,
            'title' => 'Заголовок через прокси',
            'body' => 'Текст поста',
            'status' => 'publishing',
        ]);
        $target = PostTarget::create([
            'post_id' => $post->id,
            'channel_id' => $channel->id,
            'status' => 'queued',
            'idempotency_key' => 'k-proxy',
        ]);

        $capturedOptions = [];
        $capturedUrl = null;

        Http::fake(function (Request $request, array $options) use (&$capturedOptions, &$capturedUrl) {
            $capturedOptions = $options;
            $capturedUrl = $request->url();

            return Http::response([
                'ok' => true,
                'result' => ['message_id' => 909],
            ], 200);
        });

        $ok = app(TelegramPublisher::class)->publish($target);
        $this->assertTrue($ok->success);
        $this->assertSame('http://vpn-proxy:10809', $capturedOptions['proxy'] ?? null);
        $this->assertSame('v4', $capturedOptions['force_ip_resolve'] ?? null);
        $this->assertSame('https://tg-mirror.example.org/bot123456:SECRET_BOT_TOKEN_XYZ/sendMessage', $capturedUrl);
        Http::assertSent(fn (Request $req) => str_contains((string) $req['text'], '<b>Заголовок через прокси</b>'));

        // Проверка маскировки токена при исключении cURL / сети
        Http::clearResolvedInstances();
        Http::fake(function (): void {
            throw new ConnectionException('cURL error 28: Failed to connect to https://tg-mirror.example.org/bot123456:SECRET_BOT_TOKEN_XYZ/sendMessage');
        });

        $fail = app(TelegramPublisher::class)->publish($target);
        $this->assertFalse($fail->success);
        $this->assertStringContainsString('bot***', (string) $fail->errorMessage);
        $this->assertStringNotContainsString('SECRET_BOT_TOKEN_XYZ', (string) $fail->errorMessage);
    }

    public function test_wordpress_publisher_uploads_featured_media_and_handles_errors(): void
    {
        Storage::fake('s3');
        Storage::disk('s3')->put('posts/2026/12/cover.png', 'png-bytes');

        $user = $this->createUser();
        $channel = Channel::create([
            'user_id' => $user->id,
            'platform' => 'wordpress',
            'name' => 'Блог WP',
            'external_id' => 'wp-blog',
            'credentials' => [
                'site_url' => 'https://blog.example.com',
                'username' => 'editor',
                'app_password' => 'app-pass',
            ],
            'is_active' => true,
        ]);

        $post = Post::create([
            'user_id' => $user->id,
            'title' => 'Заголовок WP',
            'body' => '<p>Контент статьи</p>',
            'status' => 'publishing',
        ]);
        PostMedia::create([
            'post_id' => $post->id,
            'disk' => 's3',
            'path' => 'posts/2026/12/cover.png',
            'original_name' => 'cover.png',
            'mime_type' => 'image/png',
            'size' => 9,
            'sort_order' => 0,
        ]);
        $target = PostTarget::create([
            'post_id' => $post->id,
            'channel_id' => $channel->id,
            'status' => 'queued',
            'adapted_body' => '<p>Контент статьи</p>',
            'idempotency_key' => 'wp-k1',
        ]);

        Http::fake([
            'https://blog.example.com/wp-json/wp/v2/media' => Http::response(['id' => 55], 201),
            'https://blog.example.com/wp-json/wp/v2/posts' => Http::response([
                'id' => 777,
                'link' => 'https://blog.example.com/2026/12/post-777/',
            ], 201),
        ]);

        $ok = app(WordPressPublisher::class)->publish($target);
        $this->assertTrue($ok->success);
        $this->assertSame('777', $ok->externalPostId);
        $this->assertSame('https://blog.example.com/2026/12/post-777/', $ok->externalUrl);
    }

    public function test_wordpress_publisher_handles_api_error(): void
    {
        Storage::fake('s3');
        Storage::disk('s3')->put('posts/2026/12/cover.png', 'png-bytes');

        $user = $this->createUser();
        $channel = Channel::create([
            'user_id' => $user->id,
            'platform' => 'wordpress',
            'name' => 'Блог WP',
            'external_id' => 'wp-blog',
            'credentials' => [
                'site_url' => 'https://blog.example.com',
                'username' => 'editor',
                'app_password' => 'app-pass',
            ],
            'is_active' => true,
        ]);

        $post = Post::create([
            'user_id' => $user->id,
            'title' => 'Заголовок WP',
            'body' => '<p>Контент статьи</p>',
            'status' => 'publishing',
        ]);
        PostMedia::create([
            'post_id' => $post->id,
            'disk' => 's3',
            'path' => 'posts/2026/12/cover.png',
            'original_name' => 'cover.png',
            'mime_type' => 'image/png',
            'size' => 9,
            'sort_order' => 0,
        ]);
        $target = PostTarget::create([
            'post_id' => $post->id,
            'channel_id' => $channel->id,
            'status' => 'queued',
            'adapted_body' => '<p>Контент статьи</p>',
            'idempotency_key' => 'wp-k-err',
        ]);

        Http::fake([
            'https://blog.example.com/wp-json/wp/v2/media' => Http::response(['message' => 'Unauthorized'], 401),
        ]);

        $fail = app(WordPressPublisher::class)->publish($target);
        $this->assertFalse($fail->success);
        $this->assertStringContainsString('Unauthorized', (string) $fail->errorMessage);
    }

    public function test_rss_publisher_and_public_feed_endpoint_return_valid_rss_xml(): void
    {
        $user = $this->createUser();
        $channel = Channel::create([
            'user_id' => $user->id,
            'platform' => 'rss',
            'name' => 'Основной блог',
            'external_id' => 'main-blog',
            'is_active' => true,
        ]);

        $post = Post::create([
            'user_id' => $user->id,
            'title' => 'Новость & Анонс',
            'body' => '<p>Текст для RSS</p>',
            'status' => 'published',
        ]);
        PostMedia::create([
            'post_id' => $post->id,
            'disk' => 's3',
            'path' => 'posts/2026/12/pic.jpg',
            'original_name' => 'pic.jpg',
            'mime_type' => 'image/jpeg',
            'size' => 2048,
            'sort_order' => 0,
        ]);

        $target = PostTarget::create([
            'post_id' => $post->id,
            'channel_id' => $channel->id,
            'status' => 'queued',
            'adapted_body' => '<p>Текст для RSS</p>',
            'idempotency_key' => 'rss-k1',
        ]);

        $result = app(RssPublisher::class)->publish($target);
        $this->assertTrue($result->success);

        $target->update([
            'status' => 'published',
            'external_post_id' => $result->externalPostId,
            'external_url' => $result->externalUrl,
            'published_at' => now('UTC'),
        ]);

        $response = $this->get('/rss/main-blog');
        $response->assertOk();
        $this->assertStringContainsString('application/rss+xml', (string) $response->headers->get('Content-Type'));

        $xml = simplexml_load_string((string) $response->getContent());
        $this->assertNotFalse($xml);
        $this->assertSame('2.0', (string) $xml['version']);
        $this->assertSame('Новость & Анонс', (string) $xml->channel->item[0]->title);
        $this->assertNotEmpty((string) $xml->channel->item[0]->pubDate);
        $this->assertSame('image/jpeg', (string) $xml->channel->item[0]->enclosure['type']);
    }

    private function createUser(): User
    {
        return User::create([
            'name' => 'Софья',
            'email' => 'sofya+'.uniqid().'@example.com',
            'timezone' => 'Asia/Yekaterinburg',
            'password' => Hash::make('password123'),
        ]);
    }
}
