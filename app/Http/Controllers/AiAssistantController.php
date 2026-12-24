<?php

namespace App\Http\Controllers;

use App\Services\GigaChatService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

class AiAssistantController extends Controller
{
    public function assist(Request $request, GigaChatService $gigaChat): JsonResponse
    {
        if (! $gigaChat->isConfigured()) {
            return response()->json([
                'ok' => false,
                'message' => 'GigaChat не настроен: добавьте GIGACHAT_AUTH_KEY в .env.',
            ], 503);
        }

        $validated = $request->validate([
            'action' => ['required', 'in:generate,improve,compress,hashtags'],
            'prompt' => ['nullable', 'string', 'max:500'],
            'text' => ['nullable', 'string', 'max:15000'],
            'tone' => ['nullable', 'in:friendly,informative,official'],
            'has_media' => ['nullable', 'boolean'],
        ]);

        $action = (string) $validated['action'];
        $tone = (string) ($validated['tone'] ?? 'friendly');
        $hasMedia = (bool) ($validated['has_media'] ?? false);
        $prompt = trim((string) ($validated['prompt'] ?? ''));
        $text = trim((string) ($validated['text'] ?? ''));

        if ($action === 'generate' && $prompt === '') {
            return response()->json([
                'ok' => false,
                'message' => 'Введите тему в поле «О чём написать пост?».',
            ], 422);
        }

        if ($action !== 'generate' && $text === '') {
            return response()->json([
                'ok' => false,
                'message' => 'Сначала введите или сгенерируйте текст публикации.',
            ], 422);
        }

        try {
            return match ($action) {
                'generate' => response()->json(array_merge(
                    ['ok' => true],
                    $gigaChat->generatePost($prompt, $tone, $hasMedia)
                )),
                'improve' => response()->json([
                    'ok' => true,
                    'body' => $gigaChat->improveText($text, $tone),
                ]),
                'compress' => response()->json([
                    'ok' => true,
                    'body' => $gigaChat->compressForMedia($text),
                ]),
                'hashtags' => response()->json([
                    'ok' => true,
                    'hashtags' => $gigaChat->generateHashtags($text),
                ]),
            };
        } catch (Throwable $e) {
            return response()->json([
                'ok' => false,
                'message' => $e->getMessage(),
            ], 503);
        }
    }
}
