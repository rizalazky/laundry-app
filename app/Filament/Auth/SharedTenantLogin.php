<?php

namespace App\Filament\Auth;

use Filament\Auth\Pages\Login as BaseLogin;

class SharedTenantLogin extends BaseLogin
{
    public function mount(): void
    {
        $this->redirect(route('login'));
    }
}
