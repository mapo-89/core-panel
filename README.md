<picture>
  <source media="(prefers-color-scheme: dark)" srcset="resources/logo-inverse.svg">
  <img src="resources/logo.svg" alt="Core Panel" width="440">
</picture>

# Laravel CorePanel

[![Latest Stable Version](https://img.shields.io/packagist/v/mapo-89/core-panel.svg)](https://packagist.org/packages/mapo-89/core-panel)
[![License: MIT](https://img.shields.io/badge/license-MIT-green.svg)](./LICENSE.md)
[![Total Downloads](https://img.shields.io/packagist/dt/mapo-89/core-panel.svg)](https://packagist.org/packages/mapo-89/core-panel)
[![PHP](https://img.shields.io/badge/PHP-8.5-777BB4.svg?logo=php&logoColor=white)](https://www.php.net/)
[![Laravel](https://img.shields.io/badge/Laravel-13-FF2D20.svg?logo=laravel&logoColor=white)](https://laravel.com/)
[![GitHub stars](https://img.shields.io/github/stars/mapo-89/core-panel.svg?style=flat)](https://github.com/mapo-89/core-panel/stargazers)
[![Last commit](https://img.shields.io/github/last-commit/mapo-89/core-panel.svg)](https://github.com/mapo-89/core-panel/commits/main)

<a href="https://buymeacoffee.com/mapo"><img src="https://cdn.buymeacoffee.com/buttons/v2/default-yellow.png" alt="Buy Me a Coffee" height="60"></a>

`mapo-89/core-panel` is a Laravel 13 admin package and scaffold built around Inertia v3, Vue 3, PrimeVue, Fortify, Passport, Socialite, Horizon, and Wayfinder.

Node.js 24 and 26 remain supported frontend build environments. The Docker build stage uses Node.js 26; existing hosts can continue using Node.js 24. Existing host engine and package-manager settings are preserved. VueUse 14 and 15 and Node type definitions 25 and 26 are supported; managed updates preserve the host's existing selection.

Existing `typecheck`, incremental checks and Make targets keep their Vue/TypeScript 6 behavior. Native TypeScript 7 is available through `npm run typecheck:native` or `make frontend-typecheck-native`. Run `npm run typecheck:all` for both checks, or `npm run typecheck:all:incremental` for separate native and Vue caches. TypeScript 6 remains the compiler API for Vue and ESLint; the native compiler is installed in the private `scripts/typescript-native` tool package and invoked explicitly to avoid binary-name collisions. CI runs both checks. The managed `tsconfig.native.json` inherits the host configuration and clears options removed in TS7 without changing `tsconfig.json`. Hosts with a non-root `baseUrl` must rebase their aliases before opting into native checks.

CorePanel ships MIT-licensed PrimeVue 4 and PrimeUIX Themes 2. Existing host-provided theme overrides remain configurable and are preserved by managed package updates; their licensing remains the host's responsibility. PrimeVue 5 and Themes 3 are not added to the distributed dependency baseline.

> Read-only split repository: this package repository is automatically synchronized from `mapo-89/core-panel-monorepo`.
> Do not open pull requests or make direct changes here. All development happens in the monorepo.

The package is split into:

- `mapo-89/core-panel`
- optional `mapo-89/core-panel-tenancy`

The core package stays tenancy-neutral. Tenant-aware behavior lives in the tenancy addon.

## Stack

- PHP 8.5; PHP 8.6 for production (Docker production defaults to PHP 8.6; development and test builds default to PHP 8.5 until the Pest 4 toolchain supports PHP 8.6)
- Laravel 13
- Inertia v3
- Vue 3
- Tailwind CSS v4
- PrimeVue
- Fortify
- Passport
- Socialite
- Horizon
- PostgreSQL or MySQL
- Redis
- Wayfinder

## Install

Existing Laravel app:

```bash
composer require mapo-89/core-panel
php artisan core-panel:install
```

Fresh Laravel app:

```bash
composer create-project laravel/laravel core-panel-app
cd core-panel-app
composer require mapo-89/core-panel
php artisan core-panel:install
```

New installations do not require any additional vendor-first migration:

- `core-panel:install` already configures the host so CorePanel frontend building blocks are loaded from `vendor` by default
- `resources/css/app.css` already contains the required Tailwind `@source` entries for `vendor/mapo-89/core-panel/resources/js`
- only publish `components` or `theme` if the host application really needs to own and customize those files locally

CorePanel also registers the short alias:

```bash
php artisan core:install
```

## Microsoft access token refresh

Resolve tokens before Microsoft Graph requests using the shared package service:

```php
$result = app(\CorePanel\Support\Socialite\MicrosoftAccessTokenResolver::class)
    ->forUser($user);

if ($result['token'] !== null) {
    // Use this token for the next Graph request.
}
```

`forUser()` accepts the configured authenticatable user; `forAccount()` accepts a `SocialAccount`. Both return `token` (nullable), `message` and `scopes`. Scopes decoded from an access token are informational, not an authorization check; opaque tokens return an empty scope list. The profile test email uses this resolver automatically. Other host integrations must call it explicitly; refresh is demand-driven and does not extend the Laravel session.

The resolver uses Microsoft credentials from authentication settings with `services.microsoft` fallbacks, scopes from `core-panel.auth.socialite.providers.microsoft.scopes`, and HTTP options from `services.microsoft.guzzle`. Request `offline_access` during authorization to obtain a refresh token. Host-specific Graph permissions remain host configuration; this change adds or removes no scopes.

Rotated tokens are saved before checking Graph availability. Responses without a new refresh token retain the previous token. Temporary transport or Graph failures report unavailability instead of requiring reconnection. Unreadable encrypted credentials report that reconnection is required without deleting the linked account. An explicit same-user Microsoft reconnect replaces the credentials and drops an unreadable retained refresh token if no new refresh token is provided. Failure logs contain only sanitized phase/status/error codes. PostgreSQL timestamp writes include the timezone offset so runtime timezone changes do not shift expiry. Existing incorrect expiry values are not rewritten retroactively; a subsequent successful refresh replaces them.

After adopting a package release containing this service, hosts can replace their local resolver and redundant token persistence overrides with the package implementation. Keep application-specific scopes and integration behavior in the host.

The PostgreSQL regression suite is opt-in: set `CORE_PANEL_TEST_PGSQL_DATABASE`, `CORE_PANEL_TEST_PGSQL_HOST`, `CORE_PANEL_TEST_PGSQL_PORT`, `CORE_PANEL_TEST_PGSQL_USERNAME` and `CORE_PANEL_TEST_PGSQL_PASSWORD` for a dedicated test database, then run `vendor/bin/pest packages/core-panel/tests/Feature/MicrosoftTokenPostgresTimezoneTest.php` from the monorepo. It uses transaction-local temporary tables and verifies consecutive refreshes across timezone and daylight-saving changes.

## Shared performance options

Hosts can opt into lazy shared props without changing the Inertia response shape:

```php
$corePanel = app(\CorePanel\Support\Inertia\CorePanelSharedProps::class);
$shared = $corePanel->merge(
    $corePanel->forRequest($request, lazy: true),
    $hostOverrides,
);
```

The generated Inertia middleware uses lazy props and preserves nested host settings. Use the merge helper instead of a raw recursive array replacement when combining lazy props with host overrides. Existing callers of `forRequest($request)` retain the eager API; preferences and permissions are resolved per request, not cached between users.

For resource-constrained Horizon deployments, set `HORIZON_FAIR_WORKER=true`. The generated Horizon configuration uses a single worker named `core-panel-fair` with non-blocking Redis and no auto-balancing. It polls queues round-robin, including normal pause/resume support. Existing custom Horizon configurations must set the supervisor's `workersName` to `core-panel-fair`, use the `redis` connection with `block_for=null`, and configure `balance=false` and their desired worker count explicitly. Defaults remain unchanged when disabled. If the Redis connection is incompatible, CorePanel logs a warning for console processes and leaves standard worker polling active instead of failing application or scheduler startup.

Spread recurring host tasks using `CorePanel\Support\Scheduling\SchedulePhase::minutes(5, 2)` as the cron expression for minutes 02, 07, 12, and so on. `HORIZON_SNAPSHOT_MINUTE_OFFSET=2` changes only the five-minute Horizon snapshot timing. Offsets from 0 through 4 are valid for the snapshot. Invalid values log a warning and fall back to the standard cadence; per-minute backup and update tasks are unaffected. The production and Portainer scaffolds forward both Horizon environment options.

Apps with derived avatar collections can configure `core-panel.files.avatar.dependent_collections`, for example `['mail_avatars']`. Successful avatar replacement removes unchanged older derivatives while retaining freshly generated media records; removal clears the configured dependent collections. Do not include unrelated file collections. Use the shared `MediaService::replaceCollectionFile()`, `replaceCollectionFromUrl()`, `importAvatarIfMissing()` and `removeAvatar()` methods for custom host avatar endpoints. Avatar mutations lock the owner record and defer removal of affected media files until the database commit. A failed listener or surrounding transaction rolls back the media rows, reverses file-name changes (including conversions), and discards new files. File-name collisions or changes to a protected media disk or directory must be resolved in a separate operation.

## Generic OpenID Connect login

CorePanel ships a provider-neutral `oidc` Socialite driver. It uses OpenID Connect Discovery and has been validated against authentik. The same provider appears in the login page and the profile connection list; the existing account-linking and optional master-provider flow apply unchanged.

Configure the OIDC application at the identity provider with this redirect URI (replace the domain with the public application URL):

```text
https://panel.example.com/auth/oidc/callback
```

Then configure the host `.env`:

```dotenv
SOCIAL_OIDC_ENABLED=true
OIDC_ISSUER=https://authentik.example.com/application/o/core-panel/
OIDC_CLIENT_ID=your-client-id
OIDC_CLIENT_SECRET=your-client-secret
# Optional; defaults to /auth/oidc/callback and is normalized to APP_URL at runtime.
OIDC_REDIRECT_URI=/auth/oidc/callback
```

`OIDC_ISSUER` must be the exact issuer advertised by the discovery document at `/.well-known/openid-configuration`. For authentik this is normally the application's OpenID Connect issuer URL, not just the base authentik URL.

The default claim mapping is compatible with standard OIDC UserInfo responses:

```dotenv
OIDC_CLAIM_ID=sub
OIDC_CLAIM_EMAIL=email
OIDC_CLAIM_NAME=name
OIDC_CLAIM_NICKNAME=preferred_username
OIDC_CLAIM_AVATAR=picture
```

Change these names only when the provider exposes different claims. The ID claim must be stable and unique for the issuer. An email is required for automatic user matching and creation; if email delivery is unreliable, do not select OIDC as the master provider.

The same configuration is available at runtime in **Settings → Authentication**. Enable “OpenID Connect login” after entering issuer and client credentials. To make OIDC authoritative for email updates during account linking, select `oidc` as the master social provider; otherwise leave the master-provider setting empty.

## Timestamp Conversion

If an existing PostgreSQL installation still contains legacy `timestamp without time zone` columns from before the `timestampTz()` switch, CorePanel ships a one-time conversion command:

```bash
php artisan core-panel:convert-timestamps-tz --dry-run
php artisan core-panel:convert-timestamps-tz --force
```

The command interprets legacy values in the configured source timezone and converts them directly to `timestamptz` instants without depending on the PostgreSQL session timezone.

Default source timezone:

- legacy timezone: `Europe/Berlin`

Override them in the host application if needed:

```php
// config/core-panel.php
'database' => [
    'timestamp_tz_conversion' => [
        'legacy_timezone' => env('CORE_PANEL_TIMESTAMP_LEGACY_TIMEZONE', 'Europe/Berlin'),
    ],
],
```

### Add Project-Specific Tables

CorePanel only knows its own package tables by default. Host applications can explicitly extend the conversion lists for project-specific tables in `config/core-panel.php`:

```php
// config/core-panel.php
'database' => [
    'timestamp_tz_conversion' => [
        'datasets' => [
            'central' => [
                'projects' => ['created_at', 'updated_at', 'deleted_at'],
                'appointments' => ['scheduled_for', 'cancelled_at', 'created_at', 'updated_at'],
            ],
        ],
    ],
],
```

Available datasets:

- `central` for the main application database
- `tenancy` for tenancy metadata tables when the addon is installed
- `tenant` for tenant application databases when the addon is installed

Use the same structure for each dataset: table name => list of timestamp columns to convert.

## PWA

CorePanel can now scaffold the host application for Progressive Web App support via `erag/laravel-pwa`.

### What CorePanel Sets Up

For new installs, `core-panel:install` scaffolds the PWA host files automatically.

For existing installs, update the host scaffolds once:

```bash
php artisan core-panel:update --force
```

This brings the following host files into place when they are missing or managed by the CorePanel scaffold manifest:

- `bootstrap/providers.php`
- `config/pwa.php`
- `public/manifest.json`
- `public/offline.html`
- `public/sw.js`
- `public/logo.png`

CorePanel also renders the package Inertia root view with:

- `@PwaHead` inside `<head>`
- `@RegisterServiceWorkerScript` before `</body>`

### What You Should Adjust In The Host App

After installation or update, review these host-specific values:

- set the correct public app name and URL in `.env`, especially `APP_NAME` and `APP_URL`
- review `config/pwa.php` and adjust `name`, `short_name`, `description`, `theme_color`, and `background_color`
- replace `public/logo.png` with the real app icon in at least `512x512`
- if the install prompt should not be shown globally, set `'install-button' => false` in `config/pwa.php`

### What You Should Verify

- PWA features require HTTPS in real environments; service workers will not work correctly without it
- if you use `config:cache`, rebuild the cache after changing `config/pwa.php`
- after changing `config/pwa.php`, regenerate the browser-facing manifest with `php artisan erag:update-manifest` so updated names, colors, icons, and prompts reach `public/manifest.json`
- make sure the deployed `public/` directory contains `manifest.json`, `sw.js`, `offline.html`, and the final `logo.png`
- if the host app had its own custom `bootstrap/providers.php`, merge the `EragLaravelPwa\EragLaravelPwaServiceProvider::class` entry intentionally instead of overwriting unrelated providers

Typical rollout after enabling PWA support in an existing app:

```bash
composer update mapo-89/core-panel
php artisan core-panel:update --force
php artisan erag:update-manifest
php artisan optimize:clear
npm run build
```

### Optional Host Customization

The scaffold gives you a working baseline, but most applications should still make a few deliberate host decisions:

- replace the default offline page in `public/offline.html` with project-specific branding and support text
- expand `public/manifest.json` icons or screenshots if the target platforms require more than the default single icon
- rerun `php artisan erag:update-manifest` whenever `config/pwa.php` or the referenced icon assets change
- if the host application already has its own PWA strategy or service worker, consolidate that logic instead of keeping two competing implementations

## Upgrade To The Unified Docker Application Image

New Docker installations use PostgreSQL 19 and PostgreSQL 19 client tools. Existing Compose scaffolds retain their configured PostgreSQL image on updates. Upgrade existing database volumes separately using PostgreSQL’s supported major-version migration process; changing the image alone is not a database migration.

This one-time upgrade is required when an existing installation still uses separate PHP-FPM and Nginx images. Afterwards, `app`, `horizon`, and `scheduler` run from the same application image. The former `nginx` service is removed, while PostgreSQL, Redis, and `system-updater` remain separate services.

### 1. Prepare A Maintenance Window And Backups

Plan for a short interruption while the containers are replaced. Back up at least the database, persistent storage directory, `.env`, and the Compose files currently in use. Example for PostgreSQL:

```bash
docker compose --env-file .env \
  -f docker-compose.prod.yml \
  -f docker-compose.registry.yml \
  exec -T postgres sh -lc 'pg_dump -U "$POSTGRES_USER" "$POSTGRES_DB"' \
  > core-panel-before-upgrade.sql
```

Record the currently deployed image tags or digests as well so that a rollback remains possible.

### 2. Update The Package And Managed Scaffolds

Update CorePanel and then publish the new Docker and Compose structure:

```bash
composer update mapo-89/core-panel
php artisan core-panel:update --force --no-interaction
```

With the tenancy addon installed:

```bash
composer update mapo-89/core-panel mapo-89/core-panel-tenancy
php artisan core-panel:update --force --with-addon-updates --no-interaction
```

`core-panel:update` stores backups of replaced managed files in `.core-panel-backups/`. Review the diff afterwards and deliberately merge any project-specific customizations into the new files. Unmanaged host files are not overwritten without an existing scaffold baseline.

### 3. Migrate The Image Variables

Replace the previous `PHP_IMAGE` and `NGINX_IMAGE` variables in `.env`, Portainer, or the relevant deployment configuration with one unified application image:

```dotenv
APP_IMAGE=registry.example.com/core-panel/app:1.6.0
UPDATER_IMAGE=registry.example.com/core-panel/system-updater:1.6.0
SYSTEM_UPDATER_RUNTIME_SERVICES=app,horizon,scheduler
```

Remove obsolete values for `PHP_IMAGE`, `NGINX_IMAGE`, and `PHP_UPSTREAM`. `UPDATER_IMAGE` remains separate because the system updater is not part of the application image.

For a registry deployment, the updater must use both Compose files:

```dotenv
SYSTEM_UPDATER_COMPOSE_FILES=docker-compose.prod.yml,docker-compose.registry.yml
```

Portainer can continue to use automatic detection for `SYSTEM_UPDATER_COMPOSE_FILES`. Make sure that `APP_IMAGE` and `UPDATER_IMAGE` are configured as stack variables.

### 4. Render The New Compose Configuration

The configuration must render successfully and must no longer contain an `nginx` service:

```bash
docker compose --env-file .env \
  -f docker-compose.prod.yml \
  -f docker-compose.registry.yml \
  config > /dev/null

docker compose --env-file .env \
  -f docker-compose.prod.yml \
  -f docker-compose.registry.yml \
  config --services
```

The service list must contain `app`, `horizon`, `scheduler`, and `system-updater`, but no separate `nginx` service. `app`, `horizon`, and `scheduler` must all resolve to the same `APP_IMAGE` value.

When `SYSTEM_UPDATER_SELF_UPDATE_ENABLED=true`, a detached, temporary Compose helper replaces the updater after updating the application services. It uses the same service configuration and mounts, publishes no service ports, and is removed automatically. The update remains pending until the replacement runs the expected image and its authenticated `/status` endpoint responds. Completion or failure is correlated with the original update attempt, including across updater restarts. Helper execution is limited to three minutes; a lost helper is detected through the existing heartbeat timeout.

`php artisan core-panel:update --force` delivers the corrected `updater/main.go` through the versioned scaffold mechanism, backing up an existing managed file. Customized files without a scaffold baseline remain protected even with `--force`; merge this change into those files manually. Rebuild the updater image afterwards. For the first upgrade from an updater with an unreliable self-replacement implementation, install the image externally through Compose or Portainer. Keep the updater state volume mounted. Hosts with custom multi-file updater implementations must reconcile their overrides before rebuilding to avoid duplicate Go definitions; do not combine a host-specific helper file with CorePanel's helper already included in `main.go`.

### 5. Pull The Images And Replace The Stack

Pull the new images first without changing the running containers:

```bash
docker compose --env-file .env \
  -f docker-compose.prod.yml \
  -f docker-compose.registry.yml \
  pull app horizon scheduler system-updater
```

Start the updated stack afterwards. `--remove-orphans` removes the old Nginx container, which is no longer defined:

```bash
docker compose --env-file .env \
  -f docker-compose.prod.yml \
  -f docker-compose.registry.yml \
  up -d --remove-orphans
```

Only `app` receives `RUN_MIGRATIONS=true` by default. Horizon and Scheduler therefore do not run migrations in parallel.

For Portainer, redeploy the updated stack using `docker-compose.portainer.yml` instead. The reverse proxy must then target port `8080` on the `app` service directly; a target named `nginx` no longer exists.

### 6. Verify The Upgrade

Run the following checks immediately after the replacement:

```bash
docker compose --env-file .env \
  -f docker-compose.prod.yml \
  -f docker-compose.registry.yml \
  ps

curl --fail --show-error http://127.0.0.1:8000/healthcheck

docker compose --env-file .env \
  -f docker-compose.prod.yml \
  -f docker-compose.registry.yml \
  exec app php artisan migrate:status

docker compose --env-file .env \
  -f docker-compose.prod.yml \
  -f docker-compose.registry.yml \
  exec app php artisan horizon:status
```

Also verify a normal Laravel page, an asset under `/build/assets/`, uploads or the storage link, and the external reverse proxy. `app`, `horizon`, and `scheduler` must be healthy and use the same image or digest.

### 7. Future Image Upgrades

For later releases, update `APP_IMAGE` and `UPDATER_IMAGE` to the new tags or digests, then repeat the render, pull, start, and verification steps. Separate PHP and Nginx tags are no longer required.

For a rollback, restore the backed-up Compose and `.env` files together with the previously recorded image tags, then start the previous Compose configuration again. Restore the database only if the upgrade ran migrations that are not backward compatible.

## Update

CorePanel is designed vendor-first where Laravel supports it:

- package config is loaded by default and only needs publishing when the host app wants to override it
- translations and Blade views are loaded from the package first and can be overridden through the normal Laravel vendor paths when needed
- `core-panel:update` keeps frontend overlays vendor-first by default and only refreshes host scaffolds plus explicit opt-in overrides

### User group permissions

Under Users → User groups, open a group's permissions using the shield action. Selected permissions are added to the effective permissions of all active group members. Role and direct user grants remain independent; removing a group or its permission revokes only that group's contribution. Managing group permissions requires both group update access and role-management access (roles.update). Changing memberships of groups with assigned permissions also requires role-management access. Imports never import permission grants.

Group grants apply to Laravel Gate / can(), CorePanel policies and middleware, and the effective permission list shared with the frontend. Consumers using Spatie's direct hasPermissionTo() method can use Laravel's can() or CorePanel's GroupPermissionService in addition to the existing direct check. The separate pivot is migrated in the active database (including tenant databases); Spatie's optional teams mode is not combined with CorePanel groups.

### Permission 7 And 8 Compatibility

CorePanel supports `spatie/laravel-permission:^7.3 || ^8.3.2`; the workspace lockfile retains version 7. Existing installations can keep their version 7 models and contracts. Hosts with customized role/permission model signatures should declare a direct `spatie/laravel-permission:^7.3` requirement to keep that dependency on version 7 during broad Composer updates. To opt into version 8, use `^8.3.2` and adapt custom `findByName()` and `findOrCreate()` signatures to `BackedEnum|string`. Both lines run the full package tests in CI; existing permission tables need no blanket data migration.

### Upgrading To 1.6.0 (Breaking)

Version 1.6.0 changes ownership boundaries between the package and host application and introduces an explicit breaking migration path.

CorePanel now owns the default implementations for:

- presence middleware and CorePanel Inertia shared props
- OpenAPI declarations and package scan paths
- backup, system-update, and Horizon schedules
- Fortify actions, Fortify registration, and Horizon authorization
- reusable user-model behavior while the concrete `App\Models\User` remains host-owned
- generated Wayfinder routes and package domain migrations

Host applications continue to own composition and deployment concerns such as `bootstrap/app.php`, the concrete user model, host routes and Inertia props, frontend entrypoints, environment files, database configuration, and Docker or Compose files. Package behavior can still be replaced through the documented configuration, contracts, middleware bridge, gates, and host props.

Back up the application and database before the one-time upgrade, then run:

```bash
composer update mapo-89/core-panel
php artisan core-panel:update --force --breaking-changes
npm install
php artisan wayfinder:generate --no-interaction
npm run build
php artisan optimize:clear
```

If the Tenancy addon is installed, update both packages and their managed scaffolds in one run:

```bash
composer update mapo-89/core-panel mapo-89/core-panel-tenancy
php artisan core-panel:update --force --breaking-changes --with-addon-updates
npm install
php artisan wayfinder:generate --no-interaction
npm run build
php artisan optimize:clear
```

CorePanel domain migrations are loaded from `vendor/mapo-89/core-panel/database/migrations`; central Tenancy migrations come from the addon package. The host retains its users, cache, jobs, and application-specific migrations. Existing migration ledger entries remain valid because basenames are unchanged. The updater backs up and removes only recognized unchanged or managed baselines. Customized migrations and obsolete scaffolds are preserved as conflicts for manual reconciliation, and a preserved tenant migration wins over a package migration with the same basename.

Review `.core-panel-backups/` and the update output before deployment. Verify login and registration, password and profile flows, Socialite, Horizon, schedules, Swagger generation, the frontend build, and tenant creation where applicable. The `--breaking-changes` option is only needed for the 1.6.0 ownership transition; normal later updates continue to use the standard commands below.

### What To Watch For In Existing Installations

If the application previously published CorePanel frontend directories such as `resources/js/components`, `resources/js/layouts`, `resources/js/composables`, `resources/js/plugins`, `resources/js/support`, `resources/js/types`, `resources/js/assets`, or `resources/js/theme/core-panel`, you have two options:

- if you want to keep the local overrides, leave them in place and do not force the migration
- if you want to move back to vendor-first wherever possible, run `php artisan core-panel:update` once

The default frontend migration is intentionally conservative:

- unchanged published CorePanel frontend files are removed from the host and resolved directly from `vendor` again
- locally modified published files stay in place
- with `--force`, even locally modified published files are removed after a backup so the vendor files take over again
- rebuild the frontend afterwards, at minimum with `npm run build` or `npm run dev`

### What To Watch For In Future Updates

Once an application has been migrated to vendor-first, the normal update flow becomes:

- update the package through Composer
- run `php artisan core-panel:update --force`
- rebuild the frontend

If you later publish `components` or `theme` again, the next `core-panel:update` will try to migrate those overlays back to vendor-first automatically.

Refresh published CorePanel assets after upgrading the package:

```bash
composer update mapo-89/core-panel
php artisan core-panel:update --force
```

If you want to migrate previously published CorePanel frontend overlays back to vendor assets, run:

```bash
php artisan core-panel:update
```

Use `--force` only when you intentionally want to remove local overlay changes after creating a backup.

If you also have optional addons installed:

```bash
composer update mapo-89/core-panel mapo-89/core-panel-tenancy
php artisan core-panel:update --force --with-addon-updates
```

For normal in-place updates, the command also runs outstanding migrations automatically after refreshing the published assets.
If you use `--base-path` to target a different application directory, migrations are skipped and must be run manually in that target application.
The update flow also synchronizes `.env` from `.env.example` in a template-first way: the `.env.example` structure is reused, existing values for known keys are preserved, new keys are added, and keys no longer present in `.env.example` are removed. Before an existing `.env` is rewritten, its previous contents are copied to `.env.backup`.
If your application owns the frontend version metadata itself, set `"managed_by_application": true` in `config/app-version.json`. In that case, `core-panel:update` will leave that file untouched, including `--force` updates.

If you want to run the environment synchronization on its own:

```bash
php artisan core-panel:env:sync
```

Use this when you want to refresh `.env` against the current `.env.example` without running the full package update.
If a `.env` already exists, the command writes its previous contents to `.env.backup` before applying the synchronized result.
Pass `--replace-template-values` only if existing values for template-managed keys should also be replaced by the current template defaults.

Typical update runbook for an existing installation:

```bash
composer update mapo-89/core-panel
php artisan core-panel:update --force
npm install
npm run build
php artisan optimize:clear
```

If the tenancy addon is installed, prefer:

```bash
composer update mapo-89/core-panel mapo-89/core-panel-tenancy
php artisan core-panel:update --force --with-addon-updates
```

If generated assets such as `resources/js/actions`, `resources/js/routes`, `resources/js/wayfinder`, `public/build`, or `public/hot` were previously committed, remove them from the Git index once after adopting the new `.gitignore`:

```bash
git rm -r --cached -- resources/js/actions resources/js/routes resources/js/wayfinder public/build public/hot
```

The installer now asks for:

- `APP_URL`
- database driver: `pgsql` or `mysql`
- database host / port / name / user / password
- test database name
- default locale
- fallback locale
- whether an initial admin user should be created
- whether migrations and seeders should run
- whether frontend dependencies should be installed and built
- whether the tenancy addon should be installed

If tenancy is enabled, it also asks for:

- central domain

The default central domain is derived from the host part of `APP_URL`.

Defaults:

- API auth: `passport`
- light mode by default
- PrimeVue theme always included
- Horizon always enabled
- social login disabled until configured

## Local Package Development

For local development with a path repository:

```bash
composer create-project laravel/laravel core-panel-app
cd core-panel-app
composer config repositories.core-panel '{"type":"path","url":"/home/manue/projects/packages/core-panel/packages/core-panel","options":{"symlink":true,"versions":{"mapo-89/core-panel":"dev-main"}}}'
composer require mapo-89/core-panel:dev-main
php artisan core-panel:install
```

If you are developing from the monorepo and want the addon too, register both path repositories:

```bash
composer config repositories.core-panel '{"type":"path","url":"/home/manue/projects/packages/core-panel/packages/core-panel","options":{"symlink":true,"versions":{"mapo-89/core-panel":"dev-main"}}}'
composer config repositories.core-panel-tenancy '{"type":"path","url":"/home/manue/projects/packages/core-panel/packages/core-panel-tenancy","options":{"symlink":true,"versions":{"mapo-89/core-panel-tenancy":"dev-main"}}}'
```

If tenancy is enabled during install and the addon exists as a sibling package, the installer can add the local addon dependency automatically.

Non-interactive example:

```bash
php artisan core-panel:install \
  --no-interaction \
  --app-url=https://core-panel-app.test \
  --db-connection=pgsql \
  --db-host=127.0.0.1 \
  --db-port=5432 \
  --db-database=core_panel \
  --db-username=core_panel \
  --db-password=core_panel \
  --db-database-test=core_panel_test \
  --default-locale=de \
  --fallback-locale=en \
  --create-admin=true \
  --admin-name="Admin User" \
  --admin-email=admin@example.test \
  --admin-password=secret \
  --run-migrations=true \
  --run-seeders=true \
  --install-frontend=false \
  --install-tenancy=true \
  --central-domain=core-panel-app.test \
  --sync-environment=true
```

If you keep the default PostgreSQL installer values, the PostgreSQL user `core_panel` with password `core_panel` must already exist before running the install command.

Example:

```bash
psql postgres
CREATE ROLE core_panel WITH LOGIN PASSWORD 'core_panel' CREATEDB;
CREATE DATABASE core_panel OWNER core_panel;
CREATE DATABASE core_panel_test OWNER core_panel;
\q
```

## Publish Commands

Publish only the parts the host application really needs to own:

- `config`: optional local overrides for `config/core-panel.php` and `config/core-panel-access.php`
- `lang`: optional overrides in `lang/vendor/core-panel`
- `views`: optional Blade overrides in `resources/views/vendor/core-panel`
- `components` and `theme`: mutable frontend overlays when the host app needs to customize shipped UI building blocks
- `stubs`: internal generator stubs for advanced customization

Normal package usage does not require publishing `lang` or `views`, because both are resolved vendor-first by Laravel.
Published `components` and `theme` overrides can be migrated back to package assets later with `php artisan core-panel:update`.
Bei Neuinstallationen solltest du `components` und `theme` nach Möglichkeit gar nicht publishen. Solange der Host keine lokalen Änderungen an diesen Bausteinen braucht, ist vendor-first der vorgesehene Standard.

```bash
php artisan core-panel:publish --tag=config
php artisan core-panel:publish --tag=lang
php artisan core-panel:publish --tag=components
php artisan core-panel:publish --tag=theme
php artisan core-panel:publish --tag=stubs
php artisan core-panel:publish --tag=views
```

## License

CorePanel is released under the [MIT license](./LICENSE.md).

## Operational notifications

Settings → Notifications configures Gotify and email independently. Email uses the server configured under Settings → Email, or the environment’s Laravel mail transport until SMTP settings have been saved. Gotify application tokens are encrypted at rest and never returned to the settings form; an empty token keeps the saved value. Test actions use saved settings and queue real deliveries. The last ten delivery statuses are shown in settings.

Applications publish a notification through the shared service:

```php
app(\CorePanel\Support\Notifications\OperationsNotifier::class)->send(
    incidentKey: 'installation:17:update-batch:'.$batchId.':failed',
    title: 'Installation 17: update failed',
    message: 'Multiscrape could not be updated. Check the installation.',
    level: 'error', // info, warning, error
    url: route('installations.show', 17),
);
```

Use a stable incident key for repeated reports of the same occurrence and a new key for a later occurrence. Each enabled channel gets its own delivery and retry lifecycle. Messages must contain no credentials. Payloads are encrypted in `core_panel_notification_deliveries`; only record IDs enter the encrypted queue jobs. Run migrations after upgrading, keep the default queue worker and scheduler active, and keep `retry_after` above the job timeout of 30 seconds. The scheduler requeues abandoned pending deliveries after 15 minutes; failed deliveries are not automatically revived. Provider errors are sanitized before logging. Delivery is at least once: an interruption immediately after a provider accepts a message can still produce a duplicate on retry.

Domain-specific failures must be reported by the host application through this service. Monitoring a stopped scheduler or worker needs an independent external check; this notification queue cannot monitor its own outage reliably.

### SMTP server configuration

Settings → Email configures a custom SMTP host, port, STARTTLS (required), implicit TLS or an unencrypted relay, optional authentication and the sender address/name. Saved SMTP settings automatically override the environment’s mail configuration without an activation switch. Until SMTP settings have been saved, the environment’s mail configuration remains in effect. Passwords are encrypted in the private `mail_server` settings group; blank input retains the previous value, while clearing explicitly overrides an environment password. The UI never receives the password.

The runtime configuration applies to HTTP requests and queue jobs, including authentication emails and operational notifications. Cached mailers are discarded when entering and leaving a context, and the previous mail configuration is restored after successful or failed jobs. Long-running workers read the current server settings for each job. Applications that send mail directly from a custom console command can wrap that operation with `app(\CorePanel\Support\Mail\RuntimeMailSettings::class)->run(fn () => /* send mail */);`.

A test email can be queued to an explicit recipient independently of the operational email channel. It uses the saved SMTP configuration; its delivery status appears in the Email tab. Queue jobs contain no SMTP credentials. Saving settings does not send mail automatically.

### Personal notifications

Users can configure login and operational notifications separately in their profile.
The header bell lists the latest 30 personal notifications and supports marking
individual entries or all entries as read. The global notification settings
control availability of in-app and email delivery; Gotify remains a shared
operational destination, not a personal inbox. Successful sign-ins are already
connected to the personal notification service. Applications may send targeted
operational notifications using
`app(\CorePanel\Support\Notifications\OperationsNotifier::class)->sendToUser($user, $title, $message)`.
Existing global operational notifications retain their configured destinations.
Personal email is queued to the user's current email address; preferences and
channel availability are checked again before sending. The inbox and preferences
are stored on the active application database (including tenant databases).
