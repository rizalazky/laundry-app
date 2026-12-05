<?php

namespace App\Filament\Owner\Pages;

use Illuminate\Support\Facades\Auth;

class AccountingReports extends \App\Filament\App\Pages\AccountingReports
{
    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user !== null && $user->role === 'tenant_owner' && $user->is_active
            && $user->tenant_id !== null && $user->hasPermissionTo('reports.view');
    }

    public function mount(): void
    {
        parent::mount();
        $this->branchId = 'all';
    }
}
