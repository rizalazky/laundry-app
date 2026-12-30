<?php

namespace App\Filament\Auth;

use App\Models\User;
use Filament\Panel;

/**
 * Password reset access for the shared tenant login.
 *
 * Filament's built-in pages only send a reset link when the user can
 * access the current panel. That does not fit the unified tenant login:
 * owners sign in through the owner panel and staff through the app panel,
 * but both start from the same login page and share one password. So on
 * the tenant panels (app/owner) any active tenant user may reset their
 * password, while the platform admin panel stays restricted to users who
 * can actually access it.
 */
class PasswordResetAccess
{
    public static function allows(User $user, Panel $panel): bool
    {
        if ($user->canAccessPanel($panel)) {
            return true;
        }

        if (! in_array($panel->getId(), ['app', 'owner'], true)) {
            return false;
        }

        return $user->is_active
            && $user->tenant_id !== null
            && in_array($user->role, [
                'tenant_owner',
                'branch_manager',
                'cashier',
                'operator',
                'courier',
            ], true);
    }
}
