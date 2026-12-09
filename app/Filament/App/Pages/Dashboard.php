<?php

namespace App\Filament\App\Pages;

use App\Models\User;
use Filament\Pages\Dashboard as BaseDashboard;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Auth;

class Dashboard extends BaseDashboard
{
    public function hydrate(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public function getColumns(): int | array
    {
        return 1;
    }

    public function getTitle(): string|Htmlable
    {
        $user = Auth::user();

        return match ($user?->role) {
            'tenant_owner' => 'Dashboard Owner',
            'branch_manager' => 'Dashboard Manager',
            'cashier' => 'Dashboard Kasir',
            'operator' => 'Dashboard Produksi',
            'courier' => 'Dashboard Kurir',
            default => 'Dashboard',
        };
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
            && in_array($user->role, ['tenant_owner', 'branch_manager', 'cashier', 'operator', 'courier'], true);
    }
}
