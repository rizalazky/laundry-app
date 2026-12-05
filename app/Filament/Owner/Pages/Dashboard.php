<?php

namespace App\\Filament\\Owner\\Pages;

use App\\Models\\User;
use Filament\\Pages\\Dashboard as BaseDashboard;
use Illuminate\\Contracts\\Support\\Htmlable;
use Illuminate\\Support\\Facades\\Auth;

class Dashboard extends BaseDashboard
{
    public function hydrate(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public function getTitle(): string|Htmlable
    {
        return 'Dashboard Perusahaan';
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
            && $user->role === 'tenant_owner';
    }
}
