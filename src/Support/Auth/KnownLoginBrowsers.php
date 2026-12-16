<?php

declare(strict_types=1);

namespace CorePanel\Support\Auth;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Cookie as BrowserCookie;

final class KnownLoginBrowsers
{
    public const COOKIE_NAME = 'core_panel_known_login_browsers';

    private const MAX_ACCOUNTS = 8;

    public function remember(Request $request, Authenticatable $user, string $guard): bool
    {
        $database = DB::connection();
        $account = hash_hmac('sha256', json_encode([
            self::COOKIE_NAME,
            $guard,
            $database->getName(),
            $database->getConfig('host'),
            $database->getDatabaseName(),
            $database->getConfig('search_path'),
            $user::class,
            (string) $user->getAuthIdentifier(),
        ], JSON_THROW_ON_ERROR), Crypt::getKey());

        $value = $request->attributes->get(self::COOKIE_NAME, $request->cookie(self::COOKIE_NAME));
        $accounts = is_string($value) ? explode('.', $value, self::MAX_ACCOUNTS + 1) : [];
        $accounts = array_filter($accounts, static fn (string $value): bool => strlen($value) === 64 && ctype_xdigit($value));
        $isNew = ! in_array($account, $accounts, true);
        $cookie = implode('.', array_slice(array_unique([$account, ...$accounts]), 0, self::MAX_ACCOUNTS));

        $request->attributes->set(self::COOKIE_NAME, $cookie);
        Cookie::queue(new BrowserCookie(
            name: self::COOKIE_NAME,
            value: $cookie,
            expire: now()->addDays(180),
            secure: $request->isSecure() || (bool) config('session.secure'),
        ));

        return $isNew;
    }
}
