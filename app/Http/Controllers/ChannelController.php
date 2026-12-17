<?php

namespace App\Http\Controllers;

use App\Models\Channel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ChannelController extends Controller
{
    public function index(Request $request): View
    {
        $channels = $request->user()
            ->channels()
            ->latest()
            ->get();

        return view('channels.index', [
            'channels' => $channels,
            'platforms' => config('platforms', []),
        ]);
    }

    public function create(): View
    {
        return view('channels.form', [
            'channel' => new Channel(['is_active' => true, 'platform' => 'telegram']),
            'platforms' => config('platforms', []),
            'maskedCredentials' => [],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $this->validateChannel($request);
        $credentials = $this->buildCredentials($validated['platform'], $request);

        $request->user()->channels()->create([
            'platform' => $validated['platform'],
            'name' => $validated['name'],
            'external_id' => $validated['external_id'],
            'credentials' => $credentials,
            'settings' => $this->buildSettings($validated['platform'], $request),
            'is_active' => $request->boolean('is_active', true),
        ]);

        return redirect()->route('channels.index')
            ->with('status', 'Канал успешно добавлен.');
    }

    public function edit(Request $request, Channel $channel): View
    {
        abort_if($channel->user_id !== $request->user()->id, 403);

        return view('channels.form', [
            'channel' => $channel,
            'platforms' => config('platforms', []),
            'maskedCredentials' => $this->maskCredentials($channel->credentials ?? []),
        ]);
    }

    public function update(Request $request, Channel $channel): RedirectResponse
    {
        abort_if($channel->user_id !== $request->user()->id, 403);

        $validated = $this->validateChannel($request);
        $credentials = $this->buildCredentials(
            $validated['platform'],
            $request,
            $channel->credentials ?? []
        );

        $channel->update([
            'platform' => $validated['platform'],
            'name' => $validated['name'],
            'external_id' => $validated['external_id'],
            'credentials' => $credentials,
            'settings' => $this->buildSettings($validated['platform'], $request, $channel->settings ?? []),
            'is_active' => $request->boolean('is_active'),
        ]);

        return redirect()->route('channels.index')
            ->with('status', 'Настройки канала обновлены.');
    }

    public function destroy(Request $request, Channel $channel): RedirectResponse
    {
        abort_if($channel->user_id !== $request->user()->id, 403);

        $channel->delete();

        return redirect()->route('channels.index')
            ->with('status', 'Канал удалён.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validateChannel(Request $request): array
    {
        $platformKeys = array_keys(config('platforms', []));

        return $request->validate([
            'platform' => ['required', 'string', Rule::in($platformKeys)],
            'name' => ['required', 'string', 'max:255'],
            'external_id' => ['required', 'string', 'max:255'],
            'bot_token' => ['nullable', 'string', 'max:500'],
            'access_token' => ['nullable', 'string', 'max:500'],
            'group_id' => ['nullable', 'string', 'max:100'],
            'site_url' => ['nullable', 'url', 'max:255'],
            'username' => ['nullable', 'string', 'max:150'],
            'app_password' => ['nullable', 'string', 'max:255'],
            'vk_mode' => ['nullable', 'in:wall,messages'],
            'peer_id' => ['nullable', 'string', 'max:64'],
        ], [
            'platform.in' => 'Выберите поддерживаемую площадку.',
            'name.required' => 'Укажите название канала.',
            'external_id.required' => 'Укажите ID канала, группы или slug.',
            'site_url.url' => 'Укажите корректный URL сайта WordPress.',
        ]);
    }

    /**
     * @param  array<string, mixed>  $existing
     * @return array<string, mixed>|null
     */
    private function buildCredentials(string $platform, Request $request, array $existing = []): ?array
    {
        return match ($platform) {
            'telegram' => array_filter([
                'bot_token' => $this->keepOrReplace($request->input('bot_token'), $existing['bot_token'] ?? null),
            ], static fn ($v) => $v !== null && $v !== '') ?: null,
            'vk' => array_filter([
                'group_id' => $this->keepOrReplace($request->input('group_id'), $existing['group_id'] ?? null),
                'access_token' => $this->keepOrReplace($request->input('access_token'), $existing['access_token'] ?? null),
            ], static fn ($v) => $v !== null && $v !== '') ?: null,
            'wordpress' => array_filter([
                'site_url' => $this->keepOrReplace($request->input('site_url'), $existing['site_url'] ?? null),
                'username' => $this->keepOrReplace($request->input('username'), $existing['username'] ?? null),
                'app_password' => $this->keepOrReplace($request->input('app_password'), $existing['app_password'] ?? null),
            ], static fn ($v) => $v !== null && $v !== '') ?: null,
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $existing
     * @return array<string, mixed>|null
     */
    private function buildSettings(string $platform, Request $request, array $existing = []): ?array
    {
        if ($platform !== 'vk') {
            return $existing !== [] ? $existing : null;
        }

        $vkMode = $request->input('vk_mode', $existing['vk_mode'] ?? 'wall');
        $peerId = trim((string) $request->input('peer_id', ''));

        $settings = [
            'from_group' => true,
            'vk_mode' => in_array($vkMode, ['wall', 'messages'], true) ? $vkMode : 'wall',
        ];

        if ($peerId !== '') {
            $settings['peer_id'] = $peerId;
        }

        return $settings;
    }

    private function keepOrReplace(mixed $incoming, mixed $previous): ?string
    {
        $val = is_string($incoming) ? trim($incoming) : '';
        if ($val !== '') {
            return $val;
        }

        return is_string($previous) && $previous !== '' ? $previous : null;
    }

    /**
     * @param  array<string, mixed>  $credentials
     * @return array<string, string>
     */
    private function maskCredentials(array $credentials): array
    {
        $masked = [];
        foreach ($credentials as $key => $value) {
            if (! is_string($value) || $value === '') {
                continue;
            }
            if (in_array($key, ['site_url', 'username', 'group_id'], true)) {
                $masked[$key] = $value;
            } else {
                $masked[$key] = self::maskToken($value);
            }
        }

        return $masked;
    }

    public static function maskToken(?string $token): string
    {
        if (! is_string($token) || $token === '') {
            return 'не задан';
        }

        $len = mb_strlen($token, 'UTF-8');
        if ($len <= 6) {
            return str_repeat('•', $len);
        }

        return '••••••'.mb_substr($token, -4, null, 'UTF-8');
    }
}
