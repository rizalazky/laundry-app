<?php

namespace App\\Filament\\App\\Pages;

class ProductionDashboard extends StaffDashboard
{
    protected static string $role = 'operator';

    protected static string $routePath = 'production-dashboard';

    protected static ?string $title = 'Dashboard Produksi';

    protected static ?string $navigationLabel = 'Dashboard';

    protected static ?int $navigationSort = -2;
}
