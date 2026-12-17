<?php

declare(strict_types=1);

use CorePanel\Domain\Permission\Actions\ResyncAccessMatrixAction;
use CorePanel\Domain\User\Policies\UserPolicy;
use CorePanel\Models\Concerns\HasCorePanelGroups;
use CorePanel\Models\Form;
use CorePanel\Models\ManagedFile;
use CorePanel\Models\UserGroup;
use CorePanel\Support\Administration\DatabaseBackups\DatabaseBackupSettings;
use CorePanel\Support\UserGroups\GroupPermissionService;
use CorePanel\Tests\FakeUser;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaLibraryServiceProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Spatie\Permission\Traits\HasRoles;

final class ScopedManagementTestUser extends Authenticatable
{
    use HasCorePanelGroups, HasRoles, HasUuids, SoftDeletes;

    protected $table = 'users';

    protected $guarded = [];

    protected string $guard_name = 'web';
}

beforeEach(function (): void {
    if (! corePanelTestbenchDatabaseAvailable()) {
        $this->markTestSkipped('pdo_sqlite is not available in this environment.');
    }

    config(['core-panel.user_model' => FakeUser::class]);
    Gate::policy(FakeUser::class, UserPolicy::class);
    $this->migrateScaffoldDatabase();
    app(PermissionRegistrar::class)->registerPermissions(Gate::getFacadeRoot());
});

function managementAccessUser(string $permission): FakeUser
{
    $user = FakeUser::query()->create([
        'email' => 'management-access@example.test',
        'email_verified_at' => now(),
        'first_name' => 'Access',
        'last_name' => 'Test',
        'password' => 'secret',
    ]);
    $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));

    return $user;
}

it('uses the file creation permission consistently for upload and retains legacy uploads', function (string $ability): void {
    app()->register(MediaLibraryServiceProvider::class);
    Storage::fake('public');
    config([
        'core-panel.files.disk' => 'public',
        'core-panel.files.allowed_mime_types' => ['text/plain'],
    ]);

    Permission::findOrCreate('files.create', 'web');
    $actor = managementAccessUser($ability);
    app(ResyncAccessMatrixAction::class)->execute();
    $this->actingAs($actor)->get(route('core-panel.files.index'), ['X-Inertia' => 'true'])
        ->assertOk()->assertJsonPath('props.canBrowse', false)->assertJsonPath('props.canUpload', true)
        ->assertJsonPath('props.files.data', []);
    $this->actingAs($actor)->post(route('core-panel.files.store'), [
        'file' => UploadedFile::fake()->createWithContent('upload-access.txt', 'Permission check'),
    ])->assertRedirect()->assertSessionHasNoErrors();

    expect(ManagedFile::query()->where('name', 'upload-access.txt')->exists())->toBeTrue();

    $actor->revokePermissionTo($ability);
    $this->post(route('core-panel.files.store'))->assertForbidden();
})->with(['files.create', 'files.upload']);

