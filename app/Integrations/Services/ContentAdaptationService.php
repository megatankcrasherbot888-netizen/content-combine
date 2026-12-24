<?php

namespace App\Integrations\Services;

use App\Services\TextFormattingService;
use InvalidArgumentException;

class ContentAdaptationService
{
    public function __construct(
        private readonly ?TextFormattingService $formatter = null
    ) {}

    private function formatter(): TextFormattingService
    {
        return $this->formatter ?? app(TextFormattingService::class);
    }
    /**
     * Возвращает правила и лимиты для указанной площадки.
     *
     * @return array<string, mixed>
     */
    public function rules(string $platform): array
    {
        $platforms = config('platforms', []);

        if (! isset($platforms[$platform])) {
            throw new InvalidArgumentException("Неизвестная площадка: {$platform}");
        }

        return $platforms[$platform];
    }

    /**
     * Возвращает максимальную длину текста с учётом наличия медиа.
     */
    public function maxLengthFor(string $platform, bool $hasMedia): int
    {
        $rules = $this->rules($platform);

        if ($hasMedia && isset($rules['max_caption_length'])) {
            return (int) $rules['max_caption_length'];
        }

        return (int) $rules['max_text_length'];
    }

    /**
     * Проверяет текст и медиафайлы на соответствие ограничениям площадки.
     *
     * @param  list<string>  $mediaMimes
     * @return list<string>
     */
    public function validate(
        string $text,
        string $platform,
        int $mediaCount = 0,
        array $mediaMimes = [],
        ?string $title = null
    ): array {
        $rules = $this->rules($platform);
        $label = (string) ($rules['label'] ?? $platform);
        $hasMedia = $mediaCount > 0;
        $errors = [];

        $adapted = $this->adaptForPlatform($text, $platform, $hasMedia, truncate: false, title: $title);
        $length = mb_strlen($adapted, 'UTF-8');
        $limit = $this->maxLengthFor($platform, $hasMedia);

        if ($length > $limit) {
            if ($hasMedia && (int) $rules['max_caption_length'] < (int) $rules['max_text_length']) {
                $errors[] = "Для {$label} с фото лимит подписи {$limit} символов, сейчас {$length}.";
            } else {
                $errors[] = "Для {$label} лимит текста {$limit} символов, сейчас {$length}.";
            }
        }

        $maxMedia = (int) ($rules['max_media'] ?? 0);
        if ($mediaCount > $maxMedia) {
            $errors[] = "Для {$label} максимум {$maxMedia} медиафайлов, выбрано {$mediaCount}.";
        }

        $allowedMimes = $rules['allowed_mimes'] ?? [];
        if ($allowedMimes !== []) {
            foreach (array_unique($mediaMimes) as $mime) {
                if (! in_array($mime, $allowedMimes, true)) {
                    $errors[] = "Формат {$mime} не поддерживается площадкой {$label}.";
                }
            }
        }

        return $errors;
    }

    /**
     * Адаптирует текст (и заголовок для TG/VK) под требования площадки и при необходимости обрезает по лимиту.
     */
    public function adaptForPlatform(
        string $body,
        string $platform,
        bool $hasMedia,
        bool $truncate = true,
        ?string $title = null
    ): string {
        $limit = $this->maxLengthFor($platform, $hasMedia);
        $normalized = str_replace(["\r\n", "\r"], "\n", $body);
        $trimmedTitle = is_string($title) ? trim($title) : '';

        if ($platform === 'telegram') {
            return $this->adaptTelegram($normalized, $trimmedTitle, $limit, $truncate);
        }

        if ($platform === 'vk') {
            $cleanedBody = $this->formatter()->toPlainText($this->cleanForPlainText($normalized));
            $combined = $trimmedTitle !== ''
                ? ($cleanedBody !== '' ? "{$trimmedTitle}\n\n{$cleanedBody}" : $trimmedTitle)
                : $cleanedBody;

            if (! $truncate || mb_strlen($combined, 'UTF-8') <= $limit) {
                return $combined;
            }

            return $this->truncateWithEllipsis($combined, $limit);
        }

        $cleaned = trim($normalized);
        if (! $truncate || mb_strlen($cleaned, 'UTF-8') <= $limit) {
            return $cleaned;
        }

        return $this->truncateWithEllipsis($cleaned, $limit);
    }

    /**
     * Генерирует детерминированный ключ идемпотентности для пары (post_id, channel_id).
     */
    public function makeIdempotencyKey(int $postId, int $channelId): string
    {
        return hash('sha256', "post:{$postId}:channel:{$channelId}");
    }

