<?php

namespace App\\Filament\\App\\Widgets;

use App\\Models\\User;
use Filament\\Widgets\\StatsOverviewWidget;
use Filament\\Widgets\\StatsOverviewWidget\\Stat;
use Illuminate\\Support\\Facades\\Auth;

class StaffDashboardOverview extends StatsOverviewWidget
{
    protected static ?int $sort = 0;

    public static function canView(): bool
    {
        $user = static::authenticatedActor();

        return $user !== null
            && $user->is_active
            && $user->tenant_id !== null
            && in_array($user->role, ['branch_manager', 'cashier', 'operator', 'courier'], true);
    }

    public function hydrate(): void
    {
        abort_unless(static::canView(), 403);
    }

    protected function getStats(): array
    {
        $user = static::authenticatedActor();

        if ($user === null) {
            return [];
        }

        $roleLabel = match ($user->role) {
            'branch_manager' => 'Branch Manager',
            'cashier' => 'Kasir',
            'operator' => 'Operator Produksi',
            'courier' => 'Kurir',
            default => 'Staf',
        };

        return [
            Stat::make('Selamat datang', $user->name)
                ->description($roleLabel)
                ->descriptionIcon('heroicon-m-user-circle'),
        ];
    }

    private static function authenticatedActor(): ?User
    {
        $authenticatedUserId = Auth::id();

        return $authenticatedUserId === null
            ? null
            : User::query()->find($authenticatedUserId);
    }
}
