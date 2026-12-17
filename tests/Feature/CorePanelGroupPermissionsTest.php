<?php

declare(strict_types=1);

use CorePanel\Domain\User\Actions\AssignUserGroupsAction;
use CorePanel\Models\Concerns\DeterminesCorePanelAdministrationAccess;
use CorePanel\Models\Concerns\HasCorePanelGroups;
use CorePanel\Models\UserGroup;
use CorePanel\Support\Permissions\CorePanelAccess;
use CorePanel\Support\Permissions\CorePanelPermissions;
use CorePanel\Support\Permissions\PermissionService;
use CorePanel\Support\Settings\SettingsRepository;
use CorePanel\Support\UserGroups\GroupPermissionService;
use CorePanel\Support\Users\UserModelManager;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Spatie\Permission\Traits\HasRoles;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class GroupPermissionTestUser extends Authenticatable
{
    use DeterminesCorePanelAdministrationAccess, HasCorePanelGroups, HasRoles, HasUuids;

    protected $table = 'users';

    protected $guarded = [];

    protected string $guard_name = 'web';
}

beforeEach(function (): void {
    if (! corePanelTestbenchDatabaseAvailable()) {
        $this->markTestSkipped('pdo_sqlite is not available.');
    }
    config(['core-panel.user_model' => GroupPermissionTestUser::class, 'auth.providers.users.model' => GroupPermissionTestUser::class]);
    $this->migrateScaffoldDatabase();
    // Testbench does not load the Spatie permission provider by default.
    app(PermissionRegistrar::class)->registerPermissions(Gate::getFacadeRoot());
});

function groupPermissionUser(string $email): GroupPermissionTestUser
{
    return GroupPermissionTestUser::query()->create(['email' => $email, 'first_name' => 'Group', 'last_name' => 'Member', 'password' => 'secret', 'email_verified_at' => now()]);
}

it('adds group grants to effective permissions and revokes only the removed contribution', function (): void {
    $permission = Permission::findOrCreate('users.view', 'web');
    $direct = Permission::findOrCreate('users.update', 'web');
    $member = groupPermissionUser('group-member@example.test');
    $member->givePermissionTo($direct);
    $group = UserGroup::create(['name' => 'Support', 'color' => '#123456']);
    $other = UserGroup::create(['name' => 'Other', 'color' => '#123456']);
    $member->userGroups()->attach([$group->id, $other->id]);
    $grants = app(GroupPermissionService::class);

    expect($member->can('users.view'))->toBeFalse();
    $grants->sync($group, [$permission->name]);
    $grants->sync($other, [$permission->name]);
    expect($member->can('users.view'))->toBeTrue()
        ->and(app(PermissionService::class)->userHasAssignedPermission($member, 'users.view'))->toBeTrue()
        ->and(app(UserModelManager::class)->permissionNames($member))->toContain('users.view', 'users.update');
    $grants->sync($group, []);
    expect($member->can('users.view'))->toBeTrue();
    $member->userGroups()->detach($other->id);
    expect($member->can('users.view'))->toBeFalse()
        ->and($member->can('users.update'))->toBeTrue();
    $grants->sync($group, [$permission->name]);
    $group->delete();
    expect($member->can('users.view'))->toBeFalse();
});

