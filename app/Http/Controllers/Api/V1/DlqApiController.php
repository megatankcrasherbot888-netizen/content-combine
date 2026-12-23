<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\PostTarget;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DlqApiController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $failedJobs = DB::table('failed_jobs')
            ->orderByDesc('failed_at')
            ->limit(50)
            ->get()
            ->map(function (object $job) {
                $payload = json_decode((string) $job->payload, true);
                $exception = preg_replace('/bot\d+:[A-Za-z0-9_-]+/', 'bot***', (string) $job->exception) ?? '';

                return [
                    'uuid' => $job->uuid,
                    'queue' => $job->queue,
                    'display_name' => is_array($payload) ? ($payload['displayName'] ?? 'Unknown') : 'Unknown',
                    'error_summary' => strtok($exception, "\n") ?: $exception,
                    'failed_at' => $job->failed_at,
                ];
            });

        $failedTargets = PostTarget::query()
            ->where('status', 'failed')
            ->whereHas('post', fn ($q) => $q->where('user_id', $user->id))
            ->with(['post', 'channel'])
            ->orderByDesc('updated_at')
            ->limit(50)
            ->get()
            ->map(fn (PostTarget $target) => [
                'id' => $target->id,
                'post_id' => $target->post_id,
                'post_title' => $target->post?->title,
                'channel_id' => $target->channel_id,
                'platform' => $target->channel?->platform,
                'attempts' => $target->attempts,
                'last_error' => $target->last_error,
            ]);

        return response()->json([
            'failed_jobs' => $failedJobs,
            'failed_targets' => $failedTargets,
        ]);
    }
}
