<?php

namespace App\Http\Controllers;

use App\Services\HealthCheckService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class HealthController extends Controller
{
    public function index(Request $request, HealthCheckService $health): JsonResponse|Response
    {
        $report = $health->check();
        $statusCode = $report['status'] === 'ok' ? 200 : 503;

        if ($request->wantsJson()) {
            return response()->json($report, $statusCode);
        }

        return response()
            ->view('health.index', ['report' => $report], $statusCode);
    }

    public function api(HealthCheckService $health): JsonResponse
    {
        $report = $health->check();
        $statusCode = $report['status'] === 'ok' ? 200 : 503;

        return response()->json($report, $statusCode);
    }
}
