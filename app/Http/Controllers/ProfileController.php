<?php

namespace App\Http\Controllers;

use App\Services\TimezoneService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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
}
