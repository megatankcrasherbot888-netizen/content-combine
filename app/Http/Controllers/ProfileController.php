<?php

namespace App\Http\Controllers;

use App\Models\ApiToken;
use App\Services\TimezoneService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

class ProfileController extends Controller
{
    public function edit(Request $request, TimezoneService $timezoneService): View
    {
        $user = $request->user();

        return view('profile.edit', [
            'user' => $user,
            'timezones' => $timezoneService->supportedTimezones(),
            'currentLocalTime' => $timezoneService->formatForUser(now('UTC'), $user->timezone, 'd.m.Y H:i:s'),
            'offsetLabel' => $timezoneService->offsetLabel($user->timezone),
            'apiTokens' => $user->apiTokens()->latest()->get(),
            'timezoneService' => $timezoneService,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'timezone' => ['required', 'string', 'timezone:all'],
        ], [
            'name.required' => 'Имя не может быть пустым.',
            'timezone.required' => 'Выберите часовой пояс.',
            'timezone.timezone' => 'Указан некорректный часовой пояс.',
        ]);

        $request->user()->update($validated);

        return redirect()->route('profile.edit')
            ->with('status', 'Настройки профиля и часовой пояс сохранены.');
    }

    public function storeToken(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'token_name' => ['required', 'string', 'max:120'],
        ], [
            'token_name.required' => 'Укажите название токена.',
        ]);

        $plainToken = 'cc_'.Str::random(40);

        $request->user()->apiTokens()->create([
            'name' => $validated['token_name'],
            'token_hash' => hash('sha256', $plainToken),
        ]);

        return redirect()->route('profile.edit')
            ->with('new_api_token', $plainToken)
            ->with('new_api_token_name', $validated['token_name']);
    }

    public function destroyToken(Request $request, ApiToken $token): RedirectResponse
    {
        abort_if($token->user_id !== $request->user()->id, 403);

        $token->delete();

        return redirect()->route('profile.edit')
            ->with('status', 'API-токен отозван.');
    }
}
