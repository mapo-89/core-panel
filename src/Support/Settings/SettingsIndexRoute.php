<?php

declare(strict_types=1);

namespace CorePanel\Support\Settings;

use Illuminate\Http\Request;

class SettingsIndexRoute
{
    public function name(Request $request): string
    {
        return 'core-panel.settings.index';
    }
}
