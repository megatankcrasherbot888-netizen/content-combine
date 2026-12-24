<?php

namespace Tests\Feature;

use App\Http\Controllers\RssFeedController;
use App\Integrations\Publishers\WordPressPublisher;
use App\Integrations\Services\ContentAdaptationService;
use App\Models\Channel;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\User;
use App\Services\TextFormattingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TextFormattingTest extends TestCase
{
    use RefreshDatabase;

    public function test_to_telegram_html_converts_markdown_escapes_xss_and_keeps_lists(): void
    {
        $fmt = new TextFormattingService();

        $input = "**Жирный** и *курсив*, ~~старое~~ и `code *not italic*`.\n* пункт списка\n<script>alert(1)</script>";
        $html = $fmt->toTelegramHtml($input);

        $this->assertStringContainsString('<b>Жирный</b>', $html);
        $this->assertStringContainsString('<i>курсив</i>', $html);
        $this->assertStringContainsString('<s>старое</s>', $html);
        $this->assertStringContainsString('<code>code *not italic*</code>', $html);
        $this->assertStringContainsString("\n* пункт списка\n", $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    }

    public function test_truncate_markdown_strips_unclosed_markers(): void
    {
        $fmt = new TextFormattingService();

        $md = 'Начало текста **очень длинный жирный фрагмент который обрежется';
        $truncated = $fmt->truncateMarkdown($md, 25);
        $html = $fmt->toTelegramHtml($truncated);

        $this->assertLessThanOrEqual(25, mb_strlen($truncated, 'UTF-8'));
        $this->assertStringEndsWith('…', $truncated);
        $this->assertSame(substr_count($html, '<b>'), substr_count($html, '</b>'));

        $codeTruncated = $fmt->truncateMarkdown('Пример `незакрытый_код_который_очень_длинный', 20);
        $codeHtml = $fmt->toTelegramHtml($codeTruncated);
        $this->assertSame(substr_count($codeHtml, '<code>'), substr_count($codeHtml, '</code>'));
    }

    public function test_to_plain_text_cleans_markdown_for_vk(): void
    {
        $fmt = new TextFormattingService();

        $plain = $fmt->toPlainText("**Новость** *дня* ~~вчера~~ `API`\n* первый пункт");

        $this->assertSame("Новость дня вчера API\n* первый пункт", $plain);
        $this->assertStringNotContainsString('**', $plain);
        $this->assertStringNotContainsString('~~', $plain);
        $this->assertStringNotContainsString('`', $plain);
    }

    public function test_to_html_formats_for_rss_and_wordpress(): void
    {
        $fmt = new TextFormattingService();

        $html = $fmt->toHtml("**Привет**, *мир*!\n~~Нет~~ `ok`");

        $this->assertStringContainsString('<strong>Привет</strong>', $html);
        $this->assertStringContainsString('<em>мир</em>', $html);
        $this->assertStringContainsString('<del>Нет</del>', $html);
        $this->assertStringContainsString('<code>ok</code>', $html);
        $this->assertStringContainsString('<br>', $html);
    }

    public function test_content_adaptation_service_formats_for_all_platforms(): void
    {
        $adaptation = app(ContentAdaptationService::class);
        $body = '**Важно**: проверьте *обновление* и `v2`';

        $tg = $adaptation->adaptForPlatform($body, 'telegram', false, true, 'Релиз');
        $this->assertStringStartsWith("<b>Релиз</b>\n\n", $tg);
        $this->assertStringContainsString('<b>Важно</b>', $tg);
        $this->assertStringContainsString('<i>обновление</i>', $tg);
        $this->assertStringContainsString('<code>v2</code>', $tg);

        $vk = $adaptation->adaptForPlatform($body, 'vk', false, true, 'Релиз');
        $this->assertSame("Релиз\n\nВажно: проверьте обновление и v2", $vk);

        $user = User::factory()->create();
        $rssChannel = Channel::create([
            'user_id' => $user->id,
            'platform' => 'rss',
            'name' => 'RSS',
            'external_id' => 'fmt-blog',
            'is_active' => true,
        ]);
        $post = Post::create([
            'user_id' => $user->id,
            'title' => 'Формат RSS',
            'body' => $body,
            'status' => 'published',
            'published_at' => now('UTC'),
        ]);
        PostTarget::create([
            'post_id' => $post->id,
            'channel_id' => $rssChannel->id,
            'status' => 'published',
            'adapted_body' => $body,
            'external_post_id' => 'rss-fmt-1',
            'idempotency_key' => hash('sha256', 'rss-fmt-1'),
            'published_at' => now('UTC'),
        ]);

        $rssResponse = $this->get('/rss/fmt-blog');
        $rssResponse->assertOk();
        $rssResponse->assertSee('<strong>Важно</strong>', false);
        $rssResponse->assertSee('<em>обновление</em>', false);

        Http::fake([
            'https://wp.example.com/wp-json/wp/v2/posts' => Http::response(['id' => 12, 'link' => 'https://wp.example.com/12'], 201),
        ]);
        $wpChannel = Channel::create([
            'user_id' => $user->id,
            'platform' => 'wordpress',
            'name' => 'WP',
            'external_id' => 'wp-fmt',
            'credentials' => ['site_url' => 'https://wp.example.com', 'username' => 'u', 'app_password' => 'p'],
            'is_active' => true,
        ]);
        $wpTarget = PostTarget::create([
            'post_id' => $post->id,
            'channel_id' => $wpChannel->id,
            'status' => 'queued',
            'adapted_body' => $body,
            'idempotency_key' => hash('sha256', 'wp-fmt-1'),
        ]);
        app(WordPressPublisher::class)->publish($wpTarget);
        Http::assertSent(fn (Request $r) => str_contains((string) ($r['content'] ?? ''), '<strong>Важно</strong>'));
    }
}
