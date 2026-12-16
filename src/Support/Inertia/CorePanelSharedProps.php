<?php

declare(strict_types=1);

namespace CorePanel\Support\Inertia;

use Closure;
use CorePanel\Support\Locale\SupportedLocales;
use CorePanel\Support\Presence\PresenceManager;
use CorePanel\Support\Settings\SettingsLogoManager;
use CorePanel\Support\Settings\SettingsRepository;
use CorePanel\Support\Users\UserModelManager;
use CorePanel\Support\Version\AppVersionRepository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

final readonly class CorePanelSharedProps
{
    public function __construct(
        private UserModelManager $users,
        private PresenceManager $presence,
        private SettingsLogoManager $settingsLogo,
        private SettingsRepository $settings,
        private AppVersionRepository $version,
    ) {}

    /** @return array<string, mixed> */
    public function forRequest(Request $request, bool $lazy = false): array
    {
        /** @var array{current?:string,default?:string,fallback?:string,supported?:list<string>,labels?:array<string,string>} $locale */
        $locale = (array) $request->attributes->get('core-panel.locale', []);
        $authenticatedUser = $request->user();
        $user = $authenticatedUser instanceof Model ? $authenticatedUser : null;
        $publicSettings = null;
        $settings = function () use (&$publicSettings): array {
            return $publicSettings ??= $this->settings->public();
        };
        $appName = static function () use ($settings): mixed {
            $name = data_get($settings(), 'general.app_name');

            return is_string($name) && $name !== '' ? $name : config('app.name');
        };
        $appSubtitle = static function () use ($settings): ?string {
            $values = $settings();
            $subtitle = data_get($values, 'general.app_subtitle');

            return Arr::has($values, 'general.app_subtitle')
                ? (is_string($subtitle) ? $subtitle : null)
                : (string) __('page-layout.brand_subtitle_default');
        };
        $resolve = static fn (Closure $value): mixed => $lazy ? $value : $value();
        $avatarMimeTypes = array_values((array) config('core-panel.files.avatar.allowed_mime_types', ['image/jpeg', 'image/png', 'image/webp']));
        $logoMimeTypes = array_values((array) config('core-panel.files.logo.allowed_mime_types', ['image/jpeg', 'image/png', 'image/svg+xml', 'image/webp']));
        $avatarFormatBadges = $this->formatBadges($avatarMimeTypes);
        $logoFormatBadges = $this->formatBadges($logoMimeTypes);

        return [
            'appName' => $resolve($appName),
            'appSubtitle' => $resolve($appSubtitle),
            'appLogo' => fn (): ?string => $this->settingsLogo->currentUrl(),
            'flash' => [
                'apiToken' => fn (): ?string => $request->session()->get('apiToken'),
                'error' => fn (): ?string => $request->session()->get('error'),
                'info' => fn (): ?string => $request->session()->get('info'),
                'notificationTest' => fn (): ?array => $request->session()->get('notificationTest'),
                'socialAvatarPrompt' => fn (): ?array => $request->session()->get('page-auth.socialite.pending-avatar-sync'),
                'status' => fn (): ?string => $request->session()->get('status'),
                'success' => fn (): ?string => $request->session()->get('success'),
                'warning' => fn (): ?string => $request->session()->get('warning'),
            ],
            'auth' => [
                'user' => $user === null ? null : [
                    'id' => (string) $user->getAuthIdentifier(),
                    'firstName' => is_string($user->getAttribute('first_name')) ? $user->getAttribute('first_name') : '',
                    'lastName' => is_string($user->getAttribute('last_name')) ? $user->getAttribute('last_name') : '',
                    'email' => (string) $user->getAttribute('email'),
                    'avatarUrl' => $resolve(fn (): ?string => $this->users->avatarUrl($user)),
                    'locale' => is_string($user->getAttribute('locale')) ? $user->getAttribute('locale') : null,
                    'presenceLastSeenAt' => $resolve(fn (): ?int => $this->presence->lastSeenTimestamp($user)),
                    'presenceStatus' => $resolve(fn (): string => $this->presence->statusFor($user)),
                ],
                'permissions' => $resolve(fn (): array => $this->users->permissionNames($user)),
                'role' => $resolve(fn (): ?string => $this->users->primaryRole($user)),
                'roles' => $resolve(fn (): array => $user === null ? [] : $this->users->roleNames($user)),
                'twoFactorEnabled' => $resolve(fn (): bool => $user !== null && method_exists($user, 'hasEnabledTwoFactorAuthentication')
                    ? (bool) $user->hasEnabledTwoFactorAuthentication()
                    : false),
            ],
            'corePanel' => [
                'debug' => (bool) config('app.debug', false),
                'environment' => app()->environment(),
                'isLocal' => app()->environment('local'),
                'name' => $resolve($appName),
                'shortName' => 'CorePanel',
                'version' => $this->version->releaseVersion(),
                'canRegister' => (bool) config('core-panel.auth.registration_enabled', false),
                'settings' => $resolve($settings),
                'uploads' => [
                    'avatar' => $this->uploadProps($avatarMimeTypes, $avatarFormatBadges, (int) config('core-panel.files.avatar.max_upload_size', config('core-panel.files.max_upload_size', 10240))),
                    'logo' => $this->uploadProps($logoMimeTypes, $logoFormatBadges, (int) config('core-panel.files.logo.max_upload_size', 2048)),
                ],
            ],
            'locale' => [
                'current' => $locale['current'] ?? app()->currentLocale(),
                'default' => $locale['default'] ?? config('app.locale'),
                'fallback' => $locale['fallback'] ?? config('app.fallback_locale'),
                'supported' => $locale['supported'] ?? SupportedLocales::codes(),
                'labels' => $locale['labels'] ?? SupportedLocales::labelsFor(SupportedLocales::codes()),
            ],
        ];
    }

    /**
     * Merge host overrides without evaluating lazy props on unrelated partial requests.
     *
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public function merge(array $base, array $overrides): array
    {
        foreach ($overrides as $key => $value) {
            $previous = $base[$key] ?? null;
            if (is_array($value) && $previous instanceof Closure) {
                $base[$key] = function () use ($previous, $value): array {
                    $resolved = app()->call($previous);

                    return is_array($resolved) ? $this->merge($resolved, $value) : $value;
                };
            } elseif (is_array($value) && is_array($previous)) {
                $base[$key] = $this->merge($previous, $value);
            } else {
                $base[$key] = $value;
            }
        }

        return $base;
    }

    /**
     * @param  list<string>  $mimeTypes
     * @param  list<string>  $formatBadges
     * @return array{accept:string,badges:list<string>,formatBadges:list<string>,maxSizeMb:int,mimeTypes:list<string>}
     */
    private function uploadProps(array $mimeTypes, array $formatBadges, int $maxSizeKb): array
    {
        $maxSizeMb = (int) floor($maxSizeKb / 1024);

        return ['accept' => implode(',', $mimeTypes), 'badges' => [...$formatBadges, sprintf('%d MB', $maxSizeMb)], 'formatBadges' => $formatBadges, 'maxSizeMb' => $maxSizeMb, 'mimeTypes' => $mimeTypes];
    }

    /**
     * @param  list<string>  $mimeTypes
     * @return list<string>
     */
    private function formatBadges(array $mimeTypes): array
    {
        return collect($mimeTypes)->map(static fn (string $mimeType): string => match ($mimeType) {
            'image/jpeg' => 'JPG', 'image/png' => 'PNG', 'image/webp' => 'WEBP', 'image/svg+xml' => 'SVG',
            default => strtoupper((string) preg_replace('/^image\//', '', $mimeType)),
        })->unique()->values()->all();
    }
}
