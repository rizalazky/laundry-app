<?php

namespace App\\Filament\\Concerns;

use App\\Models\\Tenant;
use App\\Models\\User;
use App\\Services\\EntitlementService;
use Illuminate\\Auth\\Access\\AuthorizationException;
use Illuminate\\Support\\Facades\\Auth;

trait HasSubscriptionReadOnlyState
{
    public function isReadOnly(): bool
    {
        $user = Auth::id() === null ? null : User::query()->find(Auth::id());

        if ($user === null || ! $user->is_active || $user->tenant_id === null) {
            return true;
        }

        $tenant = Tenant::query()->find($user->tenant_id);

        return $tenant === null || ! app(EntitlementService::class)->canWrite($tenant);
    }

    protected function assertTenantCanWrite(): void
    {
        $user = Auth::id() === null ? null : User::query()->find(Auth::id());
        $tenant = $user?->tenant_id === null
            ? null
            : Tenant::query()->find($user->tenant_id);

        if ($user === null || ! $user->is_active || $tenant === null) {
            throw new AuthorizationException('Akses tenant tidak valid.');
        }

        app(EntitlementService::class)->assertCanWrite($tenant);
    }
}
