<?php

namespace Tests\Unit;

use App\Integrations\Services\ContentAdaptationService;
use Tests\TestCase;

class ContentAdaptationServiceTest extends TestCase
{
    public function test_telegram_uses_different_limits_for_text_and_media_caption(): void
    {
        $service = new ContentAdaptationService();

        $this->assertSame(4096, $service->maxLengthFor('telegram', false));
        $this->assertSame(1024, $service->maxLengthFor('telegram', true));

        $text1340 = str_repeat('а', 1340);

        $withoutMediaWarnings = $service->validate($text1340, 'telegram', 0);
        $this->assertSame([], $withoutMediaWarnings);

        $withMediaWarnings = $service->validate($text1340, 'telegram', 1, ['image/jpeg']);
        $this->assertCount(1, $withMediaWarnings);
        $this->assertStringContainsString('1024', $withMediaWarnings[0]);
        $this->assertStringContainsString('1340', $withMediaWarnings[0]);

        $adapted = $service->adaptForPlatform($text1340, 'telegram', true);
        $this->assertSame(1024, mb_strlen($adapted, 'UTF-8'));
        $this->assertStringEndsWith('…', $adapted);
    }

    public function test_vk_validates_text_limit_media_count_and_allowed_mimes(): void
    {
        $service = new ContentAdaptationService();

        $this->assertSame(15000, $service->maxLengthFor('vk', false));
        $this->assertSame(15000, $service->maxLengthFor('vk', true));

        $htmlBody = '<p>Привет, <b>мир</b>!</p><script>alert(1)</script><br>Текст';
        $adapted = $service->adaptForPlatform($htmlBody, 'vk', false);
        $this->assertStringNotContainsString('<p>', $adapted);
        $this->assertStringNotContainsString('<b>', $adapted);
        $this->assertStringContainsString('Привет, мир!', $adapted);

        $warnings = $service->validate('Ок', 'vk', 11, ['image/webp']);
        $this->assertCount(2, $warnings);
        $this->assertStringContainsString('максимум 10', $warnings[0]);
        $this->assertStringContainsString('image/webp', $warnings[1]);
    }

    public function test_rss_supports_long_text_and_generates_deterministic_idempotency_key(): void
    {
        $service = new ContentAdaptationService();

        $this->assertSame(50000, $service->maxLengthFor('rss', false));

        $longText = str_repeat('b', 20000);
        $this->assertSame([], $service->validate($longText, 'rss', 5, ['image/png']));

        $key1 = $service->makeIdempotencyKey(42, 7);
        $key2 = $service->makeIdempotencyKey(42, 7);
        $key3 = $service->makeIdempotencyKey(42, 8);

        $this->assertSame($key1, $key2);
        $this->assertNotSame($key1, $key3);
        $this->assertSame(64, strlen($key1));
    }

    public function test_prepends_title_for_telegram_and_vk_without_breaking_tags_or_duplicating_in_rss(): void
    {
        $service = new ContentAdaptationService();

        $tgAdapted = $service->adaptForPlatform(
            'Основной текст поста',
            'telegram',
            false,
            true,
            'Заголовок <script> & Новости'
        );
        $this->assertStringStartsWith("<b>Заголовок &lt;script&gt; &amp; Новости</b>\n\nОсновной текст поста", $tgAdapted);

        $longBody = str_repeat('я', 1500);
        $tgTruncated = $service->adaptForPlatform($longBody, 'telegram', true, true, 'Важный заголовок');
        $this->assertLessThanOrEqual(1024, mb_strlen($tgTruncated, 'UTF-8'));
        $this->assertStringStartsWith("<b>Важный заголовок</b>\n\n", $tgTruncated);
        $this->assertStringEndsWith('…', $tgTruncated);

        $vkAdapted = $service->adaptForPlatform('Текст для ВК', 'vk', false, true, 'Заголовок ВК');
        $this->assertSame("Заголовок ВК\n\nТекст для ВК", $vkAdapted);

        $rssAdapted = $service->adaptForPlatform('<p>Текст RSS</p>', 'rss', false, true, 'Заголовок RSS');
        $this->assertSame('<p>Текст RSS</p>', $rssAdapted);
    }
}
