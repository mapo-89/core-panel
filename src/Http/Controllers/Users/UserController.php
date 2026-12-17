<?php

declare(strict_types=1);

namespace CorePanel\Http\Controllers\Users;

use CorePanel\Domain\Permission\DTOs\PermissionData;
use CorePanel\Domain\Permission\DTOs\RoleData;
use CorePanel\Domain\User\Actions\CreateUserAction;
use CorePanel\Domain\User\Actions\DeleteUserAction;
use CorePanel\Domain\User\Actions\SendUserInvitationAction;
use CorePanel\Http\Requests\StoreUserRequest;
use CorePanel\Http\Resources\UserResource;
use CorePanel\Support\ActivityLog\ActivityLogService;
use CorePanel\Support\Locale\SupportedLocales;
use CorePanel\Support\Permissions\CorePanelAccess;
use CorePanel\Support\Permissions\CorePanelPermissions;
use CorePanel\Support\Permissions\PermissionService;
use CorePanel\Support\Query\AllowedQuery;
use CorePanel\Support\Query\QueryBuilderAdapter;
use CorePanel\Support\Settings\SettingsRepository;
use CorePanel\Support\TableBuilder\PageSize;
use CorePanel\Support\UserGroups\GroupPermissionService;
use CorePanel\Support\UserGroups\UserGroupModelManager;
use CorePanel\Support\Users\UserModelManager;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

final class UserController extends Controller
{
    public function __construct(
        private readonly UserModelManager $users,
        private readonly PermissionService $permissions,
        private readonly CorePanelAccess $access,
        private readonly QueryBuilderAdapter $queries,
        private readonly UserGroupModelManager $userGroups,
        private readonly SettingsRepository $settings,
        private readonly CreateUserAction $createUser,
        private readonly DeleteUserAction $deleteUser,
        private readonly SendUserInvitationAction $sendUserInvitation,
        private readonly ActivityLogService $activityLog,
    ) {}

