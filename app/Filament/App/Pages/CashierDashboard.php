<?php

namespace App\Filament\App\Pages;

use App\Filament\App\Dashboards\StaffDashboard;

class CashierDashboard extends StaffDashboard
{
    protected static string $role = 'cashier';

    protected static string $routePath = 'cashier-dashboard';

    protected static ?string $title = 'Dashboard Kasir';

    protected static ?string $navigationLabel = 'Dashboard';

    protected static ?int $navigationSort = -2;
}
