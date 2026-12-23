<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\ChannelController;
use App\Http\Controllers\Controller;
use App\Models\Channel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ChannelApiController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $channels = $request->user()
            ->channels()
            ->latest()
            ->get()
            ->map(fn (Channel $channel) => $this->formatChannel($channel));

        return response()->json(['data' => $channels]);
    }

    public function store(Request $request): JsonResponse
    {
        $platformKeys = array_keys(config('platforms', []));

        $validated = $request->validate([
            'platform' => ['required', 'string', Rule::in($platformKeys)],
            'name' => ['required', 'string', 'max:255'],
            'external_id' => ['required', 'string', 'max:255'],
            'credentials' => ['nullable', 'array'],
            'settings' => ['nullable', 'array'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $channel = $request->user()->channels()->create([
            'platform' => $validated['platform'],
            'name' => $validated['name'],
            'external_id' => $validated['external_id'],
            'credentials' => $validated['credentials'] ?? null,
            'settings' => $validated['settings'] ?? null,
            'is_active' => $validated['is_active'] ?? true,
        ]);

        return response()->json(['data' => $this->formatChannel($channel)], 201);
    }

    public function destroy(Request $request, Channel $channel): JsonResponse
    {
        if ($channel->user_id !== $request->user()->id) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $channel->delete();

        return response()->json(['message' => 'Канал удалён.']);
    }

    /**
     * @return array<string, mixed>
     */
    private function formatChannel(Channel $channel): array
    {
        $credentials = $channel->credentials ?? [];
        $masked = [];

        foreach ($credentials as $key => $value) {
            if (! is_string($value) || $value === '') {
                continue;
            }
            $masked[$key] = in_array($key, ['site_url', 'username', 'group_id'], true)
                ? $value
                : ChannelController::maskToken($value);
        }

        return [
            'id' => $channel->id,
            'platform' => $channel->platform,
            'name' => $channel->name,
            'external_id' => $channel->external_id,
            'credentials_masked' => $masked,
            'settings' => $channel->settings,
            'is_active' => $channel->is_active,
            'created_at' => $channel->created_at?->toIso8601String(),
        ];
    }
}
