<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\Channel;
use App\Models\Post;
use App\Models\PostMetric;
use App\Models\PostTarget;
use App\Models\User;
use App\Services\GigaChatService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class GigaChatAssistantTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::forget('gigachat_access_token');
        config([
            'services.gigachat.auth_key' => 'fake-base64-auth-key',
            'services.gigachat.scope' => 'GIGACHAT_API_PERS',
            'services.gigachat.model' => 'GigaChat',
            'services.gigachat.verify_ssl' => false,
        ]);
    }

    public function test_oauth_token_is_cached_and_refreshed_on_401(): void
    {
        $oauthCalls = 0;
        $chatCalls = 0;

        Http::fake(function ($request) use (&$oauthCalls, &$chatCalls) {
            if (str_contains($request->url(), '/api/v2/oauth')) {
                $oauthCalls++;

                return Http::response(['access_token' => "tok-{$oauthCalls}"], 200);
            }

            $chatCalls++;
            if ($chatCalls === 1) {
                return Http::response(['message' => 'Expired token'], 401);
            }

            return Http::response([
                'choices' => [['message' => ['content' => 'Готовый ответ']]],
            ], 200);
        });

        $service = app(GigaChatService::class);
        $this->assertSame('tok-1', $service->getAccessToken());
        $this->assertSame('tok-1', $service->getAccessToken());
        $this->assertSame(1, $oauthCalls);

        $reply = $service->chat('sys', 'user');
        $this->assertSame('Готовый ответ', $reply);
        $this->assertSame(2, $oauthCalls);
        $this->assertSame(2, $chatCalls);
    }

    public function test_ai_assist_supports_all_four_actions(): void
    {
        $user = User::factory()->create();

        Http::fake([
            'https://ngw.devices.sberbank.ru:9443/api/v2/oauth' => Http::response(['access_token' => 'giga-tok'], 200),
            'https://gigachat.devices.sberbank.ru/api/v1/chat/completions' => Http::sequence()
                ->push(['choices' => [['message' => ['content' => "```json\n{\"title\":\"Релиз 2.0\",\"body\":\"Мы запустили **новое** обновление!\"}\n```"]]]], 200)
                ->push(['choices' => [['message' => ['content' => "Улучшенный **текст**\n\nС абзацами."]]]], 200)
                ->push(['choices' => [['message' => ['content' => 'Краткий сжатый текст.']]]], 200)
                ->push(['choices' => [['message' => ['content' => '#релиз #обновление #новости']]]], 200),
        ]);

        $gen = $this->actingAs($user)->postJson(route('ai.assist'), [
            'action' => 'generate',
            'prompt' => 'Анонс релиза 2.0',
            'tone' => 'friendly',
            'has_media' => true,
        ]);
        $gen->assertOk()->assertJson([
            'ok' => true,
            'title' => 'Релиз 2.0',
            'body' => 'Мы запустили **новое** обновление!',
        ]);

        $imp = $this->actingAs($user)->postJson(route('ai.assist'), [
            'action' => 'improve',
            'text' => 'сырой текст',
        ]);
        $imp->assertOk()->assertJson(['ok' => true, 'body' => "Улучшенный **текст**\n\nС абзацами."]);

        $cmp = $this->actingAs($user)->postJson(route('ai.assist'), [
            'action' => 'compress',
            'text' => str_repeat('текст ', 300),
        ]);
        $cmp->assertOk()->assertJson(['ok' => true, 'body' => 'Краткий сжатый текст.']);

        $tags = $this->actingAs($user)->postJson(route('ai.assist'), [
            'action' => 'hashtags',
            'text' => 'Мы обновили сервис',
        ]);
        $tags->assertOk()->assertJson(['ok' => true, 'hashtags' => '#релиз #обновление #новости']);
    }

    public function test_analytics_ai_insights_and_rest_api_endpoint(): void
    {
        $user = User::factory()->create();
        $channel = Channel::create([
            'user_id' => $user->id,
            'platform' => 'telegram',
            'name' => 'TG',
            'external_id' => '@test_ai',
            'is_active' => true,
        ]);
        $post = Post::create([
            'user_id' => $user->id,
            'title' => 'Топ пост',
            'body' => 'Контент поста',
            'status' => 'published',
            'published_at' => now('UTC'),
        ]);
        $target = PostTarget::create([
            'post_id' => $post->id,
            'channel_id' => $channel->id,
            'status' => 'published',
            'external_post_id' => '1',
            'idempotency_key' => hash('sha256', 'ai-insight-1'),
            'published_at' => now('UTC'),
        ]);
        PostMetric::create([
            'post_target_id' => $target->id,
            'views' => 120,
            'likes' => 10,
            'reposts' => 2,
            'comments' => 1,
            'subscribers_count' => 50,
            'collected_at' => now('UTC'),
        ]);

        Http::fake([
            'https://ngw.devices.sberbank.ru:9443/api/v2/oauth' => Http::response(['access_token' => 'giga-tok'], 200),
            'https://gigachat.devices.sberbank.ru/api/v1/chat/completions' => Http::response([
                'choices' => [['message' => ['content' => '1. **Telegram** лидирует — публикуйте чаще.']]],
            ], 200),
        ]);

        $insightsResp = $this->actingAs($user)->postJson(route('analytics.ai-insights'), ['days' => 30]);
        $insightsResp->assertOk()->assertJson(['ok' => true]);
        $this->assertStringContainsString('<strong>Telegram</strong>', (string) $insightsResp->json('insights_html'));

        // REST API без токена -> 401
        $this->postJson('/api/v1/ai/assist', ['action' => 'hashtags', 'text' => 'Привет'])
            ->assertUnauthorized();

        $plainToken = 'test-api-bearer-token-ai';
        ApiToken::create([
            'user_id' => $user->id,
            'name' => 'Test',
            'token_hash' => hash('sha256', $plainToken),
        ]);

        $this->withHeader('Authorization', "Bearer {$plainToken}")
            ->postJson('/api/v1/ai/assist', ['action' => 'hashtags', 'text' => 'Привет'])
            ->assertOk()
            ->assertJson(['ok' => true]);

        $this->getJson('/api/openapi.json')
            ->assertOk()
            ->assertJsonPath('paths./api/v1/ai/assist.post.tags.0', 'AI');
    }

    public function test_returns_503_when_gigachat_key_is_missing_and_health_does_not_leak_key(): void
    {
        Storage::fake('s3');
        Redis::shouldReceive('ping')->andReturn('PONG');
        config(['services.gigachat.auth_key' => '']);
        $user = User::factory()->create();

        $this->actingAs($user)->postJson(route('ai.assist'), [
            'action' => 'generate',
            'prompt' => 'Тест',
        ])->assertStatus(503)->assertJson(['ok' => false]);

        $this->getJson('/api/health')
            ->assertOk()
            ->assertJsonPath('checks.gigachat.mode', 'not_configured');

        config(['services.gigachat.auth_key' => 'SUPER_SECRET_GIGA_KEY_123']);
        $health = $this->getJson('/api/health')->assertOk();
        $health->assertJsonPath('checks.gigachat.mode', 'configured');
        $this->assertStringNotContainsString('SUPER_SECRET_GIGA_KEY_123', (string) $health->getContent());
    }

    public function test_parse_generated_post_handles_title_body_labels_and_multiline_paragraphs(): void
    {
        $service = app(GigaChatService::class);

        $raw = "TITLE: Новый запуск платформы 🚀\nBODY:\nПервый абзац с **жирным** текстом.\n\nВторой абзац с *курсивом* и деталями! ✨";
        $parsed = $service->parseGeneratedPost($raw, 'Исходный промпт');

        $this->assertSame('Новый запуск платформы 🚀', $parsed['title']);
        $this->assertSame("Первый абзац с **жирным** текстом.\n\nВторой абзац с *курсивом* и деталями! ✨", $parsed['body']);

        $ruRaw = "Заголовок: Пост по-русски\nТекст:\nСтрока 1\nСтрока 2";
        $ruParsed = $service->parseGeneratedPost($ruRaw, 'Исходный промпт');

        $this->assertSame('Пост по-русски', $ruParsed['title']);
        $this->assertSame("Строка 1\nСтрока 2", $ruParsed['body']);
    }

    public function test_parse_generated_post_recovers_from_broken_json_with_unescaped_newlines(): void
    {
        $service = app(GigaChatService::class);

        $brokenJson = <<<'TEXT'
{"title": "Чай против кофе ☕", "body": "Первый абзац про **бодрость**.

Второй абзац про *спокойствие* и \"вкус\".
Третья строка."}
TEXT;

        $parsed = $service->parseGeneratedPost($brokenJson, 'напиши пост про чай против кофе');

        $this->assertSame('Чай против кофе ☕', $parsed['title']);
        $this->assertStringNotContainsString('{"title":', $parsed['body']);
        $this->assertStringNotContainsString('напиши пост про чай', $parsed['title']);
        $this->assertStringContainsString("Первый абзац про **бодрость**.\n\nВторой абзац про *спокойствие* и \"вкус\".\nТретья строка.", $parsed['body']);

        // Крайний fallback на одиночную строку — не затирает заголовок промптом
        $plainSingle = $service->parseGeneratedPost('Просто одна длинная строка без заголовка и меток.', 'мой промпт');
        $this->assertSame('', $plainSingle['title']);
        $this->assertSame('Просто одна длинная строка без заголовка и меток.', $plainSingle['body']);
    }
}
