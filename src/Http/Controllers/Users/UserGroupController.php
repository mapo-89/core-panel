<?php

declare(strict_types=1);

namespace CorePanel\Http\Controllers\Users;

use CorePanel\Domain\UserGroup\Actions\ImportUserGroupsAction;
use CorePanel\Http\Requests\UserGroup\ImportUserGroupsRequest;
use CorePanel\Http\Requests\UserGroup\StoreUserGroupRequest;
use CorePanel\Http\Requests\UserGroup\UpdateUserGroupRequest;
use CorePanel\Support\ActivityLog\ActivityLogService;
use CorePanel\Support\UserGroups\GroupPermissionService;
use CorePanel\Support\UserGroups\UserGroupModelManager;
use CorePanel\Support\UserGroups\UserGroupWorkspaceRoute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;

final class UserGroupController extends Controller
{
    public function __construct(
        private readonly UserGroupModelManager $userGroups,
        private readonly ImportUserGroupsAction $importUserGroups,
        private readonly ActivityLogService $activityLog,
    ) {}

    public function index(Request $request, UserGroupWorkspaceRoute $workspaceRoute): RedirectResponse
    {
        Gate::authorize('viewAny', $this->userGroups->modelClass());

        return to_route($workspaceRoute->name($request), ['tab' => 'user_groups']);
    }

    public function store(StoreUserGroupRequest $request): RedirectResponse
    {
        Gate::authorize('create', $this->userGroups->modelClass());

        $userGroup = $this->userGroups->newModel();
        $userGroup->forceFill($request->validated());
        $userGroup->save();

        $this->activityLog
            ->withCauser($request->user())
            ->log($userGroup, 'created', [
                'name' => (string) $userGroup->getAttribute('name'),
            ]);

        return back()->with('status', __('page-user-groups.groups.created'));
    }

    public function update(UpdateUserGroupRequest $request, string $userGroup): RedirectResponse
    {
        $target = $this->findUserGroup($userGroup);
        Gate::authorize('update', $target);

        $target->forceFill($request->validated());
        $target->save();

        $this->activityLog
            ->withCauser($request->user())
            ->log($target, 'updated', [
                'name' => (string) $target->getAttribute('name'),
            ]);

        return back()->with('status', __('page-user-groups.groups.updated'));
    }

    public function updatePermissions(Request $request, string $userGroup, GroupPermissionService $permissions): RedirectResponse
    {
        $target = $this->findUserGroup($userGroup);
        $actor = $request->user();
        abort_if($actor === null, 403);
        $permissions->inspectManagement($actor, $target)->authorize();

        $validated = $request->validate(['permissions' => ['present', 'list'], 'permissions.*' => ['string', 'distinct', 'max:255']]);
        $names = $permissions->sync($target, $validated['permissions'], $actor);
        $this->activityLog->withCauser($actor)->log($target, 'updated', ['permissions' => $names]);

        return back()->with('status', __('page-user-groups.groups.permissions_updated'));
    }

    public function destroy(Request $request, string $userGroup): RedirectResponse
    {
        $target = $this->findUserGroup($userGroup);
        Gate::authorize('delete', $target);

        $target->getConnection()->transaction(function () use ($request, $target): void {
            app(GroupPermissionService::class)->authorizeProtectedGroups($request->user(), [$target->getKey()]);
            $target->delete();
        });

        $this->activityLog
            ->withCauser($request->user())
            ->log($target, 'deleted', [
                'name' => (string) $target->getAttribute('name'),
            ]);

        return back()->with('status', __('page-user-groups.groups.deleted'));
    }

    public function preview(ImportUserGroupsRequest $request): JsonResponse
    {
        Gate::authorize('import', $this->userGroups->modelClass());

        return response()->json([
            'success' => true,
            'data' => $this->importUserGroups->preview($request->file('file'), $request->user()),
        ]);
    }

    public function import(ImportUserGroupsRequest $request): JsonResponse|RedirectResponse
    {
        Gate::authorize('import', $this->userGroups->modelClass());

        $result = $this->importUserGroups->execute($request->file('file'), $request->user());
        $message = __('page-user-groups.groups.imported', [
            'created' => $result['created'],
            'updated' => $result['updated'],
        ]);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => $message,
                'success' => true,
            ]);
        }

        return back()->with('status', $message);
    }

    private function findUserGroup(string $userGroupId): Model
    {
        $modelClass = $this->userGroups->modelClass();

        return $modelClass::query()->withCount('users')->findOrFail($userGroupId);
    }
}
