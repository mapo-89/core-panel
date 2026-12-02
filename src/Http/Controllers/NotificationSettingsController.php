<?php

declare(strict_types=1);

namespace CorePanel\Http\Controllers;

use CorePanel\Http\Requests\UpdateNotificationSettingsRequest;
use CorePanel\Support\ActivityLog\ActivityLogService;
use CorePanel\Support\Notifications\NotificationSettings;
use CorePanel\Support\Notifications\OperationsNotifier;
use CorePanel\Support\Settings\SettingsIndexRoute;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Str;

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

    public function test(Request $request, string $channel, OperationsNotifier $notifier): RedirectResponse
    {
        abort_unless($request->user()?->can('settings.update') ?? false, 403);
        abort_unless(in_array($channel, ['gotify', 'mail'], true), 404);
        $queued = $notifier->send('test:'.Str::uuid(), __('core-panel::notifications.test_title'), __('core-panel::notifications.test_message'), 'info', channel: $channel);
        abort_if($queued === 0, 422, __('core-panel::notifications.enable_first'));

        return back()->with('status', __('core-panel::notifications.test_queued'));
    }
}
