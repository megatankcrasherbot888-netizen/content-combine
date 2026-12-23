<?php

namespace App\Http\Controllers;

use App\Models\PostTarget;
use App\Services\TimezoneService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class DlqController extends Controller
{
    public function index(Request $request, TimezoneService $timezoneService): View
    {
        $user = $request->user();
        $userTimezone = $user->timezone;

        $failedJobs = DB::table('failed_jobs')
            ->orderByDesc('failed_at')
            ->paginate(15);

        $failedJobs->getCollection()->transform(function (object $job) {
            $payload = json_decode((string) $job->payload, true);
            $displayName = is_array($payload)
                ? (string) ($payload['displayName'] ?? 'Неизвестная задача')
                : 'Неизвестная задача';

            $maskedException = $this->maskSecrets((string) $job->exception);
            $firstLine = strtok($maskedException, "\n") ?: $maskedException;

            return (object) [
                'id' => $job->id,
                'uuid' => $job->uuid,
                'connection' => $job->connection,
                'queue' => $job->queue,
                'display_name' => $displayName,
                'error_summary' => $firstLine,
                'exception' => $maskedException,
                'failed_at' => $job->failed_at,
            ];
        });

        $failedTargets = PostTarget::query()
            ->where('status', 'failed')
            ->whereHas('post', fn ($q) => $q->where('user_id', $user->id))
            ->with(['post', 'channel'])
            ->orderByDesc('updated_at')
            ->limit(30)
            ->get();

        return view('dlq.index', [
            'failedJobs' => $failedJobs,
            'failedTargets' => $failedTargets,
            'platforms' => config('platforms', []),
            'userTimezone' => $userTimezone,
            'timezoneService' => $timezoneService,
        ]);
    }

    public function retry(string $uuid): RedirectResponse
    {
        Artisan::call('queue:retry', ['id' => [$uuid]]);

        return back()->with('status', "Задача {$uuid} отправлена на повторное выполнение.");
    }

    public function destroy(string $uuid): RedirectResponse
    {
        Artisan::call('queue:forget', ['id' => $uuid]);

        return back()->with('status', "Запись {$uuid} удалена из журнала failed_jobs.");
    }

    public function retryAll(): RedirectResponse
    {
        Artisan::call('queue:retry', ['id' => ['all']]);

        return back()->with('status', 'Все упавшие задачи отправлены на повторное выполнение.');
    }

    public function flush(): RedirectResponse
    {
        Artisan::call('queue:flush');

        return back()->with('status', 'Журнал failed_jobs полностью очищен.');
    }

    private function maskSecrets(string $text): string
    {
        return preg_replace('/bot\d+:[A-Za-z0-9_-]+/', 'bot***', $text) ?? $text;
    }
}
