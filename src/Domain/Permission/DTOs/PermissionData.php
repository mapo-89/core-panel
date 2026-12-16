<?php

declare(strict_types=1);

namespace CorePanel\Domain\Permission\DTOs;

use CorePanel\Support\Permissions\CorePanelAccess;
use Illuminate\Database\Eloquent\Model;

final readonly class PermissionData
{
    public function __construct(
        public string $id,
        public string $name,
        public string $group,
        public string $label,
        public string $guardName,
        public ?string $resource = null,
        public ?string $ability = null,
        public ?string $resourceLabel = null,
        public ?string $abilityLabel = null,
    ) {}

    /**
     * @return array{id:string,name:string,group:string,label:string,guardName:string,resource:?string,ability:?string,resourceLabel:?string,abilityLabel:?string}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'group' => $this->group,
            'label' => $this->label,
            'guardName' => $this->guardName,
            'resource' => $this->resource,
            'ability' => $this->ability,
            'resourceLabel' => $this->resourceLabel,
            'abilityLabel' => $this->abilityLabel,
        ];
    }

    public static function fromModel(Model $permission, ?CorePanelAccess $access = null): self
    {
        $access ??= app(CorePanelAccess::class);
        $name = (string) $permission->getAttribute('name');
        $resource = $access->permissionResource($name);
        $ability = $access->permissionAbility($name);
        $resourceLabel = $access->resourceLabel($resource);
        $abilityLabel = $access->abilityLabel($ability);

        return new self(
            id: (string) $permission->getKey(),
            name: $name,
            group: $access->permissionGroup($name),
            label: "{$resourceLabel} - {$abilityLabel}",
            guardName: (string) $permission->getAttribute('guard_name'),
            resource: $resource,
            ability: $ability,
            resourceLabel: $resourceLabel,
            abilityLabel: $abilityLabel,
        );
    }
}
