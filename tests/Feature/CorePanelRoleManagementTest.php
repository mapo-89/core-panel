<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use CorePanel\Tests\FakeUser;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Contracts\Role as RoleContract;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

enum CorePanelPermissionUpgradeName: string
{
    case Manager = 'enum-manager';
    case ManageUsers = 'enum-users.manage';
}

beforeEach(function (): void {
    if (! corePanelTestbenchDatabaseAvailable()) {
        $this->markTestSkipped('pdo_sqlite is not available in this environment.');
    }

    $this->migrateScaffoldDatabase();

    Gate::before(static fn (...$arguments): bool => true);
});

it('supports backed enum lookups for roles and permissions', function (): void {
    if (version_compare(InstalledVersions::getVersion('spatie/laravel-permission') ?? '0', '8.0.0', '<')) {
        $this->markTestSkipped('BackedEnum model lookups are an optional Permission 8 contract.');
    }

    $role = Role::findOrCreate(CorePanelPermissionUpgradeName::Manager, 'web');
    $permission = Permission::findOrCreate(CorePanelPermissionUpgradeName::ManageUsers, 'web');

    $role->givePermissionTo($permission);

    expect(Role::findByName(CorePanelPermissionUpgradeName::Manager, 'web')->is($role))->toBeTrue()
        ->and(Permission::findByName(CorePanelPermissionUpgradeName::ManageUsers, 'web')->getKey())->toBe($permission->getKey())
        ->and($role->hasPermissionTo($permission))->toBeTrue();
});

it('retains string-signature custom role models on Permission 7', function (): void {
    if (version_compare(InstalledVersions::getVersion('spatie/laravel-permission') ?? '0', '8.0.0', '>=')) {
        $this->markTestSkipped('Legacy string overrides belong to the supported Permission 7 line.');
    }

    $model = new class extends Role
    {
        public static function findByName(string $name, ?string $guardName = null): RoleContract
        {
            return parent::findByName($name, $guardName);
        }

        public static function findOrCreate(string $name, ?string $guardName = null): RoleContract
        {
            return parent::findOrCreate($name, $guardName);
        }
    };

    $role = $model::findOrCreate('legacy-host-role', 'web');

    expect($model::findByName('legacy-host-role', 'web')->getKey())->toBe($role->getKey());
});

it('provides complete resource and ability labels to the role matrix', function (): void {
    config()->set('core-panel.user_model', FakeUser::class);
    config()->set('core-panel-access.display_names.resources', [
        'reports.internal' => ['en' => 'Reports - Internal'],
        'reports.external' => ['en' => 'Reports - External'],
    ]);
    config()->set('core-panel-access.display_names.abilities', [
        'review.external' => ['en' => 'Review - External'],
    ]);
    $user = FakeUser::query()->create([
        'email' => 'role-matrix-labels@example.test',
        'first_name' => 'Role',
        'last_name' => 'Manager',
        'password' => Hash::make('secret-password'),
    ]);
    Permission::findOrCreate('reports.internal.review.external', 'web');
    Permission::findOrCreate('reports.external.review.external', 'web');

    $response = $this->actingAs($user)
        ->get(route('core-panel.roles.index'), ['X-Inertia' => 'true'])
        ->assertOk();
    $permissions = collect($response->json('props.permissions'))->keyBy('name');

    expect($permissions->get('reports.internal.review.external'))->toMatchArray([
        'resource' => 'reports.internal',
        'resourceLabel' => 'Reports - Internal',
        'ability' => 'review.external',
        'abilityLabel' => 'Review - External',
        'label' => 'Reports - Internal - Review - External',
    ])->and($permissions->get('reports.external.review.external'))->toMatchArray([
        'resource' => 'reports.external',
        'resourceLabel' => 'Reports - External',
        'ability' => 'review.external',
        'abilityLabel' => 'Review - External',
        'label' => 'Reports - External - Review - External',
    ]);
});

it('syncs selected permissions when storing a role', function (): void {
    $user = FakeUser::query()->create([
        'email' => 'roles-store@example.test',
        'first_name' => 'Role',
        'last_name' => 'Manager',
        'password' => Hash::make('secret-password'),
    ]);

    Permission::findOrCreate('users.view', 'web');
    Permission::findOrCreate('users.update', 'web');

    $response = $this
        ->actingAs($user)
        ->from(route('core-panel.roles.index'))
        ->post(route('core-panel.roles.store'), [
            'name' => 'auditor',
            'guard_name' => 'web',
            'permissions' => ['users.view', 'users.update'],
        ]);

    $response
        ->assertRedirect(route('core-panel.roles.index'))
        ->assertSessionHas('status', trans('core-panel::page-roles.roles.created'));

    $role = Role::query()
        ->where('name', 'auditor')
        ->with('permissions')
        ->firstOrFail();

    expect($role->permissions->pluck('name')->all())
        ->toBe(['users.view', 'users.update']);
});

