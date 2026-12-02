<?php

declare(strict_types=1);

namespace CorePanel\Http\Controllers;

use CorePanel\Models\PersonalNotification;
use CorePanel\Support\Notifications\PersonalNotifications;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class PersonalNotificationController
{
    public function index(Request $request, PersonalNotifications $service): JsonResponse
    {
        $user = $request->user();
        abort_unless($service->available(), 404);
        $query = PersonalNotification::query()->where('user_id', (string) $user->getAuthIdentifier());

        return response()->json([
            'preferences' => $service->preferences($user),
            'channels' => $service->channels(),
            'unread' => (clone $query)->whereNull('read_at')->count(),
            'items' => $query->latest()->limit(30)->get(['id', 'event', 'payload', 'read_at', 'created_at']),
        ])->header('Cache-Control', 'no-store');
    }

    public function update(Request $request, PersonalNotifications $service): RedirectResponse
    {
        abort_unless($service->available(), 404);
        $data = $request->validate([
            'login' => ['required', 'array:in_app,mail'],
            'login.in_app' => ['required', 'boolean'],
            'login.mail' => ['required', 'boolean'],
            'operational' => ['required', 'array:in_app,mail'],
            'operational.in_app' => ['required', 'boolean'],
            'operational.mail' => ['required', 'boolean'],
        ]);
        $service->save($request->user(), $data);

        return back();
    }

    public function read(Request $request, PersonalNotifications $service): RedirectResponse
    {
        abort_unless($service->available(), 404);
        $data = $request->validate(['id' => ['nullable', 'uuid']]);
        PersonalNotification::query()->where('user_id', (string) $request->user()->getAuthIdentifier())
            ->when(isset($data['id']), fn ($query) => $query->whereKey($data['id']))
            ->whereNull('read_at')->update(['read_at' => now()]);

        return back();
    }
}
