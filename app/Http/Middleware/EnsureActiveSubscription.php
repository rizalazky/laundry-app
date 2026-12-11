<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use App\Models\User;
use App\Services\EntitlementService;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureActiveSubscription
{
    public function handle(Request $request, Closure $next): Response
    {
        $panelTenant = Filament::getTenant();
        $tenant = $panelTenant instanceof Tenant ? $panelTenant : $panelTenant?->tenant;

        if ($panelTenant !== null) {
            abort_unless($tenant instanceof Tenant && $tenant->is_active, 403, 'Akun bisnis Anda sedang dinonaktifkan.');

            $entitlements = app(EntitlementService::class);
            $canWrite = $entitlements->canWrite($tenant);

            $request->attributes->set('subscription_access_state', $entitlements->accessState($tenant));
            $request->attributes->set('tenant_read_only', ! $canWrite);

            $user = $request->user();

            // Staff must not keep an operational session after the tenant
            // subscription expires. Owners retain read-only access for renewal.
            if ($user !== null && $user->role !== 'tenant_owner' && ! $canWrite) {
                User::withoutEvents(fn () => Auth::logout());
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return redirect()->route('login')->withErrors([
                    'email' => 'Masa aktif langganan perusahaan telah berakhir. Hubungi Owner perusahaan.',
                ]);
            }
        }

        // Expired subscriptions remain able to load pages and read historical data.
        // Write abilities are denied centrally by the authorization gate.
        return $next($request);
    }
}