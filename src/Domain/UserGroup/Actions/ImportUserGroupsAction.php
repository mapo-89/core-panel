<?php

declare(strict_types=1);

namespace CorePanel\Domain\UserGroup\Actions;

use CorePanel\Domain\UserGroup\Services\UserGroupImportFileParser;
use CorePanel\Support\UserGroups\GroupPermissionService;
use CorePanel\Support\UserGroups\UserGroupModelManager;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

final readonly class ImportUserGroupsAction
{
    public function __construct(
        private UserGroupImportFileParser $parser,
        private UserGroupModelManager $userGroups,
    ) {}

    /**
     * @return array{created:int,updated:int}
     */
    public function execute(UploadedFile $file, ?Authenticatable $actor = null): array
    {
        $rows = $this->parseRows($file);

        $group = $this->userGroups->newModel();
        $connection = $group->getConnection();

        return $connection->transaction(function () use ($rows, $actor, $group, $connection): array {
            if ($connection->getDriverName() === 'pgsql' && array_filter(array_column($rows, 'id')) !== []) {
                $table = $connection->getQueryGrammar()->wrapTable($group->getTable());
                $connection->statement("lock table {$table} in share row exclusive mode");
            }

            return $this->persistRows($rows, $actor);
        });
    }

    /** @param list<array{id:?int,has_id:bool,name:string,color:string,created_at:?string,has_created_at:bool,updated_at:?string,has_updated_at:bool,deleted_at:?string,has_deleted_at:bool}> $rows
     * @return array{created:int,updated:int}
     */
    private function persistRows(array $rows, ?Authenticatable $actor): array
    {
        $created = 0;
        $updated = 0;

        foreach ($rows as $row) {
            $userGroup = $this->findExistingUserGroup($row, lock: true);
            $payload = [
                'color' => $row['color'],
                'name' => $row['name'],
            ];

            if ($userGroup === null && $row['has_id'] && $row['id'] !== null) {
                $payload['id'] = $row['id'];
            }

            if ($row['has_created_at']) {
                $payload['created_at'] = $row['created_at'];
            }

            if ($row['has_updated_at']) {
                $payload['updated_at'] = $row['updated_at'];
            }

            if ($row['has_deleted_at']) {
                $payload['deleted_at'] = $row['deleted_at'];
            }

            if ($userGroup instanceof Model) {
                if ($actor !== null) {
                    $this->authorizeUpdate($actor, $userGroup, $payload);
                }
                $this->persistUserGroup($userGroup, $payload);
                $updated++;

                continue;
            }

            $newGroup = $this->userGroups->newModel();
            $this->persistUserGroup($newGroup, $payload);
            if (isset($payload['id'])) {
                $this->advancePostgresSequence($newGroup);
            }
            $created++;
        }

        return [
            'created' => $created,
            'updated' => $updated,
        ];
    }

    /** @param array{deleted_at?:?string} $payload */
    private function authorizeUpdate(Authenticatable $actor, Model $userGroup, array $payload, bool $lock = true): void
    {
        $gate = Gate::forUser($actor);
        $gate->authorize('update', $userGroup);
        app(GroupPermissionService::class)->authorizeProtectedGroups($actor, [$userGroup->getKey()], $lock);

        if (array_key_exists('deleted_at', $payload)) {
            $isDeleted = $userGroup->getAttribute('deleted_at') !== null;
            $willBeDeleted = $payload['deleted_at'] !== null;
            if ($isDeleted !== $willBeDeleted) {
                $gate->authorize($willBeDeleted ? 'delete' : 'restore', $userGroup);
            }
        }
    }

    /**
     * @return array{
     *     create_count:int,
     *     has_more:bool,
     *     rows:list<array{action:'create'|'update',color:string,name:string}>,
     *     total_count:int,
     *     update_count:int
     * }
     */
    public function preview(UploadedFile $file, ?Authenticatable $actor = null): array
    {
        $previewRows = collect($this->parseRows($file))->map(function (array $row) use ($actor): array {
            $group = $this->findExistingUserGroup($row, lock: false);
            if ($group !== null && $actor !== null) {
                try {
                    $payload = $row['has_deleted_at'] ? ['deleted_at' => $row['deleted_at']] : [];
                    $this->authorizeUpdate($actor, $group, $payload, lock: false);
                } catch (AuthorizationException|HttpException) {
                    throw ValidationException::withMessages(['file' => __('page-user-groups.import_not_authorized')]);
                }
            }

            return [
                'action' => $group === null ? 'create' : 'update',
                'color' => $row['color'],
                'name' => $row['name'],
            ];
        })->values();

        return [
            'create_count' => $previewRows->where('action', 'create')->count(),
            'has_more' => $previewRows->count() > 8,
            'rows' => $previewRows->take(8)->all(),
            'total_count' => $previewRows->count(),
            'update_count' => $previewRows->where('action', 'update')->count(),
        ];
    }

    /**
     * @return list<array{
     *     id: ?int,
     *     has_id: bool,
     *     name: string,
     *     color: string,
     *     created_at: ?string,
     *     has_created_at: bool,
     *     updated_at: ?string,
     *     has_updated_at: bool,
     *     deleted_at: ?string,
     *     has_deleted_at: bool
     * }>
     */
    private function parseRows(UploadedFile $file): array
    {
        return $this->parser->parse(
            $file->getRealPath() ?: $file->path(),
            $file->getClientOriginalExtension(),
        );
    }

    /**
     * @param  array{id:?int,name:string}  $row
     */
    private function findExistingUserGroup(array $row, bool $lock): ?Model
    {
        $modelClass = $this->userGroups->modelClass();
        $groups = $modelClass::query()->withoutGlobalScope(SoftDeletingScope::class);
        if ($lock) {
            $groups->lockForUpdate();
        }

        $byId = $row['id'] === null ? null : (clone $groups)->find($row['id']);
        $matchesByName = $groups
            ->whereRaw('LOWER(name) = LOWER(?)', [$row['name']])
            ->limit(2)
            ->get();
        $byName = $matchesByName->first();

        if ($matchesByName->count() > 1 || ($byId !== null && $byName !== null && ! $byId->is($byName))) {
            throw ValidationException::withMessages(['file' => __('page-user-groups.import_identity_conflict', ['name' => $row['name']])]);
        }

        return $byId ?? $byName;
    }

    private function advancePostgresSequence(Model $group): void
    {
        $connection = $group->getConnection();
        if ($connection->getDriverName() !== 'pgsql' || ! $group->getIncrementing()) {
            return;
        }

        $table = $connection->getQueryGrammar()->wrapTable($group->getTable());
        $sequence = $connection->scalar('select pg_get_serial_sequence(?, ?)', [$table, $group->getKeyName()]);

        if (is_string($sequence)) {
            $connection->selectOne(
                'select setval(cast(? as regclass), greatest(?, coalesce(pg_sequence_last_value(cast(? as regclass)), 1)))',
                [$sequence, (int) $group->getKey(), $sequence],
            );
        }
    }

    /**
     * @param  array{
     *     name:string,
     *     color:string,
     *     id?:?int,
     *     created_at?:?string,
     *     updated_at?:?string,
     *     deleted_at?:?string
     * }  $payload
     */
    private function persistUserGroup(Model $userGroup, array $payload): void
    {
        $userGroup->timestamps = false;
        $userGroup->forceFill($payload);
        $userGroup->saveQuietly();
        $userGroup->timestamps = true;
    }
}
