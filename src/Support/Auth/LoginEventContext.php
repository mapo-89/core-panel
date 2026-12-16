<?php

declare(strict_types=1);

namespace CorePanel\Support\Auth;

use Illuminate\Auth\Events\Login;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

final class LoginEventContext
{
    public const SUPPRESS_BROWSER_NOTIFICATION = 'core-panel.login.suppress_browser_notification';

    public static function isRememberRestoration(Login $event): bool
    {
        $guard = Auth::guard($event->guard);

        return $guard instanceof SessionGuard && $guard->viaRemember() && $guard->getUser() === $event->user;
    }

    public static function claim(Request $request, Login $event, string $purpose): bool
    {
        $key = 'core-panel.login.'.$purpose.'.'.$event->guard.'.'.(string) $event->user->getAuthIdentifier();
        if ($request->attributes->has($key)) {
            return false;
        }
        $request->attributes->set($key, true);

        return true;
    }
}