it('opens the group import and imports with its dedicated permission', function (): void {
    Permission::findOrCreate('user-groups.view', 'web');
    Permission::findOrCreate('user-groups.create', 'web');
    $actor = managementAccessUser('user-groups.import');
    $csv = static fn () => UploadedFile::fake()->createWithContent('groups.csv', 'name,color
Import team,#123456
');

    $this->actingAs($actor)->get(route('core-panel.users.index'), ['X-Inertia' => 'true'])
        ->assertOk()->assertJsonPath('props.availableTabs', ['user_groups']);
    $this->post(route('core-panel.user-groups.preview'), ['file' => $csv()])
        ->assertOk()->assertJsonPath('data.create_count', 1);
    $this->postJson(route('core-panel.user-groups.import'), ['file' => $csv()])
        ->assertOk()->assertJsonPath('success', true);
    expect(UserGroup::query()->where('name', 'Import team')->exists())->toBeTrue();

    $this->post(route('core-panel.user-groups.store'), ['name' => 'Other team', 'color' => '#123456'])
        ->assertForbidden();
});

it('authorizes form export with the specific export permission and form read access', function (): void {
    Permission::findOrCreate('users.view', 'web');
    $actor = managementAccessUser('forms.view');
    $form = Form::query()->create(['name' => 'Test form', 'slug' => 'test-form', 'status' => Form::STATUS_PUBLISHED, 'schema_json' => []]);
    $submissions = route('core-panel.forms.submissions.index', $form);
    $export = route('core-panel.forms.submissions.export', $form);

    $this->actingAs($actor)->get($submissions, ['X-Inertia' => 'true'])
        ->assertOk()->assertJsonPath('props.canExport', false);
    $this->get($export)->assertForbidden();

    $actor->givePermissionTo(Permission::findByName('forms.export-submissions', 'web'));
    expect($actor->can('users.view'))->toBeFalse();
    $this->get($submissions, ['X-Inertia' => 'true'])
        ->assertOk()->assertJsonPath('props.canExport', true);
    $this->get($export)->assertOk()->assertDownload('test-form-submissions.csv');

    $actor->revokePermissionTo('forms.view');
    $this->get($export)->assertForbidden();
});

it('preserves host form read restrictions for CSV exports', function (): void {
    $actor = managementAccessUser('forms.view');
    $actor->givePermissionTo(Permission::findByName('forms.export-submissions', 'web'));
    $form = Form::query()->create(['name' => 'Restricted form', 'slug' => 'restricted-form', 'status' => Form::STATUS_PUBLISHED, 'schema_json' => []]);
    $export = route('core-panel.forms.submissions.export', $form);

    $this->actingAs($actor)->get($export)->assertDownload('restricted-form-submissions.csv');
    Gate::before(static function ($user, string $ability, array $arguments) use ($form): ?Response {
        if (! ($arguments[0] ?? null) instanceof Form || ! $arguments[0]->is($form)) {
            return null;
        }

        return match ($ability) {
            'view' => Response::denyAsNotFound(),
            'exportSubmissions' => Response::allow(),
            default => null,
        };
    });

    $this->get(route('core-panel.forms.submissions.index', $form))->assertNotFound();
    $this->get($export)->assertNotFound();
});

it('checks update, delete and restore permissions for imported existing groups', function (): void {
    $actor = managementAccessUser('user-groups.import');
    $update = Permission::findOrCreate('user-groups.update', 'web');
    $delete = Permission::findOrCreate('user-groups.delete', 'web');
    $group = UserGroup::create(['name' => 'Import fixture', 'color' => '#123456']);
    $file = static fn (?string $deletedAt) => UploadedFile::fake()->createWithContent('groups.csv', implode("\n", [
        'name,color,deleted_at',
        'Import fixture,#654321,'.$deletedAt,
    ]));
    $import = route('core-panel.user-groups.import');
    $deletedAt = '2026-01-01 09:00:00';

    $this->actingAs($actor)->postJson(route('core-panel.user-groups.preview'), ['file' => $file(null)])
        ->assertUnprocessable()->assertJsonValidationErrors('file');
    $this->postJson($import, ['file' => $file(null)])->assertForbidden();
    expect($group->refresh()->color)->toBe('#123456');
    $actor->givePermissionTo($update);
    $this->postJson($import, ['file' => $file(null)])->assertOk();
    expect($group->refresh()->color)->toBe('#654321');

    $this->postJson($import, ['file' => $file($deletedAt)])->assertForbidden();
    expect($group->refresh()->trashed())->toBeFalse();
    $actor->givePermissionTo($delete);
    $this->postJson($import, ['file' => $file($deletedAt)])->assertOk();
    expect($group->refresh()->trashed())->toBeTrue();

    $actor->revokePermissionTo($update);
    $this->postJson($import, ['file' => $file(null)])->assertForbidden();
    expect($group->refresh()->trashed())->toBeTrue();
    $actor->givePermissionTo($update);
    $actor->revokePermissionTo($delete);
    $this->postJson($import, ['file' => $file(null)])->assertOk();
    expect($group->refresh()->trashed())->toBeFalse();
});

it('opens the web user list for an editor while keeping detailed profiles and API listing protected', function (): void {
    Permission::findOrCreate('users.view', 'web');
    $actor = managementAccessUser('users.update');
    $restricted = FakeUser::query()->create([
        'email' => 'uneditable@example.test',
        'first_name' => 'Restricted',
        'last_name' => 'Fixture',
        'password' => 'secret',
    ]);
    Gate::before(static fn ($user, string $ability, array $arguments): ?bool => $ability === 'update'
        && ($arguments[0] ?? null) instanceof FakeUser && $arguments[0]->is($restricted) ? false : null);
    $index = route('core-panel.users.index');

    $this->actingAs($actor)->get($index, ['X-Inertia' => 'true'])
        ->assertOk()->assertJsonPath('props.availableTabs', ['users'])->assertJsonPath('props.users.0.email', $actor->email)
        ->assertJsonPath('props.usersTable.pagination.total', 1)->assertDontSee($restricted->email);
    $this->get(route('core-panel.users.edit', $actor), ['X-Inertia' => 'true'])
        ->assertOk()->assertJsonPath('props.canViewUser', false);
    $this->get(route('core-panel.users.show', $actor))->assertForbidden();
    expect(Gate::forUser($actor)->allows('viewAny', FakeUser::class))->toBeFalse();

    $this->from($index)->put(route('core-panel.users.update', $actor), [
        'email' => $actor->email,
        'first_name' => 'Updated',
        'last_name' => 'Test',
        'status' => 'active',
        'user_group_ids' => [],
    ])->assertRedirect($index)->assertSessionHasNoErrors();
    expect($actor->refresh()->first_name)->toBe('Updated');
});

it('lets update operators open the system update tab and poll status', function (): void {
    config([
        'core-panel.administration.system_updates.enabled' => true,
        'core-panel.administration.system_updates.docker_only' => false,
        'core-panel.administration.system_updates.updater_url' => '',
        'core-panel.administration.system_updates.token' => '',
    ]);
    Permission::findOrCreate('system-updates.view', 'web');
    $actor = managementAccessUser('system-updates.update');

    $this->actingAs($actor)->get(route('core-panel.administration.index'), ['X-Inertia' => 'true'])
        ->assertOk()->assertJsonPath('props.activeTab', 'system-updates');
    $this->getJson(route('core-panel.system-updates.status'))
        ->assertOk()->assertJsonPath('status.configured', false);

    $actor->revokePermissionTo('system-updates.update');
    $actor->givePermissionTo('system-updates.view');
    $this->postJson(route('core-panel.system-updates.update'))->assertForbidden();
});

it('omits restricted user and role records from the management lists', function (): void {
    $actor = managementAccessUser('users.view');
    $actor->givePermissionTo(Permission::findOrCreate('roles.view', 'web'), Permission::findOrCreate('roles.update', 'web'));
    $restrictedUser = FakeUser::query()->create([
        'email' => 'restricted-user@example.test',
        'first_name' => 'Restricted',
        'last_name' => 'Fixture',
        'password' => 'secret',
    ]);
    $allowedRole = Role::findOrCreate('allowed-role-fixture', 'web');
    $restrictedRole = Role::findOrCreate('restricted-role-fixture', 'web');

    Gate::before(static function ($user, string $ability, array $arguments) use ($restrictedUser, $restrictedRole): ?Response {
        $target = $arguments[0] ?? null;

        return $ability === 'view' && (
            $target instanceof FakeUser && $target->is($restrictedUser)
            || $target instanceof Role && $target->is($restrictedRole)
        ) ? Response::denyAsNotFound() : null;
    });

    $headers = ['X-Inertia' => 'true'];
    $this->actingAs($actor)->get(route('core-panel.users.index'), $headers)
        ->assertOk()
        ->assertJsonPath('props.users.0.email', $actor->email)
        ->assertJsonPath('props.assignableUsers.0.email', $actor->email)
        ->assertJsonPath('props.usersTable.pagination.total', 1)
        ->assertJsonPath('props.roles', static fn (array $roles): bool => in_array($allowedRole->name, array_column($roles, 'name'), true)
            && ! in_array($restrictedRole->name, array_column($roles, 'name'), true))
        ->assertDontSee($restrictedUser->email)->assertDontSee($restrictedRole->name);
    $this->get(route('core-panel.roles.matrix'), $headers)
        ->assertOk()->assertSee($allowedRole->name)->assertDontSee($restrictedRole->name)->assertDontSee($restrictedUser->email);
});

it('keeps the object policy in effect when the user list includes soft deleted records', function (): void {
    config(['core-panel.user_model' => ScopedManagementTestUser::class]);
    Gate::policy(ScopedManagementTestUser::class, UserPolicy::class);
    $users = [];
    foreach (['reader', 'allowed-deleted', 'restricted-deleted'] as $name) {
        $users[$name] = ScopedManagementTestUser::query()->create([
            'email' => $name.'@example.test',
            'email_verified_at' => now(),
            'first_name' => $name,
            'last_name' => 'Fixture',
            'password' => 'secret',
        ]);
    }

    $actor = $users['reader'];
    $actor->givePermissionTo(Permission::findOrCreate('users.view', 'web'));
    $users['allowed-deleted']->delete();
    $users['restricted-deleted']->delete();
    $restricted = $users['restricted-deleted'];
    Gate::before(static fn ($user, string $ability, array $arguments): ?bool => $ability === 'view'
        && ($arguments[0] ?? null) instanceof ScopedManagementTestUser && $arguments[0]->is($restricted) ? false : null);

    $this->actingAs($actor)->get(route('core-panel.users.index', ['with_trashed' => true]), ['X-Inertia' => 'true'])
        ->assertOk()->assertJsonPath('props.usersTable.pagination.total', 2)
        ->assertSee($users['allowed-deleted']->email)->assertDontSee($restricted->email)
        ->assertJsonCount(1, 'props.assignableUsers');
});

it('opens backup administration for individual management rights without granting downloads', function (string $ability): void {
    $backupPath = corePanelTestTemporaryPath('backup-management-access');
    File::ensureDirectoryExists($backupPath);
    $filename = 'access-check.dump';
    File::put($backupPath.'/'.$filename, 'synthetic backup fixture');
    config([
        'core-panel.administration.database_backups.enabled' => true,
        'core-panel.administration.database_backups.path' => $backupPath,
        'core-panel.administration.system_updates.enabled' => false,
        'core-panel.horizon.enabled' => false,
    ]);
    Permission::findOrCreate('database-backups.view', 'web');
    Permission::findOrCreate('database-backups.update', 'web');
    $actor = managementAccessUser($ability);
    $settings = app(DatabaseBackupSettings::class);
    $values = array_replace($settings->toArray(), [
        'encryption_code' => 'TEST-ONLY-BACKUP-CODE',
        'retention_count' => 17,
        'retention_mode' => 'count',
    ]);
    $settings->update($values);
    $settingsUrl = route('core-panel.database-backups.settings.update');
    $emergencyUrl = route('core-panel.database-backups.emergency-kit');
    $index = route('core-panel.administration.index');
    $canUpdate = $ability === 'database-backups.update';

    $this->actingAs($actor)->get($index, ['X-Inertia' => 'true'])
        ->assertOk()
        ->assertJsonPath('props.activeTab', 'database-backups')
        ->assertJsonPath('props.databaseBackupsTab.backups.0.name', $filename)
        ->assertJsonPath('props.databaseBackupsTab.routes.download', null)
        ->assertJsonPath('props.databaseBackupsTab.routes.downloadSql', null)
        ->assertJsonPath('props.databaseBackupsTab.routes.settings', $canUpdate ? $settingsUrl : null)
        ->assertJsonPath('props.databaseBackupsTab.routes.emergencyKit', $canUpdate ? $emergencyUrl : null)
        ->assertJsonPath('props.databaseBackupsTab.settings.encryption_code', $canUpdate ? $values['encryption_code'] : '');
    $this->get(route('core-panel.database-backups.download', $filename))->assertForbidden();
    $this->get(route('core-panel.database-backups.download-sql', $filename))->assertForbidden();

    if ($canUpdate) {
        $this->get($emergencyUrl)->assertOk()->assertStreamed();
        $this->from($index)->put($settingsUrl, [...$values, 'retention_count' => 19])
            ->assertRedirect($index)->assertSessionHasNoErrors();
        expect($settings->toArray()['retention_count'])->toBe(19);

        $restricted = ScopedManagementTestUser::query()->create([
            'email' => 'restricted-backup-operator@example.test',
            'email_verified_at' => now(),
            'first_name' => 'Backup',
            'last_name' => 'Operator',
            'password' => 'secret',
        ]);
        $restricted->givePermissionTo('database-backups.view');
        $group = UserGroup::create(['name' => 'Backup operator fixture', 'color' => '#123456']);
        $restricted->userGroups()->attach($group);
        app(GroupPermissionService::class)->sync($group, ['database-backups.update']);
        Gate::before(static fn ($user, string $ability): ?bool => $ability === 'database-backups.update' ? false : null);
        $this->actingAs($restricted)->get($index, ['X-Inertia' => 'true'])->assertOk()
            ->assertJsonPath('props.databaseBackupsTab.settings.encryption_code', '')
            ->assertJsonPath('props.databaseBackupsTab.routes.emergencyKit', null)
            ->assertDontSee($values['encryption_code']);
        $this->get($emergencyUrl)->assertForbidden();
        $this->put($settingsUrl, $values)->assertForbidden();
    } else {
        $this->get($emergencyUrl)->assertForbidden();
        $this->put($settingsUrl, $values)->assertForbidden();
    }
})->with([
    'database-backups.create',
    'database-backups.update',
    'database-backups.restore',
    'database-backups.delete',
]);
