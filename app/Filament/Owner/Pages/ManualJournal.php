<?php

namespace App\Filament\Owner\Pages;

use Illuminate\Support\Facades\Auth;

class ManualJournal extends \App\Filament\App\Pages\ManualJournal
{
    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user !== null && $user->role === 'tenant_owner' && $user->is_active
            && $user->tenant_id !== null && $user->hasPermissionTo('finance.manage');
    }

    public function mount(): void
    {
        parent::mount();
        $this->branchId = '';
    }
}
