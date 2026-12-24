<?php

namespace App\Services;

class TextFormattingService
{
    /**
     * Конвертирует безопасный Markdown (**жирный**, *курсив*, ~~зачёркнутый~~, `код`) в Telegram HTML.
     */
    public function toTelegramHtml(string $text): string
    {
        return $this->convertMarkdown(
            $text,
            bold: ['<b>', '</b>'],
            italic: ['<i>', '</i>'],
            strike: ['<s>', '</s>'],
            code: ['<code>', '</code>'],
            nlToBr: false,
        );
    }

    /**
     * Конвертирует Markdown в безопасный HTML для RSS, WordPress и предпросмотра на сайте.
     */
    public function toHtml(string $text): string
    {
        return $this->convertMarkdown(
            $text,
            bold: ['<strong>', '</strong>'],
            italic: ['<em>', '</em>'],
            strike: ['<del>', '</del>'],
            code: ['<code>', '</code>'],
            nlToBr: true,
        );
    }

    /**
     * Убирает Markdown-маркеры (**, *, ~~, `), оставляя чистый читаемый текст (например для VK).
     * Маркированные списки, начинающиеся с «* », сохраняются.
     */
    public function toPlainText(string $text): string
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $text);

        // Защищаем содержимое inline-кода, снимая только обратные кавычки
        $codeBlocks = [];
        $protected = preg_replace_callback('/`([^`\n]+)`/u', function (array $m) use (&$codeBlocks): string {
            $token = "\x00CC_CODE_".count($codeBlocks)."\x00";
            $codeBlocks[$token] = $m[1];

            return $token;
        }, $normalized) ?? $normalized;

        // Убираем маркеры форматирования
        $protected = preg_replace('/(?<!\*)\*\*(?!\s)([^\n]+?)(?<!\s)\*\*(?!\*)/u', '$1', $protected) ?? $protected;
        $protected = preg_replace('/~~(?!\s)([^\n]+?)(?<!\s)~~/u', '$1', $protected) ?? $protected;
        $protected = preg_replace('/(?<!\*)\*(?!\s)([^\*\n]+?)(?<!\s)\*(?!\*)/u', '$1', $protected) ?? $protected;

        // Восстанавливаем содержимое кода без кавычек
        foreach ($codeBlocks as $token => $content) {
            $protected = str_replace($token, $content, $protected);
        }

        return trim($protected);
    }

    /**
     * Безопасно обрезает Markdown-текст ДО конвертации в HTML и убирает незакрытые маркеры в конце.
     */
    public function truncateMarkdown(string $text, int $limit): string
    {
        $normalized = trim(str_replace(["\r\n", "\r"], "\n", $text));

        if ($limit <= 0) {
            return '';
        }

        if (mb_strlen($normalized, 'UTF-8') <= $limit) {
            return $normalized;
        }

        if ($limit === 1) {
            return '…';
        }

        $slice = rtrim(mb_substr($normalized, 0, $limit - 1, 'UTF-8'));
        $slice = $this->closeOrStripTrailingMarkers($slice);

        return rtrim($slice).'…';
    }

    /**
     * Проверяет и убирает незакрытые парные маркеры (`, **, ~~, *), чтобы Telegram не падал на незакрытых тегах.
     */
    private function closeOrStripTrailingMarkers(string $text): string
    {
        // Если нечётное число обратных кавычек — убираем последнюю открывающую кавычку
        if (substr_count($text, '`') % 2 !== 0) {
            $pos = strrpos($text, '`');
            if ($pos !== false) {
                $text = substr($text, 0, $pos).substr($text, $pos + 1);
            }
        }

        // Если нечётное число ~~ — убираем последнее незакрытое ~~
        if (substr_count($text, '~~') % 2 !== 0) {
            $pos = strrpos($text, '~~');
            if ($pos !== false) {
                $text = substr($text, 0, $pos).substr($text, $pos + 2);
            }
        }

        // Если нечётное число ** — убираем последнее незакрытое **
        if (substr_count($text, '**') % 2 !== 0) {
            $pos = strrpos($text, '**');
            if ($pos !== false) {
                $text = substr($text, 0, $pos).substr($text, $pos + 2);
            }
        }

        // Для одиночных * (не в составе ** и не буллиты «* » в начале строки)
        $withoutBold = str_replace('**', '', $text);
        $withoutBullets = preg_replace('/^\*\s/m', '', $withoutBold) ?? $withoutBold;
        if (substr_count($withoutBullets, '*') % 2 !== 0) {
            $matches = [];
            if (preg_match_all('/(?<!\*)\*(?!\*|\s)/u', $text, $matches, PREG_OFFSET_CAPTURE)) {
                $last = end($matches[0]);
                if ($last !== false) {
                    $pos = $last[1];
                    $text = substr($text, 0, $pos).substr($text, $pos + 1);
                }
            }
        }

        // Убираем висящие одиночные символы маркеров в самом конце строки
        return rtrim($text, " \t\n\r\0\x0B");
    }

    /**
     * @param  array{0: string, 1: string}  $bold
     * @param  array{0: string, 1: string}  $italic
     * @param  array{0: string, 1: string}  $strike
     * @param  array{0: string, 1: string}  $code
     */
    private function convertMarkdown(
        string $text,
        array $bold,
        array $italic,
        array $strike,
        array $code,
        bool $nlToBr
    ): string {
        $normalized = trim(str_replace(["\r\n", "\r"], "\n", $text));
        if ($normalized === '') {
            return '';
        }

        $escaped = htmlspecialchars($normalized, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        // 1. Защищаем содержимое inline-кода, чтобы * и ~~ внутри не превращались в теги
        $codeBlocks = [];
        $result = preg_replace_callback('/`([^`\n]+)`/u', function (array $m) use (&$codeBlocks, $code): string {
            $token = "\x00CC_CODE_".count($codeBlocks)."\x00";
            $codeBlocks[$token] = $code[0].$m[1].$code[1];

            return $token;
        }, $escaped) ?? $escaped;

        // 2. Жирный **текст**
        $result = preg_replace(
            '/(?<!\*)\*\*(?!\s)([^\n]+?)(?<!\s)\*\*(?!\*)/u',
            $bold[0].'$1'.$bold[1],
            $result
        ) ?? $result;

        // 3. Зачёркнутый ~~текст~~
        $result = preg_replace(
            '/~~(?!\s)([^\n]+?)(?<!\s)~~/u',
            $strike[0].'$1'.$strike[1],
            $result
        ) ?? $result;

        // 4. Курсив *текст* (не трогаем списки, начинающиеся с «* »)
        $result = preg_replace(
            '/(?<!\*)\*(?!\s)([^\*\n]+?)(?<!\s)\*(?!\*)/u',
            $italic[0].'$1'.$italic[1],
            $result
        ) ?? $result;

        // 5. Восстанавливаем inline-код
        foreach ($codeBlocks as $token => $html) {
            $result = str_replace($token, $html, $result);
        }

        if ($nlToBr) {
            $result = nl2br($result, false);
        }

        return $result;
    }
}
