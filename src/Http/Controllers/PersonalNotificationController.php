<?php

declare(strict_types=1);

namespace CorePanel\Http\Controllers;

use CorePanel\Http\Requests\UpdatePersonalNotificationPreferencesRequest;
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
        $filters = $request->validate([
            'status' => ['sometimes', 'in:all,unread,read'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $unread = (clone $query)->whereNull('read_at')->count();
        $hasRead = (clone $query)->whereNotNull('read_at')->exists();
        match ($filters['status'] ?? 'all') {
            'unread' => $query->whereNull('read_at'),
            'read' => $query->whereNotNull('read_at'),
            default => null,
        };
        $page = $query->latest()->orderByDesc('id')->paginate(30, ['id', 'event', 'payload', 'read_at', 'created_at'], 'page', (int) ($filters['page'] ?? 1));

        return response()->json([
            'preferences' => $service->preferences($user),
            'channels' => $service->channels(),
            'gotify' => $service->gotifyProfile($user),
            'unread' => $unread,
            'has_history' => $unread > 0 || $hasRead,
            'has_read' => $hasRead,
            'items' => $page->items(),
            'pagination' => ['page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(), 'per_page' => $page->perPage()],
        ])->header('Cache-Control', 'no-store');
    }

    public function update(UpdatePersonalNotificationPreferencesRequest $request, PersonalNotifications $service): RedirectResponse
    {
        abort_unless($service->available(), 404);

        $service->save(
            $request->user(),
            $request->safe()->only(PersonalNotifications::EVENTS),
            $request->validated('gotify_token'),
            $request->boolean('clear_gotify_token'),
            $request->validated('gotify_server'),
        );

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

    public function destroy(Request $request, PersonalNotifications $service, string $notification): RedirectResponse
    {
        abort_unless($service->available(), 404);
        $deleted = PersonalNotification::query()
            ->where('user_id', (string) $request->user()->getAuthIdentifier())
            ->whereNotNull('read_at')
            ->whereKey($notification)
            ->delete();

        abort_unless($deleted === 1, 404);

        return back(status: 303)->with('success', __('core-panel::notifications.deleted'));
    }

    public function destroyRead(Request $request, PersonalNotifications $service): RedirectResponse
    {
        abort_unless($service->available(), 404);
        PersonalNotification::query()
            ->where('user_id', (string) $request->user()->getAuthIdentifier())
            ->whereNotNull('read_at')
            ->delete();

        return back(status: 303)->with('success', __('core-panel::notifications.deleted_read'));
    }
}
