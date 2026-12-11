<?php

namespace App\Filament\Owner\Pages;

use Illuminate\Support\Facades\Auth;

class ManualJournal extends \\App\\Filament\\App\\Pages\\ManualJournal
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

        // Owner journals default to company-level (no branch). The parent page
        // stores schema state under $data, not in a standalone $branchId property.
        $this->data['branchId'] = '';
    }
}
