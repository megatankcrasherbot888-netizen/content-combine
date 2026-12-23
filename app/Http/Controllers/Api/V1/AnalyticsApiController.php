<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\PostTarget;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AnalyticsApiController extends Controller
{
    public function summary(Request $request): JsonResponse
    {
        $user = $request->user();
        $days = (int) $request->query('days', 30);
        if (! in_array($days, [7, 30, 90], true)) {
            $days = 30;
        }

        $sinceUtc = now('UTC')->subDays($days);

        $targets = PostTarget::query()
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
            ->orderByDesc('published_at')
            ->get();

        $totalViews = 0;
        $totalLikes = 0;
        $totalReposts = 0;
        $totalComments = 0;
        $subscribersByChannel = [];

        $items = $targets->map(function (PostTarget $target) use (&$totalViews, &$totalLikes, &$totalReposts, &$totalComments, &$subscribersByChannel) {
            $m = $target->latestMetric;
            if ($m !== null) {
                $totalViews += $m->views;
                $totalLikes += $m->likes;
                $totalReposts += $m->reposts;
                $totalComments += $m->comments;

                if ($m->subscribers_count !== null && $target->channel_id) {
                    $existing = $subscribersByChannel[$target->channel_id] ?? null;
                    if ($existing === null || $m->collected_at?->gt($existing['collected_at'])) {
                        $subscribersByChannel[$target->channel_id] = [
                            'count' => $m->subscribers_count,
                            'collected_at' => $m->collected_at,
                        ];
                    }
                }
            }

            return [
                'post_id' => $target->post_id,
                'title' => $target->post?->title,
                'channel_id' => $target->channel_id,
                'platform' => $target->channel?->platform,
                'channel_name' => $target->channel?->name,
                'views' => $m?->views ?? 0,
                'likes' => $m?->likes ?? 0,
                'reposts' => $m?->reposts ?? 0,
                'comments' => $m?->comments ?? 0,
                'subscribers_count' => $m?->subscribers_count,
                'collected_at' => $m?->collected_at?->toIso8601String(),
            ];
        })->values();

        return response()->json([
            'period_days' => $days,
            'kpis' => [
                'published_targets' => $targets->count(),
                'total_views' => $totalViews,
                'total_likes' => $totalLikes,
                'total_reposts' => $totalReposts,
                'total_comments' => $totalComments,
                'total_engagement' => $totalLikes + $totalReposts + $totalComments,
                'total_subscribers' => array_sum(array_column($subscribersByChannel, 'count')),
            ],
            'posts' => $items,
        ]);
    }
}
