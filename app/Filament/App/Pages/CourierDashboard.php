<?php

namespace App\\Filament\\App\\Pages;

class CourierDashboard extends StaffDashboard
{
    protected static string $role = 'courier';

    protected static string $routePath = 'courier-dashboard';

    protected static ?string $title = 'Dashboard Kurir';

    protected static ?string $navigationLabel = 'Dashboard';

    protected static ?int $navigationSort = -2;
}
