<?php

namespace App\Filament\App\Pages;

use App\Filament\App\Dashboards\StaffDashboard;

class CourierDashboard extends StaffDashboard
{
    protected static string $role = 'courier';

    protected static string $routePath = 'courier-dashboard';

    protected static ?string $title = 'Dashboard Kurir';

    protected static ?string $navigationLabel = 'Dashboard';

    protected static ?int $navigationSort = -2;
}