it('opens and edits user groups through an inherited update grant without exposing users or permission assignment', function (): void {
    Permission::findOrCreate('user-groups.view', 'web');
    Permission::findOrCreate('user-groups.update', 'web');
    Permission::findOrCreate('users.view', 'web');
    $actor = groupPermissionUser('group-editor@example.test');
    $target = groupPermissionUser('unlisted-user@example.test');
    $group = UserGroup::create(['name' => 'Support', 'color' => '#123456']);
    $actor->userGroups()->attach($group);
    $grants = app(GroupPermissionService::class);
    $grants->sync($group, ['user-groups.update']);
    expect(app(UserModelManager::class)->permissionNames($actor))->toContain('user-groups.view', 'user-groups.update');

    $this->actingAs($actor)->get(route('core-panel.user-groups.index'))
        ->assertRedirectToRoute('core-panel.users.index', ['tab' => 'user_groups']);

    $this->get(route('core-panel.users.index', ['tab' => 'users']), ['X-Inertia' => 'true'])
        ->assertOk()
        ->assertJsonPath('props.activeTab', 'user_groups')
        ->assertJsonPath('props.availableTabs', ['user_groups'])
        ->assertJsonPath('props.userGroups.0.name', 'Support')
        ->assertJsonPath('props.users', [])
        ->assertJsonPath('props.usersTable.pagination.total', 0)
        ->assertJsonPath('props.assignableUsers', [])
        ->assertJsonPath('props.userGroupOptions', [])
        ->assertJsonPath('props.groupPermissionOptions', []);
    $this->get(route('core-panel.users.show', $target->id))->assertForbidden();
    $this->put(route('core-panel.user-groups.update', $group->id), [
        'name' => 'Operations',
        'color' => '#123456',
    ])->assertRedirect();
    expect($group->refresh()->name)->toBe('Operations');
    $this->put(route('core-panel.user-groups.permissions.update', $group->id), ['permissions' => ['users.view']])
        ->assertForbidden();

    $grants->sync($group, ['user-groups.view']);
    $this->get(route('core-panel.users.index'), ['X-Inertia' => 'true'])->assertOk();
    $this->put(route('core-panel.user-groups.update', $group->id), [
        'name' => 'Forbidden',
        'color' => '#123456',
    ])->assertForbidden();

    $grants->sync($group, []);
    $this->get(route('core-panel.users.index'))->assertForbidden();
});

it('includes the group view prerequisite in effective permissions from roles and direct grants', function (bool $viaRole): void {
    $update = Permission::findOrCreate('user-groups.update', 'web');
    Permission::findOrCreate('user-groups.view', 'web');
    $actor = groupPermissionUser('group-editor@example.test');
    if ($viaRole) {
        $role = Role::findOrCreate('group-editor', 'web');
        $role->givePermissionTo($update);
        $actor->assignRole($role);
    } else {
        $actor->givePermissionTo($update);
    }

    expect($actor->can('user-groups.view'))->toBeTrue()
        ->and(app(UserModelManager::class)->permissionNames($actor))->toContain('user-groups.view', 'user-groups.update');
})->with([true, false]);

it('opens only the roles tab when a user group grants role editing', function (): void {
    Permission::findOrCreate('roles.view', 'web');
    Permission::findOrCreate('roles.update', 'web');
    $actor = groupPermissionUser('role-editor-group-member@example.test');
    $group = UserGroup::create(['name' => 'Role editors', 'color' => '#123456']);
    $actor->userGroups()->attach($group);
    app(GroupPermissionService::class)->sync($group, ['roles.update']);

    expect(app(UserModelManager::class)->permissionNames($actor))->toContain('roles.view', 'roles.update');

    $this->actingAs($actor)->get(route('core-panel.users.index'), ['X-Inertia' => 'true'])
        ->assertOk()
        ->assertJsonPath('props.availableTabs', ['roles'])
        ->assertJsonPath('props.activeTab', 'roles');
});

it('honors host vetoes before deriving read access from an edit grant', function (): void {
    $actor = groupPermissionUser('restricted-roles-editor@example.test');
    $actor->givePermissionTo(Permission::findOrCreate('roles.update', 'web'));
    Permission::findOrCreate('roles.view', 'web');

    expect($actor->can('roles.view'))->toBeTrue();
    Gate::before(static fn ($user, string $ability): ?bool => $ability === 'roles.view' ? false : null);

    expect($actor->can('roles.view'))->toBeFalse()
        ->and(app(UserModelManager::class)->permissionNames($actor))->not->toContain('roles.view');
});

it('keeps rights from a different guard out of the web navigation payload', function (): void {
    $actor = groupPermissionUser('api-roles-editor@example.test');
    $apiAbility = Permission::findOrCreate('roles.update', 'api');
    $actor->permissions()->attach($apiAbility);
    Permission::findOrCreate('roles.view', 'web');

    $navigationPermissions = app(UserModelManager::class)->permissionNames($actor);
    expect($actor->can('roles.view'))->toBeFalse()
        ->and($navigationPermissions)->not->toContain('roles.update')
        ->and($navigationPermissions)->not->toContain('roles.view');
});

