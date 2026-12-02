<?php

declare(strict_types=1);

use CorePanel\Domain\User\Actions\AssignUserGroupsAction;
use CorePanel\Models\Concerns\HasCorePanelGroups;
use CorePanel\Models\UserGroup;
use CorePanel\Support\Permissions\PermissionService;
use CorePanel\Support\UserGroups\GroupPermissionService;
use CorePanel\Support\Users\UserModelManager;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Spatie\Permission\Traits\HasRoles;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class GroupPermissionTestUser extends Authenticatable
{
    use HasCorePanelGroups, HasRoles, HasUuids;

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

it('allows group permission assignment and clearing only with both management permissions', function (): void {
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
