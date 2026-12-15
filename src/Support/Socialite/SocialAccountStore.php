<?php

declare(strict_types=1);

namespace CorePanel\Support\Socialite;

use CorePanel\Models\SocialAccount;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Stringable;

class SocialAccountStore
{
    public function deleteForUser(Authenticatable $user, string $provider): ?SocialAccount
    {
        $account = SocialAccount::query()
            ->where('provider', $provider)
            ->where('user_id', (string) $user->getAuthIdentifier())
            ->first();

        if ($account instanceof SocialAccount) {
            $account->delete();
        }

        return $account;
    }

    public function findByProviderUser(string $provider, string $providerUserId): ?SocialAccount
    {
        return SocialAccount::query()
            ->where('provider', $provider)
            ->where('provider_user_id', $providerUserId)
            ->first();
    }

    /**
     * @return EloquentCollection<int, SocialAccount>
     */
    public function forUser(Authenticatable $user): EloquentCollection
    {
        return SocialAccount::query()
            ->where('user_id', (string) $user->getAuthIdentifier())
            ->orderBy('provider')
            ->get();
    }

    public function forUserAndProvider(Authenticatable $user, string $provider): ?SocialAccount
    {
        return SocialAccount::query()
            ->where('provider', $provider)
            ->where('user_id', (string) $user->getAuthIdentifier())
            ->first();
    }

    public function resolveUser(SocialAccount $account): ?Authenticatable
    {
        $user = $account->user()->first();

        return $user instanceof Authenticatable ? $user : null;
    }

    public function upsertForUser(Authenticatable $user, string $provider, mixed $providerUser): SocialAccount
    {
        return $this->upsertForUserWithAttributes($user, $provider, [
            'avatar_url' => $this->avatarUrlFromProviderUser($providerUser),
            'expires_in' => isset($providerUser->expiresIn) && is_numeric($providerUser->expiresIn)
                ? (int) $providerUser->expiresIn
                : null,
            'provider_email' => $providerUser->getEmail(),
            'provider_user_id' => (string) $providerUser->getId(),
            'refresh_token' => $providerUser->refreshToken ?? null,
            'token' => $providerUser->token ?? null,
        ]);
    }

    /**
     * @param  array{
     *     avatar_url?: ?string,
     *     expires_in?: ?int,
     *     provider_email?: ?string,
     *     provider_user_id: string,
     *     refresh_token?: ?string,
     *     token?: ?string
     * }  $attributes
     */
    public function upsertForUserWithAttributes(Authenticatable $user, string $provider, array $attributes): SocialAccount
    {
        if (! $user instanceof Model) {
            throw new \InvalidArgumentException('The configured user must be an Eloquent model.');
        }

        $values = [
            'avatar_url' => $attributes['avatar_url'] ?? null,
            'expires_at' => isset($attributes['expires_in'])
                ? now('UTC')->addSeconds($attributes['expires_in'])->setTimezone(date_default_timezone_get())
                : null,
            'provider_email' => $attributes['provider_email'] ?? null,
            'token_encrypted' => $attributes['token'] ?? null,
            'user_id' => (string) $user->getKey(),
        ];
        $refreshToken = $attributes['refresh_token'] ?? null;

        if (is_string($refreshToken) && trim($refreshToken) !== '') {
            $values['refresh_token_encrypted'] = $refreshToken;
        }

        /** @var SocialAccount $account */
        $account = SocialAccount::query()->firstOrCreate(
            [
                'provider' => $provider,
                'provider_user_id' => $attributes['provider_user_id'],
            ],
            $values,
        );

        if (! $account->wasRecentlyCreated) {
            if ($account->getAttribute('user_id') !== (string) $user->getKey() && ! array_key_exists('refresh_token_encrypted', $values)) {
                $values['refresh_token_encrypted'] = null;
            }

            if ($provider === 'microsoft') {
                $original = $account->getAttributes();
                $unreadable = [];
                foreach (['token_encrypted', 'refresh_token_encrypted'] as $field) {
                    try {
                        $account->getAttribute($field);
                    } catch (DecryptException) {
                        $unreadable[] = $field;
                        $values[$field] ??= null;
                        unset($original[$field]);
                    }
                }

                if ($unreadable !== []) {
                    // An unreadable encrypted original cannot participate in Eloquent's
                    // dirty comparison. Omitting it forces the replacement (including null)
                    // to be written without mutating the persisted account beforehand.
                    $account->setRawAttributes($original, true);
                }
            }

            $account->fill($values)->save();
        }

        return $account;
    }

    public function avatarUrlFromProviderUser(mixed $providerUser): ?string
    {
        if (! is_object($providerUser) || ! method_exists($providerUser, 'getAvatar')) {
            return null;
        }

        $avatar = $providerUser->getAvatar();

        if (is_string($avatar)) {
            $normalizedAvatar = trim($avatar);

            return $normalizedAvatar !== '' ? $normalizedAvatar : null;
        }

        if ($avatar instanceof Stringable) {
            $normalizedAvatar = trim((string) $avatar);

            return $normalizedAvatar !== '' ? $normalizedAvatar : null;
        }

        return null;
    }
}
