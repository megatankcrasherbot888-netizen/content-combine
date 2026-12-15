<?php

namespace App\Http\Controllers;

use App\Integrations\Services\ContentAdaptationService;
use App\Models\Channel;
use App\Models\Post;
use App\Models\PostMedia;
use App\Services\MediaStorageService;
use App\Services\TimezoneService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class PostController extends Controller
{
    public function index(
        Request $request,
        TimezoneService $timezoneService,
        MediaStorageService $mediaStorage
    ): View {
        $user = $request->user();
        $posts = $user->posts()
            ->with(['media', 'targets.channel'])
            ->latest()
            ->paginate(12);

        return view('posts.index', [
            'posts' => $posts,
            'userTimezone' => $user->timezone,
            'timezoneService' => $timezoneService,
            'mediaStorage' => $mediaStorage,
            'platforms' => config('platforms', []),
        ]);
    }

    public function create(Request $request, TimezoneService $timezoneService): View
    {
        $user = $request->user();
        $channels = $user->channels()->where('is_active', true)->orderBy('name')->get();

        return view('posts.form', [
            'post' => new Post(['status' => 'draft']),
            'channels' => $channels,
            'selectedChannelIds' => old('channels', $channels->pluck('id')->all()),
            'platformsConfig' => config('platforms', []),
            'userTimezone' => $user->timezone,
            'timezoneOffset' => $timezoneService->offsetLabel($user->timezone),
            'scheduledAtLocal' => old('scheduled_at', ''),
            'mediaUrls' => [],
        ]);
    }

    public function store(
        Request $request,
        TimezoneService $timezoneService,
        MediaStorageService $mediaStorage,
        ContentAdaptationService $adaptation
    ): RedirectResponse {
        $user = $request->user();
        $validated = $this->validatePost($request);
        $channels = $this->resolveUserChannels($user->id, $validated['channels']);

        $scheduledAtUtc = $validated['mode'] === 'scheduled'
            ? $timezoneService->toUtc($validated['scheduled_at'], $user->timezone)
            : null;

        $post = DB::transaction(function () use ($user, $validated, $scheduledAtUtc, $request, $mediaStorage, $channels, $adaptation) {
            $post = $user->posts()->create([
                'title' => $validated['title'] ?? null,
                'body' => $validated['body'],
                'status' => $validated['mode'],
                'scheduled_at' => $scheduledAtUtc,
            ]);

            $sortOrder = 0;
            foreach ($request->file('media', []) as $file) {
                $uploaded = $mediaStorage->upload($file);
                $post->media()->create([
                    'disk' => $uploaded['disk'],
                    'path' => $uploaded['path'],
                    'original_name' => $uploaded['original_name'],
                    'mime_type' => $uploaded['mime_type'],
                    'size' => $uploaded['size'],
                    'sort_order' => $sortOrder++,
                ]);
            }

            $hasMedia = $post->media()->exists();

            foreach ($channels as $channel) {
                $post->targets()->create([
                    'channel_id' => $channel->id,
                    'status' => 'pending',
                    'adapted_body' => $adaptation->adaptForPlatform($post->body, $channel->platform, $hasMedia),
                    'idempotency_key' => $adaptation->makeIdempotencyKey($post->id, $channel->id),
                ]);
            }

            return $post;
        });

        return redirect()->route('posts.show', $post)
            ->with('status', 'Пост сохранён.');
    }

    public function show(
        Request $request,
        Post $post,
        TimezoneService $timezoneService,
        MediaStorageService $mediaStorage
    ): View {
        abort_if($post->user_id !== $request->user()->id, 403);

        $post->load(['media', 'targets.channel']);
        $user = $request->user();

        $mediaItems = $post->media->map(fn (PostMedia $item) => [
            'model' => $item,
            'url' => $mediaStorage->url($item->path, $item->disk),
        ]);

        return view('posts.show', [
            'post' => $post,
            'mediaItems' => $mediaItems,
            'userTimezone' => $user->timezone,
            'timezoneService' => $timezoneService,
            'platforms' => config('platforms', []),
        ]);
    }

    public function edit(
        Request $request,
        Post $post,
        TimezoneService $timezoneService,
        MediaStorageService $mediaStorage
    ): View {
        abort_if($post->user_id !== $request->user()->id, 403);

        $post->load(['media', 'targets']);
        $user = $request->user();
        $channels = $user->channels()->where('is_active', true)->orderBy('name')->get();

        $mediaUrls = [];
        foreach ($post->media as $item) {
            $mediaUrls[$item->id] = $mediaStorage->url($item->path, $item->disk);
        }

        return view('posts.form', [
            'post' => $post,
            'channels' => $channels,
            'selectedChannelIds' => old('channels', $post->targets->pluck('channel_id')->all()),
            'platformsConfig' => config('platforms', []),
            'userTimezone' => $user->timezone,
            'timezoneOffset' => $timezoneService->offsetLabel($user->timezone),
            'scheduledAtLocal' => old(
                'scheduled_at',
                $timezoneService->formatForInput($post->scheduled_at, $user->timezone)
            ),
            'mediaUrls' => $mediaUrls,
        ]);
    }

    public function update(
        Request $request,
        Post $post,
        TimezoneService $timezoneService,
        MediaStorageService $mediaStorage,
        ContentAdaptationService $adaptation
    ): RedirectResponse {
        abort_if($post->user_id !== $request->user()->id, 403);

        $user = $request->user();
        $validated = $this->validatePost($request);
        $channels = $this->resolveUserChannels($user->id, $validated['channels']);

        $scheduledAtUtc = $validated['mode'] === 'scheduled'
            ? $timezoneService->toUtc($validated['scheduled_at'], $user->timezone)
            : null;

        DB::transaction(function () use ($post, $validated, $scheduledAtUtc, $request, $mediaStorage, $channels, $adaptation) {
            $post->update([
                'title' => $validated['title'] ?? null,
                'body' => $validated['body'],
                'status' => $validated['mode'],
                'scheduled_at' => $scheduledAtUtc,
            ]);

            $removeIds = array_map('intval', $request->input('remove_media', []));
            if ($removeIds !== []) {
                $toDelete = $post->media()->whereIn('id', $removeIds)->get();
                foreach ($toDelete as $mediaItem) {
                    $mediaStorage->delete($mediaItem);
                    $mediaItem->delete();
                }
            }

            $sortOrder = ((int) $post->media()->max('sort_order')) + 1;
            foreach ($request->file('media', []) as $file) {
                $uploaded = $mediaStorage->upload($file);
                $post->media()->create([
                    'disk' => $uploaded['disk'],
                    'path' => $uploaded['path'],
                    'original_name' => $uploaded['original_name'],
                    'mime_type' => $uploaded['mime_type'],
                    'size' => $uploaded['size'],
                    'sort_order' => $sortOrder++,
                ]);
            }

            $hasMedia = $post->media()->exists();
            $selectedIds = $channels->pluck('id')->all();

            $post->targets()->whereNotIn('channel_id', $selectedIds)->delete();

            foreach ($channels as $channel) {
                $post->targets()->updateOrCreate(
                    [
                        'post_id' => $post->id,
                        'channel_id' => $channel->id,
                    ],
                    [
                        'status' => 'pending',
                        'adapted_body' => $adaptation->adaptForPlatform($post->body, $channel->platform, $hasMedia),
                        'idempotency_key' => $adaptation->makeIdempotencyKey($post->id, $channel->id),
                    ]
                );
            }
        });

        return redirect()->route('posts.show', $post)
            ->with('status', 'Изменения поста сохранены.');
    }

    public function destroy(
        Request $request,
        Post $post,
        MediaStorageService $mediaStorage
    ): RedirectResponse {
        abort_if($post->user_id !== $request->user()->id, 403);

        $post->load('media');
        foreach ($post->media as $mediaItem) {
            $mediaStorage->delete($mediaItem);
        }

        $post->delete();

        return redirect()->route('posts.index')
            ->with('status', 'Пост и прикреплённые медиа удалены.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validatePost(Request $request): array
    {
        return $request->validate([
            'title' => ['nullable', 'string', 'max:255'],
            'body' => ['required', 'string'],
            'channels' => ['required', 'array', 'min:1'],
            'channels.*' => ['integer'],
            'mode' => ['required', 'in:draft,scheduled'],
            'scheduled_at' => ['required_if:mode,scheduled', 'nullable', 'date'],
            'media' => ['nullable', 'array', 'max:20'],
            'media.*' => ['file', 'mimes:jpg,jpeg,png,webp,gif', 'max:10240'],
            'remove_media' => ['nullable', 'array'],
            'remove_media.*' => ['integer'],
        ], [
            'body.required' => 'Введите текст поста.',
            'channels.required' => 'Выберите хотя бы один канал для публикации.',
            'channels.min' => 'Выберите хотя бы один канал для публикации.',
            'scheduled_at.required_if' => 'Укажите дату и время запланированной публикации.',
            'media.*.mimes' => 'Допустимы только изображения jpg, png, webp, gif.',
            'media.*.max' => 'Максимальный размер одного файла — 10 МБ.',
        ]);
    }

    /**
     * @param  list<int|string>  $channelIds
     * @return \Illuminate\Database\Eloquent\Collection<int, Channel>
     */
    private function resolveUserChannels(int $userId, array $channelIds)
    {
        $ids = array_values(array_unique(array_map('intval', $channelIds)));
        $channels = Channel::query()
            ->where('user_id', $userId)
            ->whereIn('id', $ids)
            ->get();

        abort_if($channels->count() !== count($ids), 403, 'Выбран недоступный канал.');

        return $channels;
    }
}