    public function index(Request $request): Response
    {
        $actor = $request->user();
        abort_if($actor === null, 403);

        $userModel = $this->users->modelClass();
        $canReadDirectory = $this->permissions->userHas($actor, 'users.view') && Gate::allows('viewAny', $userModel);
        $canViewUsers = $canReadDirectory
            || ($this->permissions->userHas($actor, 'users.update') && Gate::allows('viewManagement', $userModel));
        $canViewUserGroupTab = $this->permissions->userHas($actor, 'user-groups.view')
            && Gate::allows('viewAny', $this->userGroups->modelClass());
        $canViewRoleTab = $this->permissions->userHas($actor, 'roles.view')
            && Gate::allows('viewAny', $this->permissions->roleModelClass());
        $availableTabs = array_values(array_filter([
            $canViewUsers ? 'users' : null,
            $canViewUserGroupTab ? 'user_groups' : null,
            $canViewRoleTab ? 'roles' : null,
        ]));
        abort_if($availableTabs === [], 403);

        $requestedTab = (string) $request->query('tab', 'users');
        $activeTab = in_array($requestedTab, $availableTabs, true)
            ? $requestedTab
            : $availableTabs[0];

        $statusFilter = trim((string) $request->query('status', ''));
        $roleFilter = trim((string) $request->query('role', ''));
        $userGroupFilter = trim((string) $request->query('user_group_id', ''));
        $withTrashed = $this->users->supportsSoftDeletes() && $request->boolean('with_trashed');
        $managementRoles = $canViewRoleTab ? $this->permissions->rolesForManagement($actor) : collect();
        $roles = $canViewRoleTab ? $managementRoles : ($canViewUsers ? $this->permissions->visibleRoles($actor) : collect());
        $assignableRoles = $canViewUsers ? $this->permissions->assignableRoles($actor) : collect();
        $directoryUsers = $canReadDirectory ? $this->permissions->usersForAssignment() : collect();
        [$assignableUsers, $restrictedUsers] = $directoryUsers->partition(
            static fn (Model $user): bool => Gate::allows('view', $user),
        );
        $restrictedIds = $restrictedUsers->map(static fn (Model $user): string => (string) $user->getKey())->all();
        $users = $canViewUsers
            ? $this->paginateUsers($request, $withTrashed, $statusFilter, $roleFilter, $userGroupFilter, $canReadDirectory, $restrictedIds)
            : new Paginator([], 0, 10, 1);

        return Inertia::render('Users/Index', [
            'assignableUsers' => $assignableUsers
                ->map(fn (Model $user): array => [
                    'id' => (string) $user->getKey(),
                    'name' => $this->users->composeDisplayName(
                        is_string($user->getAttribute('first_name')) ? $user->getAttribute('first_name') : null,
                        is_string($user->getAttribute('last_name')) ? $user->getAttribute('last_name') : null,
                    ),
                    'email' => (string) $user->getAttribute('email'),
                ])
                ->values()
                ->all(),
            'capabilities' => $this->users->capabilities(),
            'defaultRoles' => ($canViewRoleTab ? collect($this->access->defaultRoles()) : collect())
                ->map(fn (array $definition, string $roleName): array => [
                    'name' => $roleName,
                    'group' => $definition['group'],
                    'label' => $this->access->roleLabel($roleName),
                    'permissions' => $this->access->rolePermissions($roleName),
                    'protected' => $definition['protected'],
                ])
                ->filter(fn (array $role): bool => $this->permissions->canManageRole($actor, $role['name']))
                ->values()
                ->all(),
            'filters' => [
                'role' => $roleFilter,
                'search' => trim((string) $request->string('search')),
                'status' => $statusFilter,
                'userGroupId' => $userGroupFilter,
                'withTrashed' => $request->boolean('with_trashed'),
            ],
            'activeTab' => $activeTab,
            'availableTabs' => $availableTabs,
            'locales' => SupportedLocales::codes(),
            'permissionDefaults' => $canViewRoleTab ? CorePanelPermissions::defaults() : [],
            'permissionGroups' => ($canViewRoleTab || $canViewUserGroupTab) ? $this->access->groupLabels() : [],
            'permissions' => $canViewRoleTab ? $this->permissions->permissions()
                ->map(fn ($permission): array => PermissionData::fromModel($permission, $this->access)->toArray())
                ->values()
                ->all() : [],
            'canAssignRoles' => $assignableRoles->isNotEmpty(),
            'roleLabels' => $roles
                ->mapWithKeys(fn ($role): array => [
                    (string) $role->getAttribute('name') => $this->access->roleLabel((string) $role->getAttribute('name')),
                ])
                ->all(),
            'roles' => $managementRoles
                ->map(static fn ($role): array => RoleData::fromModel($role)->toArray())
                ->values()
                ->all(),
            'assignableRoles' => $assignableRoles
                ->map(static fn ($role): array => RoleData::fromModel($role)->toArray())
                ->values()
                ->all(),
            'userGroupOptions' => $canViewUsers ? app(GroupPermissionService::class)->groupOptions($actor) : [],
            'userGroups' => $canViewUserGroupTab ? $this->userGroupRows($actor) : [],
            'groupPermissionOptions' => $canViewUserGroupTab
                ? app(GroupPermissionService::class)->manageableCatalog($actor)
                    ->map(fn (Model $permission): array => PermissionData::fromModel($permission, $this->access)->toArray())->all()
                : [],
            'users' => UserResource::collection($users->items())->resolve(),
            'usersTable' => [
                'pagination' => [
                    'page' => $users->currentPage(),
                    'perPage' => $users->perPage(),
                    ...PageSize::state($request->query('per_page'), $users->total()),
                    'total' => $users->total(),
                    'lastPage' => $users->lastPage(),
                    'from' => $users->firstItem(),
                    'to' => $users->lastItem(),
                ],
                'state' => [
                    'filters' => [],
                    'search' => trim((string) $request->string('search')),
                    'sort' => (string) $request->query('sort', ''),
                    'visibleColumns' => $this->resolveVisibleColumns($request),
                ],
            ],
        ]);
    }

    /**
     * @param  array<int, string>  $restrictedIds
     * @return LengthAwarePaginator<int, Model&Authenticatable>
     */
    private function paginateUsers(Request $request, bool $withTrashed, string $statusFilter, string $roleFilter, string $userGroupFilter, bool $canReadDirectory, array $restrictedIds): LengthAwarePaginator
    {
        $query = $this->users->visibleQuery($withTrashed)->with($this->users->relations());

        if ($statusFilter !== '' && $this->users->supportsStatus()) {
            $query->where('status', $statusFilter);
        }

        if ($roleFilter !== '' && $this->users->supportsRoles()) {
            $query->whereHas('roles', static function ($builder) use ($roleFilter): void {
                $builder->where('name', $roleFilter);
            });
        }

        if ($userGroupFilter !== '' && $this->users->supportsUserGroups()) {
            $query->whereHas('userGroups', static function ($builder) use ($userGroupFilter): void {
                $builder->whereKey($userGroupFilter);
            });
        }

        if (! $canReadDirectory) {
            $editableIds = (clone $query)->lazyById(100)
                ->filter(static fn (Model $user): bool => Gate::allows('update', $user))
                ->map(static fn (Model $user): string => (string) $user->getKey())
                ->all();
            $query->whereKey($editableIds);
        } else {
            if ($withTrashed) {
                $restrictedIds = (clone $query)->lazyById(100)
                    ->reject(static fn (Model $user): bool => Gate::allows('view', $user))
                    ->map(static fn (Model $user): string => (string) $user->getKey())
                    ->all();
            }
            $query->whereKeyNot($restrictedIds);
        }

        return $this->queries
            ->allowed(AllowedQuery::make()
                ->filters(['first_name', 'last_name', 'email'])
                ->includes($this->users->relations())
                ->sorts(['first_name', 'last_name', 'email', 'created_at', 'locale', 'status'])
                ->globalSearch(['first_name', 'last_name', 'email'])
                ->defaultSort('first_name')
                ->perPage(10))
            ->paginate($query, $request, allowAll: true);
    }

