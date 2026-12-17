<?php

namespace App\Http\Controllers;

use App\Services\TimezoneService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\View\View;

class CalendarController extends Controller
{
    public function index(Request $request, TimezoneService $timezoneService): View
    {
        $user = $request->user();
        $userTimezone = $user->timezone;

        $monthParam = $request->query('month');
        try {
            $monthStart = is_string($monthParam) && preg_match('/^\d{4}-\d{2}$/', $monthParam)
                ? Carbon::createFromFormat('Y-m', $monthParam, $userTimezone)->startOfMonth()
                : now($userTimezone)->startOfMonth();
        } catch (\Throwable) {
            $monthStart = now($userTimezone)->startOfMonth();
        }

        $monthEnd = $monthStart->copy()->endOfMonth();
        $gridStart = $monthStart->copy()->startOfWeek(Carbon::MONDAY);
        $gridEnd = $monthEnd->copy()->endOfWeek(Carbon::SUNDAY);

        $gridStartUtc = $gridStart->copy()->setTimezone('UTC');
        $gridEndUtc = $gridEnd->copy()->setTimezone('UTC');

        $statusFilter = $request->query('status');
        $allowedStatuses = ['draft', 'scheduled', 'publishing', 'published', 'partial_failed', 'failed'];
        if (! is_string($statusFilter) || ! in_array($statusFilter, $allowedStatuses, true)) {
            $statusFilter = null;
        }

        $channelFilter = $request->query('channel_id');
        $channelId = is_numeric($channelFilter) ? (int) $channelFilter : null;

        $postsQuery = $user->posts()
            ->with(['targets.channel'])
            ->where(function ($query) use ($gridStartUtc, $gridEndUtc): void {
                $query->whereBetween('scheduled_at', [$gridStartUtc, $gridEndUtc])
                    ->orWhere(function ($q) use ($gridStartUtc, $gridEndUtc): void {
                        $q->whereNull('scheduled_at')
                            ->whereBetween('published_at', [$gridStartUtc, $gridEndUtc]);
                    })
                    ->orWhere(function ($q) use ($gridStartUtc, $gridEndUtc): void {
                        $q->whereNull('scheduled_at')
                            ->whereNull('published_at')
                            ->whereBetween('created_at', [$gridStartUtc, $gridEndUtc]);
                    });
            });

        if ($statusFilter !== null) {
            $postsQuery->where('status', $statusFilter);
        }

        if ($channelId !== null) {
            $postsQuery->whereHas('targets', fn ($q) => $q->where('channel_id', $channelId));
        }

        $posts = $postsQuery->get();

        $eventsByDay = [];
        foreach ($posts as $post) {
            $utcMoment = $post->scheduled_at ?? $post->published_at ?? $post->created_at;
            if ($utcMoment === null) {
                continue;
            }

            $localMoment = $timezoneService->toUserTimezone($utcMoment, $userTimezone);
            $dayKey = $localMoment->format('Y-m-d');

            $eventsByDay[$dayKey][] = [
                'post' => $post,
                'local_time' => $localMoment->format('H:i'),
                'timestamp' => $localMoment->getTimestamp(),
            ];
        }

        foreach ($eventsByDay as &$dayEvents) {
            usort($dayEvents, fn (array $a, array $b) => $a['timestamp'] <=> $b['timestamp']);
        }
        unset($dayEvents);

        $weeks = [];
        $cursor = $gridStart->copy();
        while ($cursor->lte($gridEnd)) {
            $week = [];
            for ($i = 0; $i < 7; $i++) {
                $key = $cursor->format('Y-m-d');
                $week[] = [
                    'date' => $cursor->copy(),
                    'key' => $key,
                    'in_month' => $cursor->month === $monthStart->month,
                    'is_today' => $cursor->isSameDay(now($userTimezone)),
                    'events' => $eventsByDay[$key] ?? [],
                ];
                $cursor->addDay();
            }
            $weeks[] = $week;
        }

        $attentionPosts = $user->posts()
            ->with(['targets.channel'])
            ->whereIn('status', ['partial_failed', 'failed'])
            ->latest()
            ->limit(15)
            ->get();

        $monthNames = [
            1 => 'Январь', 2 => 'Февраль', 3 => 'Март', 4 => 'Апрель',
            5 => 'Май', 6 => 'Июнь', 7 => 'Июль', 8 => 'Август',
            9 => 'Сентябрь', 10 => 'Октябрь', 11 => 'Ноябрь', 12 => 'Декабрь',
        ];

        return view('calendar.index', [
            'weeks' => $weeks,
            'monthTitle' => ($monthNames[$monthStart->month] ?? $monthStart->format('F')).' '.$monthStart->year,
            'currentMonth' => $monthStart->format('Y-m'),
            'prevMonth' => $monthStart->copy()->subMonth()->format('Y-m'),
            'nextMonth' => $monthStart->copy()->addMonth()->format('Y-m'),
            'todayMonth' => now($userTimezone)->format('Y-m'),
            'channels' => $user->channels()->orderBy('name')->get(),
            'currentStatus' => $statusFilter,
            'currentChannelId' => $channelId,
            'attentionPosts' => $attentionPosts,
            'userTimezone' => $userTimezone,
            'timezoneOffset' => $timezoneService->offsetLabel($userTimezone),
            'timezoneService' => $timezoneService,
            'platforms' => config('platforms', []),
        ]);
    }
}