    private function adaptTelegram(string $normalizedBody, string $trimmedTitle, int $limit, bool $truncate): string
    {
        $formatter = $this->formatter();
        $bodyRaw = $this->prepareTelegramSource($normalizedBody);

        if ($trimmedTitle === '') {
            $htmlBody = $this->renderTelegramWithAllowedTags($bodyRaw, $formatter);
            if (! $truncate || mb_strlen($htmlBody, 'UTF-8') <= $limit) {
                return $htmlBody;
            }

            return $this->truncateTelegramBody($bodyRaw, $limit);
        }

        $escapedTitle = htmlspecialchars($trimmedTitle, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $titleBlock = "<b>{$escapedTitle}</b>";
        $prefix = $bodyRaw !== '' ? "{$titleBlock}\n\n" : $titleBlock;
        $htmlBody = $bodyRaw !== '' ? $this->renderTelegramWithAllowedTags($bodyRaw, $formatter) : '';
        $combined = $prefix.$htmlBody;

        if (! $truncate || mb_strlen($combined, 'UTF-8') <= $limit) {
            return $combined;
        }

        $prefixLen = mb_strlen($prefix, 'UTF-8');
        if ($prefixLen < $limit - 1 && $bodyRaw !== '') {
            $remaining = $limit - $prefixLen;

            return $prefix.$this->truncateTelegramBody($bodyRaw, $remaining);
        }

        $plainCombined = trim(strip_tags($combined));

        return $this->truncateWithEllipsis($plainCombined, $limit);
    }

    private function prepareTelegramSource(string $text): string
    {
        $text = preg_replace('/<(script|style)\b[^>]*>.*?<\/\1>/is', '', $text) ?? $text;
        $text = preg_replace('/<\/?(p|div|br)\s*\/?>/i', "\n", $text) ?? $text;
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;

        return trim($text);
    }

    private function renderTelegramWithAllowedTags(string $text, TextFormattingService $formatter): string
    {
        // Временно защищаем допустимые Telegram HTML-теги, если они уже были в тексте
        $protected = [];
        $masked = preg_replace_callback(
            '/<(\/?(?:b|strong|i|em|u|s|code|pre)|a(?:\s+href="[^"]*")?|\/a)>/i',
            function (array $m) use (&$protected): string {
                $token = "\x00TG_TAG_".count($protected)."\x00";
                $protected[$token] = $m[0];

                return $token;
            },
            $text
        ) ?? $text;

        $rendered = $formatter->toTelegramHtml($masked);

        foreach ($protected as $token => $tag) {
            $rendered = str_replace($token, $tag, $rendered);
        }

        return $rendered;
    }

    private function truncateTelegramBody(string $markdownBody, int $limit): string
    {
        $formatter = $this->formatter();
        $budget = $limit;

        for ($i = 0; $i < 6 && $budget > 1; $i++) {
            $candidateMd = $formatter->truncateMarkdown(strip_tags($markdownBody), $budget);
            $candidateHtml = $formatter->toTelegramHtml($candidateMd);

            if (mb_strlen($candidateHtml, 'UTF-8') <= $limit) {
                return $candidateHtml;
            }

            $overflow = mb_strlen($candidateHtml, 'UTF-8') - $limit;
            $budget = max(1, $budget - max(1, $overflow));
        }

        $plain = $formatter->toPlainText(strip_tags($markdownBody));

        return htmlspecialchars($this->truncateWithEllipsis($plain, $limit), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function cleanForTelegram(string $text): string
    {
        $text = preg_replace('/<(script|style)\b[^>]*>.*?<\/\1>/is', '', $text) ?? $text;
        $text = preg_replace('/<\/?(p|div|br)\s*\/?>/i', "\n", $text) ?? $text;
        $text = strip_tags($text, '<b><strong><i><em><u><s><code><pre><a>');
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;

        return trim($text);
    }

    private function cleanForPlainText(string $text): string
    {
        $text = preg_replace('/<(script|style)\b[^>]*>.*?<\/\1>/is', '', $text) ?? $text;
        $text = preg_replace('/<br\s*\/?>/i', "\n", $text) ?? $text;
        $text = preg_replace('/<\/(p|div|li|h[1-6])>/i', "\n", $text) ?? $text;
        $text = strip_tags($text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;

        return trim($text);
    }

    private function truncateWithEllipsis(string $text, int $limit): string
    {
        if ($limit <= 1) {
            return mb_substr($text, 0, $limit, 'UTF-8');
        }

        return rtrim(mb_substr($text, 0, $limit - 1, 'UTF-8')).'…';
    }
}
