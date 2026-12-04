<?php

namespace App\\Filament\\App\\Pages;

class CashierDashboard extends StaffDashboard
{
    protected static string $role = 'cashier';

    protected static string $routePath = 'cashier-dashboard';

    protected static ?string $title = 'Dashboard Kasir';

    protected static ?string $navigationLabel = 'Dashboard';

    protected static ?int $navigationSort = -2;
}