    /**
     * @return list<string>
     */
    private function resolveVisibleColumns(Request $request): array
    {
        $columns = trim((string) $request->query('columns', ''));

        if ($columns === '') {
            return [];
        }

        return array_values(array_filter(array_map(
            static fn (string $column): string => trim($column),
            explode(',', $columns)
        )));
    }

    public function create(Request $request): Response
    {
        Gate::authorize('create', $this->users->modelClass());
        $roles = $this->permissions->assignableRoles($request->user());

        return Inertia::render('Users/Create', [
            'canAssignRoles' => $roles->isNotEmpty(),
            'capabilities' => $this->users->capabilities(),
            'locales' => SupportedLocales::options(),
            'roles' => $roles
                ->map(static fn ($role): array => RoleData::fromModel($role)->toArray())
                ->values()
                ->all(),
            'roleLabels' => $roles
                ->mapWithKeys(fn ($role): array => [
                    (string) $role->getAttribute('name') => $this->access->roleLabel((string) $role->getAttribute('name')),
                ])
                ->all(),
            'userGroupOptions' => app(GroupPermissionService::class)->groupOptions($request->user()),
        ]);
    }

    public function store(StoreUserRequest $request): RedirectResponse
    {
        Gate::authorize('create', $this->users->modelClass());

        if (! $this->passwordResetEnabled()) {
            return back()
                ->withInput()
                ->with('error', __('page-users.users.invitation_requires_password_reset'));
        }

        $user = $this->createUser->execute($request->validated(), $request->user());
        $this->sendUserInvitation->execute($user);

        $this->activityLog
            ->withCauser($request->user())
            ->log($user, 'created', [
                'email' => (string) $user->getAttribute('email'),
            ]);

        return redirect()
            ->route('core-panel.users.show', $user->getKey())
            ->with('status', __('page-users.users.invited'));
    }

    public function destroy(string $user): RedirectResponse
    {
        $target = $this->users->findOrFail($user, true);
        Gate::authorize('delete', $target);

        $this->deleteUser->execute($target);

        $this->activityLog
            ->withCauser(auth()->user())
            ->log($target, 'deleted', [
                'email' => (string) $target->getAttribute('email'),
            ]);

        return redirect()
            ->route('core-panel.users.index')
            ->with('status', __('page-users.users.deleted'));
    }

    private function passwordResetEnabled(): bool
    {
        return (bool) $this->settings->get(
            'auth',
            'password_reset_enabled',
            (bool) config('core-panel.auth.password_reset_enabled', true),
        );
    }

    /**
     * @return list<array{id:string,name:string,color:string,usersCount:int,createdAt:?string,permissions:list<string>,canUpdate:bool,canDelete:bool,canManagePermissions:bool}>
     */
    private function userGroupRows(Authenticatable $actor): array
    {
        $modelClass = $this->userGroups->modelClass();

        $gate = Gate::forUser($actor);
        $groups = $modelClass::query()->withCount('users')->orderBy('name')->get()
            ->filter(static fn (Model $group): bool => $gate->allows('view', $group));
        $permissions = app(GroupPermissionService::class);
        $grants = $permissions->namesByGroup($groups->modelKeys());
        $canManage = $permissions->canManage($actor);
        $protectedIds = array_fill_keys($permissions->protectedGroupIds($actor), true);

        return $groups->map(static function ($userGroup) use ($actor, $gate, $permissions, $canManage, $grants, $protectedIds): array {
            $createdAt = $userGroup->getAttribute('created_at');
            $id = (string) $userGroup->getKey();

            return [
                'id' => $id,
                'name' => (string) $userGroup->getAttribute('name'),
                'color' => (string) ($userGroup->getAttribute('color') ?: '#6366F1'),
                'usersCount' => (int) ($userGroup->getAttribute('users_count') ?? 0),
                'permissions' => $grants[$id] ?? [],
                'canUpdate' => $gate->allows('update', $userGroup),
                'canDelete' => ! isset($protectedIds[$id]) && $gate->allows('delete', $userGroup),
                'canManagePermissions' => $canManage && $permissions->inspectManagement($actor, $userGroup)->allowed(),
                'createdAt' => $createdAt instanceof \DateTimeInterface ? $createdAt->format(DATE_ATOM) : null,
            ];
        })
            ->values()
            ->all();
    }
}
