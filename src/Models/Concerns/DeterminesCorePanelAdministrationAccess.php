<?php

declare(strict_types=1);

namespace CorePanel\Models\Concerns;

use Spatie\Permission\Guard;

trait DeterminesCorePanelAdministrationAccess
{
    public function isSuperAdmin(): bool
    {
        return $this->hasRole('super-admin', Guard::getDefaultName($this));
    }
}