it('honors the configured user guard when checking an existing super-admin role', function (): void {
    $actor = groupPermissionUser('api-super-admin@example.test');
    $actor->roles()->attach(Role::findOrCreate('super-admin', 'api'));
    Permission::findOrCreate('roles.update', 'web');
    $permissions = app(PermissionService::class);

    expect($actor->isSuperAdmin())->toBeFalse()
        ->and(app(UserModelManager::class)->modelIsSuperAdmin($actor))->toBeFalse()
        ->and($permissions->userHas($actor, 'roles.update'))->toBeFalse();

    $actor->assignRole(Role::findOrCreate('super-admin', 'web'));
    expect($actor->isSuperAdmin())->toBeTrue()
        ->and($permissions->userHas($actor, 'roles.update'))->toBeTrue();
});

it('opens settings with group editing rights while protecting existing client secrets', function (): void {
    Permission::findOrCreate('settings.view', 'web');
    Permission::findOrCreate('settings.update', 'web');
    $actor = groupPermissionUser('settings-editor@example.test');
    $group = UserGroup::create(['name' => 'Settings editors', 'color' => '#123456']);
    $actor->userGroups()->attach($group);
    $grants = app(GroupPermissionService::class);
    $grants->sync($group, ['settings.update']);
    $settings = app(SettingsRepository::class);
    $settings->set('auth', 'github_client_secret', 'existing-github-test-secret', 'text', false);
    $settings->set('auth', 'microsoft_client_secret', 'existing-microsoft-test-secret', 'text', false);

    $url = route('core-panel.settings.index', ['tab' => 'auth']);
    $update = route('core-panel.settings.update', ['group' => 'auth']);
    $headers = ['X-Inertia' => 'true'];

    expect($actor->can('settings.view'))->toBeFalse();
    $this->actingAs($actor);
    $response = $this->get($url, $headers)
        ->assertOk()
        ->assertJsonPath('props.currentGroup', 'auth')
        ->assertDontSee('existing-github-test-secret')
        ->assertDontSee('existing-microsoft-test-secret');

    $auth = collect($response->json('props.groups'))->firstWhere('key', 'auth');
    $values = collect($auth['fields'])->mapWithKeys(fn (array $field): array => [$field['key'] => ['value' => $field['value']]])->all();
    expect($values['github_client_secret']['value'])->toBeNull();
    unset($values['microsoft_client_secret']);
    $values['github_client_id']['value'] = 'updated-test-client-id';
    $values['google_client_secret']['value'] = 'replacement-google-test-secret';

    $this->put($update, ['values' => $values])->assertRedirect($url);
    expect($settings->get('auth', 'github_client_id'))->toBe('updated-test-client-id')
        ->and($settings->get('auth', 'github_client_secret'))->toBe('existing-github-test-secret')
        ->and($settings->get('auth', 'microsoft_client_secret'))->toBe('existing-microsoft-test-secret')
        ->and($settings->get('auth', 'google_client_secret'))->toBe('replacement-google-test-secret');
    $this->get($url, $headers)->assertOk()->assertDontSee('replacement-google-test-secret');

    $grants->sync($group, ['settings.view']);
    $this->get($url, $headers)->assertOk()->assertSee('existing-github-test-secret');
    $this->put($update, ['values' => $values])->assertForbidden();

    $grants->sync($group, []);
    $this->get($url, $headers)->assertForbidden();
});

it('does not apply group grants to another guard or a model policy and rejects invalid permissions', function (): void {
    Permission::findOrCreate('users.view', 'web');
    $member = groupPermissionUser('guard-member@example.test');
    $group = UserGroup::create(['name' => 'Support', 'color' => '#123456']);
    $member->userGroups()->attach($group);
    $grants = app(GroupPermissionService::class);
    $grants->sync($group, ['users.view']);
    expect($grants->allows($member, 'users.view', 'api'))->toBeFalse();
    Gate::define('users.view', fn ($user, $model) => false);
    expect($member->can('users.view', $group))->toBeFalse();
    expect(fn () => $grants->sync($group, ['unknown.permission']))->toThrow(ValidationException::class);
    expect($grants->namesForUser($member))->toContain('users.view');
});

