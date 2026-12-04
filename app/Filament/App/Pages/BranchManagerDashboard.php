<?php

namespace App\Filament\App\Pages;

use App\Filament\App\Dashboards\StaffDashboard;

class BranchManagerDashboard extends StaffDashboard
{
    protected static string $role = 'branch_manager';

    protected static string $routePath = 'manager-dashboard';

    protected static ?string $title = 'Dashboard Manager';

    protected static ?string $navigationLabel = 'Dashboard';

    protected static ?int $navigationSort = -2;
}
