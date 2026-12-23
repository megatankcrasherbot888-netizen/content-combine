<?php

namespace App\Http\Controllers;

use App\Integrations\Services\ContentAdaptationService;
use App\Models\Channel;
use App\Models\Post;
use App\Models\PostMedia;
use App\Models\PostTarget;
use App\Services\MediaStorageService;
use App\Services\PostDispatchService;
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
        $statusFilter = $request->query('status');
        $allowedStatuses = ['draft', 'scheduled', 'publishing', 'published', 'partial_failed', 'failed'];

        $query = $user->posts()
            ->with(['media', 'targets.channel'])
            ->latest();

        if (is_string($statusFilter) && in_array($statusFilter, $allowedStatuses, true)) {
            $query->where('status', $statusFilter);
        } else {
            $statusFilter = null;
        }

        $posts = $query->paginate(12)->withQueryString();

        return view('posts.index', [
            'posts' => $posts,
            'currentStatus' => $statusFilter,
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
            'isPublishedEdit' => false,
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
        ContentAdaptationService $adaptation,
        PostDispatchService $dispatcher
    ): RedirectResponse {
        $user = $request->user();
        $validated = $this->validatePost($request);
        $channels = $this->resolveUserChannels($user->id, $validated['channels']);

        $scheduledAtUtc = $validated['mode'] === 'scheduled'
            ? $timezoneService->toUtc($validated['scheduled_at'], $user->timezone)
            : null;
        $initialStatus = $validated['mode'] === 'scheduled' ? 'scheduled' : 'draft';

        $post = DB::transaction(function () use ($user, $validated, $initialStatus, $scheduledAtUtc, $request, $mediaStorage, $channels, $adaptation) {
            $post = $user->posts()->create([
                'title' => $validated['title'] ?? null,
                'body' => $validated['body'],
                'status' => $initialStatus,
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
                    'adapted_body' => $adaptation->adaptForPlatform($post->body, $channel->platform, $hasMedia, title: $post->title),
                    'idempotency_key' => $adaptation->makeIdempotencyKey($post->id, $channel->id),
                ]);
            }

            return $post;
        });

        if ($validated['mode'] === 'publish_now') {
            $count = $dispatcher->dispatchPost($post);

            return redirect()->route('posts.show', $post)
                ->with('status', "Пост сохранён и отправлен в очередь публикаций ({$count}).");
        }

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

        $isPublishedEdit = in_array($post->status, ['published', 'partial_failed'], true);

        return view('posts.form', [
            'post' => $post,
            'isPublishedEdit' => $isPublishedEdit,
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
        ContentAdaptationService $adaptation,
        PostDispatchService $dispatcher
    ): RedirectResponse {
        abort_if($post->user_id !== $request->user()->id, 403);

        $isPublishedEdit = in_array($post->status, ['published', 'partial_failed'], true);

        if ($isPublishedEdit) {
            $validated = $request->validate([
                'title' => ['nullable', 'string', 'max:255'],
                'body' => ['required', 'string'],
            ], [
                'body.required' => 'Введите текст поста.',
            ]);

            $post->update([
                'title' => $validated['title'] ?? null,
                'body' => $validated['body'],
            ]);

            $dispatcher->dispatchPublishedUpdates($post);

            return redirect()->route('posts.show', $post)
                ->with('status', 'Изменения сохранены. Обновление текста на опубликованных площадках отправлено в очередь.');
        }

        $user = $request->user();
        $validated = $this->validatePost($request);
        $channels = $this->resolveUserChannels($user->id, $validated['channels']);

        $scheduledAtUtc = $validated['mode'] === 'scheduled'
            ? $timezoneService->toUtc($validated['scheduled_at'], $user->timezone)
            : null;
        $nextStatus = $validated['mode'] === 'scheduled' ? 'scheduled' : 'draft';

        DB::transaction(function () use ($post, $validated, $nextStatus, $scheduledAtUtc, $request, $mediaStorage, $channels, $adaptation) {
            $post->update([
                'title' => $validated['title'] ?? null,
                'body' => $validated['body'],
                'status' => $nextStatus,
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

            $post->targets()
                ->whereNull('external_post_id')
                ->whereNotIn('channel_id', $selectedIds)
                ->delete();

            foreach ($channels as $channel) {
                $target = $post->targets()->firstOrNew([
                    'post_id' => $post->id,
                    'channel_id' => $channel->id,
                ]);

                if (! $target->exists) {
                    $target->status = 'pending';
                }

                if ($target->status !== 'published' && empty($target->external_post_id)) {
                    $target->adapted_body = $adaptation->adaptForPlatform($post->body, $channel->platform, $hasMedia, title: $post->title);
                }

                $target->idempotency_key = $adaptation->makeIdempotencyKey($post->id, $channel->id);
                $target->save();
            }
        });

        if ($validated['mode'] === 'publish_now') {
            $count = $dispatcher->dispatchPost($post);

            return redirect()->route('posts.show', $post)
                ->with('status', "Изменения сохранены, отправлено в очередь целей: {$count}.");
        }

        return redirect()->route('posts.show', $post)
            ->with('status', 'Изменения поста сохранены.');
    }

    public function publishNow(
        Request $request,
        Post $post,
        PostDispatchService $dispatcher
    ): RedirectResponse {
        abort_if($post->user_id !== $request->user()->id, 403);

        $count = $dispatcher->dispatchPost($post);

        return redirect()->route('posts.show', $post)
            ->with('status', $count > 0
                ? "Пост отправлен на публикацию (целей в очереди: {$count})."
                : 'Все площадки для этого поста уже опубликованы.');
    }

    public function retryFailed(
        Request $request,
        Post $post,
        PostDispatchService $dispatcher
    ): RedirectResponse {
        abort_if($post->user_id !== $request->user()->id, 403);

        $count = $dispatcher->dispatchPost($post, onlyFailed: true);

        return back()->with('status', $count > 0
            ? "Поставлено на повторную отправку упавших площадок: {$count} (без дублей)."
            : 'Упавших площадок для докатки не найдено.');
    }

    public function retryTarget(
        Request $request,
        PostTarget $target,
        PostDispatchService $dispatcher
    ): RedirectResponse {
        $target->loadMissing('post');
        abort_if($target->post === null || $target->post->user_id !== $request->user()->id, 403);

        $started = $dispatcher->dispatchSingleTarget($target);

        return back()->with('status', $started
            ? 'Площадка поставлена в очередь на повторную отправку.'
            : 'Эта площадка уже была опубликована ранее.');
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
            'mode' => ['required', 'in:draft,scheduled,publish_now'],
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
