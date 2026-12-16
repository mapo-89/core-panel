<?php

declare(strict_types=1);

namespace CorePanel\Http\Controllers;

use CorePanel\Http\Requests\UpdateNotificationSettingsRequest;
use CorePanel\Support\ActivityLog\ActivityLogService;
use CorePanel\Support\Notifications\NotificationSettings;
use CorePanel\Support\Notifications\OperationsNotifier;
use CorePanel\Support\Settings\SettingsIndexRoute;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

final class NotificationSettingsController extends Controller
{
    public function update(UpdateNotificationSettingsRequest $request, NotificationSettings $settings): RedirectResponse
    {
        $settings->save($request->validated());
        app(ActivityLogService::class)->withCauser($request->user())
            ->log($request->user(), 'settings.updated', ['group' => 'notifications', 'keys' => array_keys($request->validated())]);

        return to_route(app(SettingsIndexRoute::class)->name($request), ['tab' => 'notifications'])
            ->with('status', __('core-panel::settings.messages.saved'));
    }

    public function test(Request $request, string $channel, OperationsNotifier $notifier): JsonResponse|RedirectResponse
    {
        abort_unless($request->user()?->can('settings.update') ?? false, 403);
        abort_unless(in_array($channel, ['gotify', 'mail'], true), 404);
        $deliveryId = $notifier->sendTest($request, $channel, __('core-panel::notifications.test_title'), __('core-panel::notifications.test_message'));
        abort_if($deliveryId === null, 422, __('core-panel::notifications.enable_first'));
        if ($request->expectsJson()) {
            return response()->json($notifier->testDelivery($request, $deliveryId), 202)
                ->header('Cache-Control', 'no-store');
        }

        return back()->with('status', __('core-panel::notifications.test_queued'))
            ->with('notificationTest', ['id' => $deliveryId, 'channel' => $channel]);
    }

    public function testStatus(Request $request, string $delivery, OperationsNotifier $notifier): JsonResponse
    {
        abort_unless($request->user()?->can('settings.update') ?? false, 403);
        $status = $notifier->testDelivery($request, $delivery);
        abort_if($status === null, 404);

        return response()->json($status)->header('Cache-Control', 'no-store');
    }
}