it('requires role management for assigning or removing memberships of permission-bearing groups', function (): void {
    Permission::findOrCreate('users.view', 'web');
    $managerPermission = Permission::findOrCreate('roles.update', 'web');
    $actor = groupPermissionUser('group-manager@example.test');
    $member = groupPermissionUser('target-member@example.test');
    $privileged = UserGroup::create(['name' => 'Privileged', 'color' => '#123456']);
    $ordinary = UserGroup::create(['name' => 'Ordinary', 'color' => '#123456']);
    app(GroupPermissionService::class)->sync($privileged, ['users.view']);
    $action = app(AssignUserGroupsAction::class);

    $action->execute($member, [$ordinary->id], $actor);
    expect(fn () => $action->execute($member, [$ordinary->id, $privileged->id], $actor))->toThrow(HttpException::class);
    $actor->givePermissionTo($managerPermission);
    $action->execute($member, [$ordinary->id, $privileged->id], $actor);
    $actor->revokePermissionTo($managerPermission);
    expect(fn () => $action->execute($member, [$ordinary->id], $actor))->toThrow(HttpException::class);
    expect($member->can('users.view'))->toBeTrue();
});

it('preserves full group permission management for actors who can edit groups and roles', function (): void {
    $actor = groupPermissionUser('permission-admin@example.test');
    $group = UserGroup::create(['name' => 'Support', 'color' => '#123456']);
    $groupUpdate = Permission::findOrCreate('user-groups.update', 'web');
    $rolesUpdate = Permission::findOrCreate('roles.update', 'web');
    Permission::findOrCreate('users.view', 'web');
    $actor->givePermissionTo($groupUpdate);

    $this->actingAs($actor)->put(route('core-panel.user-groups.permissions.update', $group->id), ['permissions' => ['users.view']])->assertForbidden();
    $actor->givePermissionTo($rolesUpdate);
    $this->put(route('core-panel.user-groups.permissions.update', $group->id), ['permissions' => ['users.view']])->assertRedirect();
    expect(app(GroupPermissionService::class)->namesByGroup([$group->id])[(string) $group->id])->toBe(['users.view']);
    $this->put(route('core-panel.user-groups.permissions.update', $group->id), ['permissions' => []])->assertRedirect();
    expect(app(GroupPermissionService::class)->namesByGroup([$group->id]))->toBe([]);
});

it('honors host restrictions on the group being edited in the permission matrix', function (bool $delegated): void {
    $actor = groupPermissionUser('scoped-permission-editor@example.test');
    $restricted = UserGroup::create(['name' => 'Restricted', 'color' => '#123456']);
    $allowed = UserGroup::create(['name' => 'Allowed', 'color' => '#123456']);
    $grant = Permission::findOrCreate('activity-logs.view', 'web');
    $abilities = $delegated ? [CorePanelPermissions::MANAGE_USER_GROUP_PERMISSIONS] : ['user-groups.update', 'roles.update'];
    $actor->givePermissionTo($grant);
    foreach ($abilities as $ability) {
        $actor->givePermissionTo(Permission::findOrCreate($ability, 'web'));
    }

    $restrictedAbility = $delegated ? 'view' : 'update';
    Gate::before(static function ($user, string $ability, array $arguments) use ($restricted, $restrictedAbility): ?bool {
        return $ability === $restrictedAbility && ($arguments[0] ?? null) instanceof UserGroup && $arguments[0]->is($restricted)
            ? false
            : null;
    });

    $this->actingAs($actor)->get(route('core-panel.users.index', ['tab' => 'user_groups']), ['X-Inertia' => 'true'])
        ->assertOk()
        ->assertJsonPath('props.userGroups.0.id', (string) $allowed->getKey())
        ->assertJsonPath('props.userGroups.0.canManagePermissions', true)
        ->assertJsonPath('props.userGroups.0.canUpdate', ! $delegated)
        ->assertJsonCount($delegated ? 1 : 2, 'props.userGroups');
    if (! $delegated) {
        $this->get(route('core-panel.users.index', ['tab' => 'user_groups']), ['X-Inertia' => 'true'])
            ->assertJsonPath('props.userGroups.1.id', (string) $restricted->getKey())
            ->assertJsonPath('props.userGroups.1.canUpdate', false)
            ->assertJsonPath('props.userGroups.1.canManagePermissions', false);
    }

    $this->put(route('core-panel.user-groups.permissions.update', $restricted), ['permissions' => [$grant->name]])
        ->assertForbidden();
    $this->put(route('core-panel.user-groups.permissions.update', $allowed), ['permissions' => [$grant->name]])
        ->assertRedirect();
    expect(app(GroupPermissionService::class)->namesByGroup([$restricted->getKey(), $allowed->getKey()]))
        ->toBe([$allowed->getKey() => [$grant->name]]);
})->with(['full editor' => [false], 'delegated editor' => [true]]);

