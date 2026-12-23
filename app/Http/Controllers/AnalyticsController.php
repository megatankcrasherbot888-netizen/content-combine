<?php

namespace App\Http\Controllers;

use App\Models\PostMetric;
use App\Models\PostTarget;
use App\Services\MetricsCollectionService;
use App\Services\TimezoneService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AnalyticsController extends Controller
{
    public function index(Request $request, TimezoneService $timezoneService): View
    {
        $user = $request->user();
        $userTimezone = $user->timezone;

        $days = (int) $request->query('days', 30);
        if (! in_array($days, [7, 30, 90], true)) {
            $days = 30;
        }

        $channelFilter = $request->query('channel_id');
        $channelId = is_numeric($channelFilter) ? (int) $channelFilter : null;

        $sinceUtc = now('UTC')->subDays($days);
        $platformsConfig = config('platforms', []);

        $channels = $user->channels()->orderBy('name')->get();
        if ($channelId !== null && ! $channels->contains('id', $channelId)) {
            $channelId = null;
        }

        $targetsQuery = PostTarget::query()
            ->where('status', 'published')
            ->whereHas('post', fn ($q) => $q->where('user_id', $user->id))
            ->where(function ($q) use ($sinceUtc): void {
                $q->where('published_at', '>=', $sinceUtc)
                    ->orWhere(function ($q2) use ($sinceUtc): void {
                        $q2->whereNull('published_at')
                            ->where('updated_at', '>=', $sinceUtc);
                    });
            })
            ->with(['post', 'channel', 'latestMetric'])
            ->orderByDesc('published_at');

        if ($channelId !== null) {
            $targetsQuery->where('channel_id', $channelId);
        }

        $targets = $targetsQuery->get();

        $totalViews = 0;
        $totalEngagement = 0;
        $latestSubscribersByChannel = [];
        $viewsByPlatform = [];

        foreach ($platformsConfig as $platformKey => $meta) {
            $viewsByPlatform[$platformKey] = 0;
        }

        foreach ($targets as $target) {
            $metric = $target->latestMetric;
            $platform = $target->channel?->platform ?? 'unknown';

            if (! array_key_exists($platform, $viewsByPlatform)) {
                $viewsByPlatform[$platform] = 0;
            }

            if ($metric !== null) {
                $totalViews += $metric->views;
                $totalEngagement += $metric->likes + $metric->reposts + $metric->comments;
                $viewsByPlatform[$platform] += $metric->views;

                if ($metric->subscribers_count !== null && $target->channel_id) {
                    $existing = $latestSubscribersByChannel[$target->channel_id] ?? null;
                    if ($existing === null || $metric->collected_at?->gt($existing['collected_at'])) {
                        $latestSubscribersByChannel[$target->channel_id] = [
                            'count' => $metric->subscribers_count,
                            'collected_at' => $metric->collected_at,
                        ];
                    }
                }
            }
        }

        $totalSubscribers = array_sum(array_column($latestSubscribersByChannel, 'count'));

        // Динамика просмотров по датам (в часовом поясе пользователя)
        $targetIds = $targets->pluck('id')->all();
        $dailyViews = [];

        if ($targetIds !== []) {
            $snapshots = PostMetric::query()
                ->whereIn('post_target_id', $targetIds)
                ->where('collected_at', '>=', $sinceUtc)
                ->orderBy('collected_at')
                ->get();

            $perDayPerTarget = [];
            foreach ($snapshots as $snap) {
                $localDay = $timezoneService->toUserTimezone($snap->collected_at, $userTimezone)->format('Y-m-d');
                $perDayPerTarget[$localDay][$snap->post_target_id] = $snap->views;
            }

            ksort($perDayPerTarget);
            foreach ($perDayPerTarget as $dayKey => $targetViewsMap) {
                $dailyViews[$dayKey] = array_sum($targetViewsMap);
            }
        }

        $chartTimelineLabels = [];
        $chartTimelineValues = [];
        foreach ($dailyViews as $dayKey => $sum) {
            $chartTimelineLabels[] = \Carbon\Carbon::createFromFormat('Y-m-d', $dayKey)->format('d.m');
            $chartTimelineValues[] = $sum;
        }

        $chartPlatformLabels = [];
        $chartPlatformValues = [];
        foreach ($viewsByPlatform as $platformKey => $viewsSum) {
            $chartPlatformLabels[] = $platformsConfig[$platformKey]['label'] ?? $platformKey;
            $chartPlatformValues[] = $viewsSum;
        }

        return view('analytics.index', [
            'days' => $days,
            'channels' => $channels,
            'currentChannelId' => $channelId,
            'targets' => $targets,
            'kpis' => [
                'published_count' => $targets->count(),
                'total_views' => $totalViews,
                'total_engagement' => $totalEngagement,
                'total_subscribers' => $totalSubscribers,
            ],
            'chartTimelineLabels' => $chartTimelineLabels,
            'chartTimelineValues' => $chartTimelineValues,
            'chartPlatformLabels' => $chartPlatformLabels,
            'chartPlatformValues' => $chartPlatformValues,
            'hasMetrics' => $targets->contains(fn (PostTarget $t) => $t->latestMetric !== null),
            'platforms' => $platformsConfig,
            'userTimezone' => $userTimezone,
            'timezoneService' => $timezoneService,
        ]);
    }

    public function collect(Request $request, MetricsCollectionService $collector): RedirectResponse
    {
        $userId = $request->user()->id;

        if ($request->boolean('sync')) {
            $count = $collector->collectAll($userId);

            return back()->with('status', "Собраны свежие метрики для публикаций: {$count}.");
        }

        $queued = $collector->dispatchAll($userId);

        if ($queued === 0) {
            return back()->with('status', 'Нет опубликованных публикаций за последние 30 дней для сбора метрик.');
        }

        return back()->with('status', "Сбор метрик запущен в фоне для публикаций: {$queued}. Обновите страницу через несколько секунд.");
    }
}
