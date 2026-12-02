<?php

declare(strict_types=1);

namespace CorePanel\Http\Controllers;

use CorePanel\Http\Requests\UpdateMailServerSettingsRequest;
use CorePanel\Jobs\SendOperationalNotification;
use CorePanel\Models\NotificationDelivery;
use CorePanel\Support\ActivityLog\ActivityLogService;
use CorePanel\Support\Mail\MailServerSettings;
use CorePanel\Support\Settings\SettingsIndexRoute;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Str;

final class MailServerSettingsController extends Controller
{
    public function update(UpdateMailServerSettingsRequest $request, MailServerSettings $settings): RedirectResponse
    {
        $settings->save($request->validated());
        app(ActivityLogService::class)->withCauser($request->user())
            ->log($request->user(), 'settings.updated', ['group' => 'mail_server', 'keys' => array_keys($request->validated())]);

        return to_route(app(SettingsIndexRoute::class)->name($request), ['tab' => 'mail'])->with('status', __('core-panel::settings.messages.saved'));
    }

    public function test(Request $request, MailServerSettings $settings): RedirectResponse
    {
        abort_unless($request->user()?->can('settings.update') ?? false, 403);
        $data = $request->validate(['recipient' => ['required', 'email', 'max:254']]);
        abort_unless($settings->values()['configured'], 422, __('core-panel::mail_server.configure_first'));
        $delivery = NotificationDelivery::create([
            'deduplication_key' => hash('sha256', 'mail-server-test:'.Str::uuid()),
            'channel' => 'mail', 'status' => 'queued',
            'payload' => ['title' => __('core-panel::notifications.test_title'), 'message' => __('core-panel::mail_server.test_message'),
                'level' => 'info', 'url' => null, 'locale' => app()->getLocale(), 'mailServerTestRecipient' => $data['recipient']],
        ]);
        SendOperationalNotification::dispatch($delivery->getKey())->afterCommit();

        return back()->with('status', __('core-panel::notifications.test_queued'));
    }
}