it('rolls back role metadata when a selected permission no longer exists', function (): void {
    $user = FakeUser::query()->create([
        'email' => 'role-edit@example.test',
        'first_name' => 'Role',
        'last_name' => 'Editor',
        'password' => Hash::make('secret-password'),
    ]);
    $role = Role::findOrCreate('auditor-before', 'web');
    $permission = Permission::findOrCreate('users.view', 'web');
    $role->givePermissionTo($permission);

    $this->actingAs($user)->putJson(route('core-panel.roles.update', $role), [
        'name' => 'auditor-after',
        'permissions' => ['users.view', 'removed.fixture'],
    ])->assertUnprocessable()->assertJsonValidationErrors('permissions');

    expect($role->refresh()->name)->toBe('auditor-before')
        ->and($role->permissions->pluck('name')->all())->toBe(['users.view']);
    $this->putJson(route('core-panel.roles.update', $role), [
        'name' => 'super-admin',
        'guard_name' => 'api',
        'permissions' => [],
    ])->assertForbidden();
    expect($role->refresh()->name)->toBe('auditor-before');
});

it('redirects newly created roles into the matrix when requested by the create dialog flow', function (): void {
    $user = FakeUser::query()->create([
        'email' => 'roles-store-matrix@example.test',
        'first_name' => 'Role',
        'last_name' => 'Creator',
        'password' => Hash::make('secret-password'),
    ]);

    $response = $this
        ->actingAs($user)
        ->from(route('core-panel.roles.index'))
        ->post(route('core-panel.roles.store'), [
            'name' => 'reviewer',
            'guard_name' => 'web',
            'redirect_to_matrix' => true,
        ]);

    $role = Role::query()
        ->where('name', 'reviewer')
        ->firstOrFail();

    $response
        ->assertRedirect(route('core-panel.roles.matrix', [
            'role' => $role->getKey(),
        ]))
        ->assertSessionHas('status', trans('core-panel::page-roles.roles.created'));
});

it('syncs an empty permission list when updating a role without selections', function (): void {
    $user = FakeUser::query()->create([
        'email' => 'roles-update@example.test',
        'first_name' => 'Role',
        'last_name' => 'Editor',
        'password' => Hash::make('secret-password'),
    ]);

    $role = Role::query()->create([
        'name' => 'auditor',
        'guard_name' => 'web',
    ]);

    Permission::findOrCreate('users.view', 'web');
    $role->givePermissionTo('users.view');

    $response = $this
        ->actingAs($user)
        ->from(route('core-panel.roles.index'))
        ->put(route('core-panel.roles.update', $role->getKey()), [
            'name' => 'reviewer',
            'guard_name' => 'web',
            'permissions' => [],
        ]);

    $response
        ->assertRedirect(route('core-panel.roles.index'))
        ->assertSessionHas('status', trans('core-panel::page-roles.roles.updated'));

    $role->refresh()->load('permissions');

    expect($role->getAttribute('name'))->toBe('reviewer')
        ->and($role->permissions)->toHaveCount(0);
});

it('saves permission changes from the roles overview without changing the role name', function (): void {
    $user = FakeUser::query()->create([
        'email' => 'roles-dialog@example.test',
        'first_name' => 'Role',
        'last_name' => 'Editor',
        'password' => Hash::make('secret-password'),
    ]);
    $role = Role::findOrCreate('matrix-auditor', 'web');
    Permission::findOrCreate('users.view', 'web');
    Permission::findOrCreate('users.update', 'web');
    $role->givePermissionTo('users.view');

    $this->actingAs($user)
        ->from(route('core-panel.roles.index'))
        ->post(route('core-panel.roles.permissions.sync', $role->getKey()), [
            'permissions' => ['users.update'],
        ])
        ->assertRedirect(route('core-panel.roles.index'))
        ->assertSessionHas('status', trans('core-panel::page-roles.roles.permissions_updated'));

    $role->refresh()->load('permissions');

    expect($role->getAttribute('name'))->toBe('matrix-auditor')
        ->and($role->permissions->pluck('name')->all())->toBe(['users.update']);
});

it('resolves nested role and permission translation keys for status flashes', function (): void {
    app()->setLocale('en');

    expect(trans('page-roles.permissions.created'))->toBe('Permission created.')
        ->and(trans('page-roles.permissions.updated'))->toBe('Permission updated.')
        ->and(trans('page-roles.permissions.deleted'))->toBe('Permission deleted.')
        ->and(trans('page-roles.permissions.users.view'))->toBe('View users')
        ->and(trans('page-roles.roles.created'))->toBe('Role created.')
        ->and(trans('page-roles.roles.permissions_updated'))->toBe('Role permissions updated.')
        ->and(trans('page-roles.roles.resynced'))->toBe('Managed roles and permissions synchronized.');

    app()->setLocale('de');

    expect(trans('page-roles.permissions.created'))->toBe('Berechtigung erstellt.')
        ->and(trans('page-roles.permissions.updated'))->toBe('Berechtigung aktualisiert.')
        ->and(trans('page-roles.permissions.deleted'))->toBe('Berechtigung gelöscht.')
        ->and(trans('page-roles.permissions.users.view'))->toBe('Benutzer anzeigen')
        ->and(trans('page-roles.roles.created'))->toBe('Rolle erstellt.')
        ->and(trans('page-roles.roles.permissions_updated'))->toBe('Rollenberechtigungen aktualisiert.')
        ->and(trans('page-roles.roles.resynced'))->toBe('Verwaltete Rollen und Berechtigungen synchronisiert.');
});