it('delegates group permission edits without granting group edits or broader permissions', function (): void {
    $actor = groupPermissionUser('delegated-group-admin@example.test');
    $group = UserGroup::create(['name' => 'Support', 'color' => '#123456']);
    $other = UserGroup::create(['name' => 'Other', 'color' => '#123456']);
    $managers = UserGroup::create(['name' => 'Managers', 'color' => '#123456']);
    $manage = CorePanelPermissions::MANAGE_USER_GROUP_PERMISSIONS;
    Permission::findOrCreate('user-groups.view', 'web');
    Permission::findOrCreate('user-groups.update', 'web');
    $grant = Permission::findOrCreate('activity-logs.view', 'web');
    Permission::findOrCreate('roles.update', 'web');
    $actor->givePermissionTo($grant);
    $actor->userGroups()->attach($managers);
    $grants = app(GroupPermissionService::class);
    $grants->sync($managers, [$manage]);
    $grants->sync($group, ['roles.update']);

    $access = app(CorePanelAccess::class);
    expect($access->managedPermissions())->toContain($manage)
        ->and($access->permissionLabel($manage, 'de'))->toBe('Benutzergruppen - Berechtigungen verwalten')
        ->and(app(UserModelManager::class)->permissionNames($actor))->toContain('user-groups.view');

    $this->actingAs($actor)->get(route('core-panel.users.index'), ['X-Inertia' => 'true'])
        ->assertOk()
        ->assertJsonPath('props.activeTab', 'user_groups')
        ->assertJsonPath('props.groupPermissionOptions', fn (array $options): bool => array_column($options, 'name') === [
            'activity-logs.view',
            'user-groups.view',
        ]);

    $this->put(route('core-panel.user-groups.update', $group->id), [
        'name' => 'Operations',
        'color' => '#123456',
    ])->assertForbidden();

    $this->put(route('core-panel.user-groups.permissions.update', $other->id), ['permissions' => ['roles.update']])
        ->assertForbidden();
    $this->put(route('core-panel.user-groups.permissions.update', $other->id), ['permissions' => [$manage]])
        ->assertForbidden();
    $this->putJson(route('core-panel.user-groups.permissions.update', $other->id), ['permissions' => ['unknown.permission']])
        ->assertUnprocessable();
    $this->put(route('core-panel.user-groups.permissions.update', $group->id), ['permissions' => ['activity-logs.view']])
        ->assertRedirect();
    expect($grants->namesByGroup([$group->id])[(string) $group->id])->toEqualCanonicalizing(['activity-logs.view', 'roles.update']);

    $this->put(route('core-panel.user-groups.permissions.update', $group->id), ['permissions' => []])
        ->assertRedirect();
    expect($grants->namesByGroup([$group->id])[(string) $group->id])->toBe(['roles.update']);

    $grants->sync($managers, []);
    $this->put(route('core-panel.user-groups.permissions.update', $group->id), ['permissions' => ['activity-logs.view']])
        ->assertForbidden();
});

it('uses a bounded existence query for individual group permission checks', function (): void {
    Permission::findOrCreate('users.view', 'web');
    Permission::findOrCreate('users.update', 'web');
    $member = groupPermissionUser('query-member@example.test');
    $group = UserGroup::create(['name' => 'Support', 'color' => '#123456']);
    $member->userGroups()->attach($group);
    $grants = app(GroupPermissionService::class);
    $grants->sync($group, ['users.view', 'users.update']);
    $connection = $group->getConnection();
    $connection->flushQueryLog();
    $connection->enableQueryLog();
    try {
        expect($grants->allows($member, 'users.view'))->toBeTrue();
        $queries = collect($connection->getQueryLog())->filter(fn (array $entry): bool => str_contains(strtolower($entry['query']), 'select exists') && str_contains($entry['query'], 'user_group_permissions') && str_contains(strtolower($entry['query']), 'join'));
        expect($queries)->toHaveCount(1)
            ->and(count($connection->getQueryLog()))->toBeLessThanOrEqual(2);
    } finally {
        $connection->disableQueryLog();
        $connection->flushQueryLog();
    }
    $grants->sync($group, ['users.update']);
    expect($grants->allows($member, 'users.view'))->toBeFalse()
        ->and($grants->allows($member, 'users.update'))->toBeTrue();
});
