<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

class GigaChatService
{
    private const OAUTH_URL = 'https://ngw.devices.sberbank.ru:9443/api/v2/oauth';

    private const CHAT_URL = 'https://gigachat.devices.sberbank.ru/api/v1/chat/completions';

    private const TOKEN_CACHE_KEY = 'gigachat_access_token';

    public function isConfigured(): bool
    {
        $key = config('services.gigachat.auth_key');

        return is_string($key) && trim($key) !== '';
    }

    public function getAccessToken(): string
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('GigaChat не настроен: не задан GIGACHAT_AUTH_KEY.');
        }

        return (string) Cache::remember(self::TOKEN_CACHE_KEY, now()->addMinutes(25), function (): string {
            return $this->requestNewAccessToken();
        });
    }

    public function chat(string $systemPrompt, string $userPrompt, float $temperature = 0.7, int $maxTokens = 700): string
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('GigaChat не настроен: не задан GIGACHAT_AUTH_KEY.');
        }

        $token = $this->getAccessToken();
        $response = $this->sendChatRequest($token, $systemPrompt, $userPrompt, $temperature, $maxTokens);

        if ($response->status() === 401) {
            Cache::forget(self::TOKEN_CACHE_KEY);
            $freshToken = $this->getAccessToken();
            $response = $this->sendChatRequest($freshToken, $systemPrompt, $userPrompt, $temperature, $maxTokens);
        }

        if (! $response->successful()) {
            throw new RuntimeException($this->maskSecrets("GigaChat API вернул HTTP {$response->status()}."));
        }

        $content = $response->json('choices.0.message.content');
        if (! is_string($content) || trim($content) === '') {
            throw new RuntimeException('GigaChat вернул пустой ответ.');
        }

        return trim($content);
    }

    /**
     * Генерирует черновик поста (заголовок и текст с Markdown-разметкой).
     *
     * @return array{title: string, body: string}
     */
    public function generatePost(string $topic, string $tone = 'friendly', bool $withMediaLimit = false): array
    {
        $toneDesc = $this->toneDescription($tone);
        $limitNote = $withMediaLimit
            ? 'Объём текста BODY строго до 850–900 символов (пост с фото, лимит подписи Telegram 1024).'
            : 'Оптимальный объём текста BODY — 400–1200 символов.';

        $system = <<<PROMPT
Ты — SMM-редактор на русском языке. Пиши в стиле: {$toneDesc}.
{$limitNote}
Используй аккуратное форматирование Markdown: **жирный** для акцентов, *курсив* для деталей.
Не используй JSON и не оборачивай ответ в тройные кавычки.
Ответь СТРОГО в таком текстовом формате:
TITLE: Короткий цепляющий заголовок в одну строку
BODY:
Текст поста с абзацами и Markdown-разметкой
PROMPT;

        $raw = $this->chat($system, "Тема поста: {$topic}", 0.75, 800);

        return $this->parseGeneratedPost($raw, $topic);
    }

    public function improveText(string $text, string $tone = 'friendly'): string
    {
        $toneDesc = $this->toneDescription($tone);
        $system = <<<PROMPT
Ты — редактор постов для соцсетей. Улучши читаемость текста, разбей на короткие абзацы и добавь уместное форматирование Markdown (**жирный**, *курсив*).
Тон: {$toneDesc}. Сохрани смысл и факты. Верни только готовый улучшенный текст без комментариев.
PROMPT;

        return $this->chat($system, $text, 0.5, 800);
    }

    public function compressForMedia(string $text): string
    {
        $system = <<<'PROMPT'
Сожми текст публикации так, чтобы он гарантированно уложился в 850–950 символов (под лимит подписи Telegram 1024).
Сохрани главный смысл, факты и призыв к действию. Можно использовать **жирный** и *курсив*.
Верни только готовый сжатый текст без пояснений.
PROMPT;

        return $this->chat($system, $text, 0.4, 550);
    }

    public function generateHashtags(string $text): string
    {
        $system = <<<'PROMPT'
Подбери 3–5 релевантных хештегов на русском языке для этого поста.
Верни ТОЛЬКО хештеги в одну строку через пробел, например: #контент #маркетинг #соцсети. Без пояснений и списков.
PROMPT;

        $raw = $this->chat($system, $text, 0.5, 120);
        $raw = preg_replace('/\s+/u', ' ', trim($raw)) ?? trim($raw);

        return $raw;
    }

    /**
     * Формирует 3–4 конкретные рекомендации по переданной статистике.
     *
     * @param  array<string, mixed>  $summary
     */
    public function analyzeMetrics(array $summary): string
    {
        $system = <<<'PROMPT'
Ты — аналитик контент-маркетинга. Проанализируй переданную статистику публикаций и дай 3–4 конкретные, практичные рекомендации на русском языке.
Пиши кратко, структурировано (нумерованным или маркированным списком), можно выделять ключевое **жирным**. Без воды и вступлений.
PROMPT;

        $payload = json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) ?: '{}';

        return $this->chat($system, "Статистика публикаций:\n{$payload}", 0.5, 600);
    }

    private function requestNewAccessToken(): string
    {
        $authKey = trim((string) config('services.gigachat.auth_key'));
        $scope = (string) config('services.gigachat.scope', 'GIGACHAT_API_PERS');
        $verifySsl = (bool) config('services.gigachat.verify_ssl', false);

        try {
            $response = Http::withOptions(['verify' => $verifySsl])
                ->withHeaders([
                    'Authorization' => "Basic {$authKey}",
                    'RqUID' => (string) Str::uuid(),
                    'Accept' => 'application/json',
                ])
                ->asForm()
                ->connectTimeout(10)
                ->timeout(20)
                ->post(self::OAUTH_URL, [
                    'scope' => $scope,
                ]);
        } catch (\Throwable $e) {
            throw new RuntimeException($this->maskSecrets('Не удалось подключиться к OAuth GigaChat: '.$e->getMessage()));
        }

        if (! $response->successful()) {
            throw new RuntimeException($this->maskSecrets("GigaChat OAuth вернул HTTP {$response->status()}."));
        }

        $token = $response->json('access_token');
        if (! is_string($token) || trim($token) === '') {
            throw new RuntimeException('GigaChat OAuth не вернул access_token.');
        }

        return trim($token);
    }

    private function sendChatRequest(
        string $token,
        string $systemPrompt,
        string $userPrompt,
        float $temperature,
        int $maxTokens
    ): \Illuminate\Http\Client\Response {
        $model = (string) config('services.gigachat.model', 'GigaChat');
        $verifySsl = (bool) config('services.gigachat.verify_ssl', false);

        try {
            return Http::withOptions(['verify' => $verifySsl])
                ->withToken($token)
                ->acceptJson()
                ->connectTimeout(10)
                ->timeout(30)
                ->post(self::CHAT_URL, [
                    'model' => $model,
                    'messages' => [
                        ['role' => 'system', 'content' => $systemPrompt],
                        ['role' => 'user', 'content' => $userPrompt],
                    ],
                    'temperature' => $temperature,
                    'max_tokens' => $maxTokens,
                ]);
        } catch (\Throwable $e) {
            throw new RuntimeException($this->maskSecrets('Не удалось выполнить запрос к GigaChat: '.$e->getMessage()));
        }
    }

    /**
     * Надёжно разбирает ответ GigaChat в пару ['title' => ..., 'body' => ...].
     *
     * @return array{title: string, body: string}
     */
    public function parseGeneratedPost(string $raw, string $fallbackTopic = ''): array
    {
        $cleaned = trim(str_replace(["\r\n", "\r"], "\n", $raw));

        // 1. Снимаем внешние code-fence обёртки (```json ... ``` или ``` ... ```)
        if (preg_match('/^```[a-zA-Z0-9_-]*\s*\n(.*?)\n?```\s*$/su', $cleaned, $m)) {
            $cleaned = trim($m[1]);
        }

        // 2. Предпочитаемый текстовый формат TITLE:/BODY: (или русский Заголовок:/Текст:)
        if (preg_match(
            '/^\s*(?:\*{0,2})(?:TITLE|Заголовок)(?:\*{0,2})\s*:\s*(.+?)\s*\n+\s*(?:\*{0,2})(?:BODY|Текст)(?:\*{0,2})\s*:\s*\n?(.*)$/isu',
            $cleaned,
            $m
        )) {
            return [
                'title' => trim($m[1]),
                'body' => trim($m[2]),
            ];
        }

        // 3. Fallback, если модель всё равно вернула JSON (включая битый JSON с неэкранированными \n)
        $jsonCandidate = $cleaned;
        if (! str_starts_with($jsonCandidate, '{') && preg_match('/(\{.*\})/su', $cleaned, $m)) {
            $jsonCandidate = $m[1];
        }

        if (str_starts_with($jsonCandidate, '{')) {
            $decoded = json_decode($jsonCandidate, true);
            if (is_array($decoded) && isset($decoded['body'])) {
                return [
                    'title' => trim((string) ($decoded['title'] ?? '')),
                    'body' => trim((string) $decoded['body']),
                ];
            }

            if (preg_match('/"title"\s*:\s*"((?:[^"\\\\]|\\\\.)*)"\s*,\s*"body"\s*:\s*"(.*)"\s*\}\s*$/su', $jsonCandidate, $m)) {
                return [
                    'title' => trim($this->unescapeJsonFragment($m[1])),
                    'body' => trim($this->unescapeJsonFragment($m[2])),
                ];
            }
        }

        // 4. Крайний fallback: обычный текст без меток (не подставляем промпт в title!)
        $lines = preg_split('/\n+/u', $cleaned, 2) ?: [$cleaned];
        if (count($lines) === 2) {
            $firstLine = trim($lines[0]);
            $rest = trim($lines[1]);
            $strippedFirst = trim((string) preg_replace('/^[#*\s]+/u', '', $firstLine));
            $strippedFirst = trim($strippedFirst, "* \t");

            if ($strippedFirst !== '' && mb_strlen($strippedFirst, 'UTF-8') <= 120 && $rest !== '') {
                return [
                    'title' => $strippedFirst,
                    'body' => $rest,
                ];
            }
        }

        return [
            'title' => '',
            'body' => $cleaned,
        ];
    }

    private function unescapeJsonFragment(string $value): string
    {
        return strtr($value, [
            '\\"' => '"',
            '\\n' => "\n",
            '\\r' => '',
            '\\t' => "\t",
            '\\\\' => '\\',
        ]);
    }

    private function toneDescription(string $tone): string
    {
        return match ($tone) {
            'informative' => 'информативный, спокойный, по делу',
            'official' => 'деловой, профессиональный, без сленга',
            default => 'дружелюбный, живой и понятный',
        };
    }

    private function maskSecrets(string $message): string
    {
        $authKey = trim((string) config('services.gigachat.auth_key'));
        if ($authKey !== '') {
            $message = str_replace($authKey, '***', $message);
        }

        return preg_replace('/Bearer\s+[A-Za-z0-9._-]+/i', 'Bearer ***', $message) ?? $message;
    }
}
