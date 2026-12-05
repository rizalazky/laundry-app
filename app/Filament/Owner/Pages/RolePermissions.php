<?php

namespace App\Filament\Owner\Pages;

use App\Filament\App\Pages\RolePermissions as BaseRolePermissions;

class RolePermissions extends BaseRolePermissions
{
    public static function shouldRegisterNavigation(): bool
    {
        return true;
    }

    public static function getNavigationSort(): ?int
    {
        return 20;
    }
}
