<?php

namespace App\Support;

/**
 * Explicit system context for flows that are authorized by something other
 * than the authenticated user, e.g. the public order tracking token or a
 * payment gateway webhook.
 *
 * While active, the BelongsToTenant global scope and saving guard behave as
 * they do for an unauthenticated (system) request: queries are not filtered
 * to the visitor's tenant and saves are not rejected for belonging to another
 * tenant. Callers must scope every query by the tenant they resolved through
 * their own authorization boundary and set tenant_id explicitly on creates,
 * exactly as the unauthenticated webhook flow already does.
 *
 * This exists because a public tracking visitor may happen to be logged in
 * as staff of another tenant; their session must neither hide the tracked
 * order's data nor block QRIS reconciliation for it. The other auth-keyed
 * write guards honor this bypass for the same reason: TenantWriteGuard
 * (global saving listener) and CreateJournal (journal tenant vs logged-in
 * user) both treat an active bypass as a system request.
 */
final class TenantScopeBypass
{
    private static int $depth = 0;

    public static function isActive(): bool
    {
        return self::$depth > 0;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function run(callable $callback): mixed
    {
        self::$depth++;

        try {
            return $callback();
        } finally {
            self::$depth--;
        }
    }
}
