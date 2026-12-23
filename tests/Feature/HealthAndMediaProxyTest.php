<?php

namespace Tests\Feature;

use App\Models\Channel;
use App\Models\Post;
use App\Models\PostMedia;
use App\Models\PostTarget;
use App\Models\User;
use App\Services\MediaStorageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class HealthAndMediaProxyTest extends TestCase
{
    use RefreshDatabase;

    public function test_health_endpoint_returns_html_and_json_report(): void
    {
        Redis::shouldReceive('ping')->andReturn(true);
        Storage::fake('s3');

        $htmlResponse = $this->get('/health');
        $htmlResponse->assertOk()
            ->assertSee('Диагностика системы')
            ->assertSee('PostgreSQL')
            ->assertSee('MinIO S3');

        $jsonResponse = $this->getJson('/health');
        $jsonResponse->assertOk()
            ->assertJsonStructure([
                'status',
                'timestamp',
                'app' => ['php_version', 'laravel_version', 'memory_usage_mb'],
                'checks' => ['postgres', 'redis', 'minio', 'queues', 'telegram_proxy'],
            ])
            ->assertJsonPath('status', 'ok');

        $apiResponse = $this->getJson('/api/health');
        $apiResponse->assertOk()
            ->assertJsonPath('status', 'ok');
    }

    public function test_media_storage_returns_relative_media_url_and_rss_makes_it_absolute(): void
    {
        config(['filesystems.disks.s3.url' => '/media']);

        $mediaService = app(MediaStorageService::class);
        $this->assertSame('/media/posts/2026/12/test.png', $mediaService->url('posts/2026/12/test.png', 's3'));

        config(['filesystems.disks.s3.url' => '']);
        $this->assertSame('/media/posts/2026/12/test.png', $mediaService->url('posts/2026/12/test.png', 's3'));

        $user = User::create([
            'name' => 'Артём',
            'email' => 'artem-rss+'.uniqid().'@example.com',
            'timezone' => 'Asia/Yekaterinburg',
            'password' => Hash::make('password123'),
        ]);

        $rss = Channel::create([
            'user_id' => $user->id,
            'platform' => 'rss',
            'name' => 'Основной блог',
            'external_id' => 'proxy-blog',
            'is_active' => true,
        ]);

        $post = Post::create([
            'user_id' => $user->id,
            'title' => 'Пост с прокси-картинкой',
            'body' => 'Текст',
            'status' => 'published',
        ]);

        PostMedia::create([
            'post_id' => $post->id,
            'disk' => 's3',
            'path' => 'posts/2026/12/test.png',
            'original_name' => 'test.png',
            'mime_type' => 'image/png',
            'size' => 1024,
            'sort_order' => 0,
        ]);

        PostTarget::create([
            'post_id' => $post->id,
            'channel_id' => $rss->id,
            'status' => 'published',
            'external_post_id' => "rss-{$rss->id}-{$post->id}",
            'published_at' => now('UTC'),
            'idempotency_key' => 'proxy-rss-k1',
        ]);

        $response = $this->get('/rss/proxy-blog');
        $response->assertOk();

        $xml = simplexml_load_string((string) $response->getContent());
        $this->assertNotFalse($xml);

        $enclosureUrl = (string) $xml->channel->item[0]->enclosure['url'];
        $this->assertStringStartsWith('http', $enclosureUrl);
        $this->assertStringEndsWith('/media/posts/2026/12/test.png', $enclosureUrl);
    }

    public function test_health_does_not_leak_telegram_proxy_address(): void
    {
        Redis::shouldReceive('ping')->andReturn(true);
        Storage::fake('s3');
        config(['services.telegram.proxy' => 'http://secret-proxy-host:10809']);

        $response = $this->getJson('/api/health');
        $response->assertOk()
            ->assertJsonPath('checks.telegram_proxy.mode', 'configured')
            ->assertDontSee('secret-proxy-host');
    }
}
