<?php

namespace App\Filament\App\Pages;

use App\Filament\App\Dashboards\StaffDashboard;
use Filament\Support\Enums\Width;

class CashierDashboard extends StaffDashboard
{
    protected Width|string|null $maxContentWidth = Width::Full;

    public function getColumns(): int|array
    {
        return 1;
    }

    protected static string $role = 'cashier';

    protected static string $routePath = 'cashier-dashboard';

    protected static ?string $title = 'Dashboard Kasir';

    protected static ?string $navigationLabel = 'Dashboard';

    protected static ?int $navigationSort = -2;
}
