<?php

namespace App\Filament\Auth;

use App\Models\User;
use Filament\Panel;

/**
 * Email password reset is only for tenant owners and platform super admins.
 *
 * Staff email addresses are entered by the owner and may not belong to (or
 * be reachable by) the employee, so employees recover access by asking the
 * owner to change their password from the employee list instead. Owners
 * sign in through the owner panel but start from the shared login page, so
 * they may request a reset from either tenant panel.
 */
class PasswordResetAccess
{
    public static function allows(User $user, Panel $panel): bool
    {
        if (! $user->is_active) {
            return false;
        }

        if ($user->role === 'super_admin') {
            return $panel->getId() === 'admin' && $user->canAccessPanel($panel);
        }

        return $user->role === 'tenant_owner'
            && $user->tenant_id !== null
            && in_array($panel->getId(), ['app', 'owner'], true);
    }
}
