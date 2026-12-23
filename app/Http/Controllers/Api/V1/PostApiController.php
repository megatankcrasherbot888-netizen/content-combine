<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Integrations\Services\ContentAdaptationService;
use App\Models\Channel;
use App\Models\Post;
use App\Services\MediaStorageService;
use App\Services\PostDispatchService;
use App\Services\TimezoneService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PostApiController extends Controller
{
    public function index(Request $request, MediaStorageService $mediaStorage): JsonResponse
    {
        $user = $request->user();
        $status = $request->query('status');
        $allowed = ['draft', 'scheduled', 'publishing', 'published', 'partial_failed', 'failed'];

        $query = $user->posts()
            ->with(['targets.channel', 'media'])
            ->latest();

        if (is_string($status) && in_array($status, $allowed, true)) {
            $query->where('status', $status);
        }

        $paginator = $query->paginate(20);
        $paginator->getCollection()->transform(fn (Post $post) => $this->formatPost($post, $mediaStorage));

        return response()->json($paginator);
    }

    public function store(
        Request $request,
        TimezoneService $timezoneService,
        ContentAdaptationService $adaptation,
        PostDispatchService $dispatcher,
        MediaStorageService $mediaStorage
    ): JsonResponse {
        $user = $request->user();

        $validated = $request->validate([
            'title' => ['nullable', 'string', 'max:255'],
            'body' => ['required', 'string'],
            'channel_ids' => ['required', 'array', 'min:1'],
            'channel_ids.*' => ['integer'],
            'action' => ['nullable', 'in:draft,schedule,publish_now'],
            'scheduled_at' => ['required_if:action,schedule', 'nullable', 'date'],
        ]);

        $ids = array_values(array_unique(array_map('intval', $validated['channel_ids'])));
        $channels = Channel::query()
            ->where('user_id', $user->id)
            ->whereIn('id', $ids)
            ->get();

        if ($channels->count() !== count($ids)) {
            return response()->json(['message' => 'Один или несколько каналов недоступны.'], 403);
        }

        $action = $validated['action'] ?? 'draft';
        $scheduledAtUtc = $action === 'schedule'
            ? $timezoneService->toUtc($validated['scheduled_at'], $user->timezone)
            : null;
        $status = $action === 'schedule' ? 'scheduled' : 'draft';

        $post = DB::transaction(function () use ($user, $validated, $status, $scheduledAtUtc, $channels, $adaptation) {
            $post = $user->posts()->create([
                'title' => $validated['title'] ?? null,
                'body' => $validated['body'],
                'status' => $status,
                'scheduled_at' => $scheduledAtUtc,
            ]);

            foreach ($channels as $channel) {
                $post->targets()->create([
                    'channel_id' => $channel->id,
                    'status' => 'pending',
                    'adapted_body' => $adaptation->adaptForPlatform($post->body, $channel->platform, false, title: $post->title),
                    'idempotency_key' => $adaptation->makeIdempotencyKey($post->id, $channel->id),
                ]);
            }

            return $post;
        });

        if ($action === 'publish_now') {
            $dispatcher->dispatchPost($post);
        }

        $post->load(['targets.channel', 'media']);

        return response()->json(['data' => $this->formatPost($post, $mediaStorage)], 201);
    }

    public function show(Request $request, Post $post, MediaStorageService $mediaStorage): JsonResponse
    {
        if ($post->user_id !== $request->user()->id) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $post->load(['targets.channel', 'media']);

        return response()->json(['data' => $this->formatPost($post, $mediaStorage)]);
    }

    public function destroy(Request $request, Post $post, MediaStorageService $mediaStorage): JsonResponse
    {
        if ($post->user_id !== $request->user()->id) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $post->load('media');
        foreach ($post->media as $media) {
            $mediaStorage->delete($media);
        }

        $post->delete();

        return response()->json(['message' => 'Пост удалён.']);
    }

    public function publish(Request $request, Post $post, PostDispatchService $dispatcher): JsonResponse
    {
        if ($post->user_id !== $request->user()->id) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $queued = $dispatcher->dispatchPost($post);

        return response()->json([
            'message' => 'Пост поставлен в очередь публикации.',
            'queued_targets' => $queued,
            'post_status' => $post->fresh()->status,
        ]);
    }

    public function retryFailed(Request $request, Post $post, PostDispatchService $dispatcher): JsonResponse
    {
        if ($post->user_id !== $request->user()->id) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $queued = $dispatcher->dispatchPost($post, onlyFailed: true);

        return response()->json([
            'message' => 'Упавшие цели поставлены на повторную отправку.',
            'queued_targets' => $queued,
            'post_status' => $post->fresh()->status,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function formatPost(Post $post, MediaStorageService $mediaStorage): array
    {
        return [
            'id' => $post->id,
            'title' => $post->title,
            'body' => $post->body,
            'status' => $post->status,
            'scheduled_at' => $post->scheduled_at?->toIso8601String(),
            'published_at' => $post->published_at?->toIso8601String(),
            'created_at' => $post->created_at?->toIso8601String(),
            'targets' => $post->targets->map(fn ($target) => [
                'id' => $target->id,
                'channel_id' => $target->channel_id,
                'platform' => $target->channel?->platform,
                'channel_name' => $target->channel?->name,
                'status' => $target->status,
                'external_post_id' => $target->external_post_id,
                'external_url' => $target->external_url,
                'attempts' => $target->attempts,
                'last_error' => $target->last_error,
                'idempotency_key' => $target->idempotency_key,
                'published_at' => $target->published_at?->toIso8601String(),
            ])->values(),
            'media' => $post->media->map(fn ($item) => [
                'id' => $item->id,
                'original_name' => $item->original_name,
                'mime_type' => $item->mime_type,
                'size' => $item->size,
                'url' => $mediaStorage->url($item->path, $item->disk),
            ])->values(),
        ];
    }
}
