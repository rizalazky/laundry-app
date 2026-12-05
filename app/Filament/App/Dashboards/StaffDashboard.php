<?php

namespace App\Filament\App\Dashboards;

use App\Filament\App\Widgets\CashierDashboardOverview;
use App\Filament\App\Widgets\StaffDashboardOverview;
use App\Models\User;
use Filament\Pages\Dashboard as BaseDashboard;
use Illuminate\Support\Facades\Auth;

abstract class StaffDashboard extends BaseDashboard
{
    protected static string $role = '';

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public function hydrate(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public static function canAccess(): bool
    {
        $authenticatedUserId = Auth::id();
        $user = $authenticatedUserId === null
            ? null
            : User::query()->find($authenticatedUserId);

        return $user !== null
            && $user->is_active
            && $user->tenant_id !== null
            && $user->role === static::$role;
    }

    public function getWidgets(): array
    {
        return static::$role === 'cashier'
            ? [CashierDashboardOverview::class]
            : [StaffDashboardOverview::class];
    }
}
