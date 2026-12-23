<?php

namespace Tests\Feature;

use App\Integrations\PublisherFactory;
use App\Integrations\Publishers\VkPublisher;
use App\Models\Channel;
use App\Models\Post;
use App\Models\PostMedia;
use App\Models\PostTarget;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class VkPublisherTest extends TestCase
{
    use RefreshDatabase;

    public function test_vk_publisher_posts_to_wall_with_uploaded_photo(): void
    {
        Storage::fake('s3');
        Storage::disk('s3')->put('posts/2026/12/vk.jpg', 'vk-image-bytes');

        $user = $this->createUser();
        $channel = Channel::create([
            'user_id' => $user->id,
            'platform' => 'vk',
            'name' => 'Сообщество ВК',
            'external_id' => 'club244256809',
            'credentials' => ['access_token' => 'vk-user-token'],
            'settings' => ['vk_mode' => 'wall'],
            'is_active' => true,
        ]);

        $post = Post::create([
            'user_id' => $user->id,
            'body' => 'Пост на стену ВК',
            'status' => 'publishing',
        ]);
        PostMedia::create([
            'post_id' => $post->id,
            'disk' => 's3',
            'path' => 'posts/2026/12/vk.jpg',
            'original_name' => 'vk.jpg',
            'mime_type' => 'image/jpeg',
            'size' => 14,
            'sort_order' => 0,
        ]);
        $target = PostTarget::create([
            'post_id' => $post->id,
            'channel_id' => $channel->id,
            'status' => 'queued',
            'adapted_body' => 'Пост на стену ВК',
            'idempotency_key' => 'vk-wall-key',
        ]);

        Http::fake([
            'https://api.vk.com/method/photos.getWallUploadServer' => Http::response([
                'response' => ['upload_url' => 'https://pu.vk.com/upload-wall'],
            ], 200),
            'https://pu.vk.com/upload-wall' => Http::response([
                'server' => 123,
                'photo' => 'photo-payload',
                'hash' => 'hash123',
            ], 200),
            'https://api.vk.com/method/photos.saveWallPhoto' => Http::response([
                'response' => [['owner_id' => -244256809, 'id' => 9001]],
            ], 200),
            'https://api.vk.com/method/wall.post' => Http::response([
                'response' => ['post_id' => 4567],
            ], 200),
        ]);

        $publisher = app(PublisherFactory::class)->for('vk');
        $this->assertInstanceOf(VkPublisher::class, $publisher);

        $result = $publisher->publish($target);
        $this->assertTrue($result->success);
        $this->assertSame('4567', $result->externalPostId);
        $this->assertSame('https://vk.com/wall-244256809_4567', $result->externalUrl);

        Http::assertSent(function (Request $req): bool {
            if ($req->url() !== 'https://api.vk.com/method/wall.post') {
                return false;
            }

            return $req['owner_id'] === '-244256809'
                && (string) $req['from_group'] === '1'
                && $req['attachments'] === 'photo-244256809_9001';
        });
    }

    public function test_vk_publisher_sends_in_messages_mode_with_deterministic_random_id(): void
    {
        Storage::fake('s3');
        Storage::disk('s3')->put('posts/2026/12/msg.png', 'msg-img');

        $user = $this->createUser();
        $channel = Channel::create([
            'user_id' => $user->id,
            'platform' => 'vk',
            'name' => 'Бот ВК',
            'external_id' => 'public244256809',
            'credentials' => ['access_token' => 'vk-group-token'],
            'settings' => ['vk_mode' => 'messages', 'peer_id' => '2000000001'],
            'is_active' => true,
        ]);

        $post = Post::create([
            'user_id' => $user->id,
            'body' => 'Сообщение в беседу ВК',
            'status' => 'publishing',
        ]);
        PostMedia::create([
            'post_id' => $post->id,
            'disk' => 's3',
            'path' => 'posts/2026/12/msg.png',
            'original_name' => 'msg.png',
            'mime_type' => 'image/png',
            'size' => 7,
            'sort_order' => 0,
        ]);
        $target = PostTarget::create([
            'post_id' => $post->id,
            'channel_id' => $channel->id,
            'status' => 'queued',
            'adapted_body' => 'Сообщение в беседу ВК',
            'idempotency_key' => 'vk-msg-key-1',
        ]);

        Http::fake([
            'https://api.vk.com/method/photos.getMessagesUploadServer' => Http::response([
                'response' => ['upload_url' => 'https://pu.vk.com/upload-msg'],
            ], 200),
            'https://pu.vk.com/upload-msg' => Http::response([
                'server' => 456,
                'photo' => 'msg-photo',
                'hash' => 'msg-hash',
            ], 200),
            'https://api.vk.com/method/photos.saveMessagesPhoto' => Http::response([
                'response' => [['owner_id' => 100, 'id' => 77]],
            ], 200),
            'https://api.vk.com/method/messages.send' => Http::response([
                'response' => 88123,
            ], 200),
        ]);

        $result = app(VkPublisher::class)->publish($target);
        $this->assertTrue($result->success);
        $this->assertSame('88123', $result->externalPostId);

        $expectedRandomId = crc32('vk-msg-key-1') & 0x7FFFFFFF;
        Http::assertSent(function (Request $req) use ($expectedRandomId): bool {
            if ($req->url() !== 'https://api.vk.com/method/messages.send') {
                return false;
            }

            return (string) $req['peer_id'] === '2000000001'
                && (int) $req['random_id'] === $expectedRandomId
                && $req['attachment'] === 'photo100_77';
        });
    }

    public function test_vk_publisher_explains_error_code_27(): void
    {
        $user = $this->createUser();
        $channel = Channel::create([
            'user_id' => $user->id,
            'platform' => 'vk',
            'name' => 'Сообщество ВК',
            'external_id' => 'club244256809',
            'credentials' => ['access_token' => 'vk-group-token'],
            'settings' => ['vk_mode' => 'wall'],
            'is_active' => true,
        ]);

        $post = Post::create([
            'user_id' => $user->id,
            'body' => 'Пост с ошибкой 27',
            'status' => 'publishing',
        ]);
        $target = PostTarget::create([
            'post_id' => $post->id,
            'channel_id' => $channel->id,
            'status' => 'queued',
            'adapted_body' => 'Пост с ошибкой 27',
            'idempotency_key' => 'vk-err-27',
        ]);

        Http::fake([
            'https://api.vk.com/method/wall.post' => Http::response([
                'error' => [
                    'error_code' => 27,
                    'error_msg' => 'Group authorization failed: method is unavailable with group auth.',
                ],
            ], 200),
        ]);

        $result = app(VkPublisher::class)->publish($target);
        $this->assertFalse($result->success);
        $this->assertStringContainsString('#27', (string) $result->errorMessage);
        $this->assertStringContainsString('messages', (string) $result->errorMessage);
    }

    public function test_vk_publisher_falls_back_to_env_config_for_mode_peer_id_and_token(): void
    {
        config([
            'services.vk.access_token' => 'env-fallback-vk-token',
            'services.vk.mode' => 'messages',
            'services.vk.peer_id' => '645510221',
        ]);

        $user = $this->createUser();
        $channel = Channel::create([
            'user_id' => $user->id,
            'platform' => 'vk',
            'name' => 'Сообщество ВК',
            'external_id' => 'club244256809',
            'credentials' => null,
            'settings' => null,
            'is_active' => true,
        ]);

        $post = Post::create([
            'user_id' => $user->id,
            'body' => 'Сообщение с настройками из env',
            'status' => 'publishing',
        ]);
        $target = PostTarget::create([
            'post_id' => $post->id,
            'channel_id' => $channel->id,
            'status' => 'queued',
            'adapted_body' => 'Сообщение с настройками из env',
            'idempotency_key' => 'vk-env-fallback-key',
        ]);

        Http::fake([
            'https://api.vk.com/method/messages.send' => Http::response([
                'response' => 99456,
            ], 200),
        ]);

        $result = app(VkPublisher::class)->publish($target);
        $this->assertTrue($result->success);
        $this->assertSame('99456', $result->externalPostId);

        Http::assertSent(function (Request $req): bool {
            return $req->url() === 'https://api.vk.com/method/messages.send'
                && (string) $req['peer_id'] === '645510221'
                && $req['access_token'] === 'env-fallback-vk-token';
        });
    }

    public function test_vk_publisher_masks_token_in_connection_errors(): void
    {
        $fakeToken = 'vk1.a.TEST_SECRET_VALUE_12345';
        $user = $this->createUser();
        $channel = Channel::create([
            'user_id' => $user->id,
            'platform' => 'vk',
            'name' => 'Сообщество ВК',
            'external_id' => 'club244256809',
            'credentials' => ['access_token' => $fakeToken],
            'settings' => ['vk_mode' => 'messages', 'peer_id' => '645510221'],
            'is_active' => true,
        ]);

        $post = Post::create([
            'user_id' => $user->id,
            'body' => 'Проверка маскировки токена',
            'status' => 'publishing',
        ]);
        $target = PostTarget::create([
            'post_id' => $post->id,
            'channel_id' => $channel->id,
            'status' => 'queued',
            'adapted_body' => 'Проверка маскировки токена',
            'idempotency_key' => 'vk-mask-err-key',
        ]);

        Http::fake([
            'https://api.vk.com/method/messages.send' => function () use ($fakeToken) {
                throw new \RuntimeException("cURL error for https://api.vk.com/method/messages.send?access_token={$fakeToken}");
            },
        ]);

        $result = app(VkPublisher::class)->publish($target);
        $this->assertFalse($result->success);
        $this->assertStringNotContainsString($fakeToken, (string) $result->errorMessage);
        $this->assertStringContainsString('access_token=***', (string) $result->errorMessage);
    }

    private function createUser(): User
    {
        return User::create([
            'name' => 'Софья',
            'email' => 'sofya-vk+'.uniqid().'@example.com',
            'timezone' => 'Asia/Yekaterinburg',
            'password' => Hash::make('password123'),
        ]);
    }
}
