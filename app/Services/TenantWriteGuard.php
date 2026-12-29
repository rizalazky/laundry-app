<?php

namespace App\Services;

use App\Models\AffiliateReferral;
use App\Models\Branch;
use App\Models\Tenant;
use App\Models\User;
use App\Support\TenantScopeBypass;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

class TenantWriteGuard
{
    public function assertModelWriteAllowed(Model $model): void
    {
        // System flows authorized by something other than the visitor's
        // session (e.g. the public tracking token) run inside
        // TenantScopeBypass and must behave like the unauthenticated
        // webhook flow, even when the visitor is logged in as staff of
        // another tenant.
        if (TenantScopeBypass::isActive()) {
            return;
        }

        $user = Auth::user();

        if (! $user instanceof User || $user->tenant_id === null) {
            return;
        }

        $modelTenantId = $this->resolveTenantId($model);

        if ($modelTenantId !== null && (int) $modelTenantId !== (int) $user->tenant_id) {
            throw new AuthorizationException('Anda tidak memiliki akses untuk mengubah data tenant lain.');
        }

        // Subscription and billing records must remain writable for renewal
        // and payment processing while operational data is read-only. Tenant
        // ownership is still checked before this exception is applied.
        if (str_starts_with($model::class, 'App\\Models\\Subscription')) {
            return;
        }

        if ($modelTenantId !== null) {
            app(EntitlementService::class)->assertCanWrite($user->tenant);
        }
    }

    private function resolveTenantId(Model $model): ?int
    {
        // Tenant records use their primary key as the tenant identity rather
        // than a tenant_id column. Without this case, direct Tenant::save()
        // operations bypass the subscription write guard entirely.
        if ($model instanceof Tenant) {
            return $model->exists ? (int) $model->getKey() : 0;
        }

        // Affiliate referrals belong to the tenant that owns the referral
        // relationship; the model uses referrer_tenant_id instead of tenant_id.
        if ($model instanceof AffiliateReferral) {
            return (int) ($model->getAttribute('referrer_tenant_id') ?? 0);
        }

        $tenantId = $model->getAttribute('tenant_id');

        $resolvedTenantId = $tenantId === null ? null : (int) $tenantId;

        foreach (['branch_id', 'location_id', 'source_branch_id', 'destination_branch_id'] as $branchAttribute) {
            $branchId = $model->getAttribute($branchAttribute);

            if ($branchId === null) {
                continue;
            }

            $branchTenantId = Branch::withoutGlobalScopes()
                ->whereKey($branchId)
                ->value('tenant_id');

            if ($branchTenantId === null) {
                continue;
            }

            $branchTenantId = (int) $branchTenantId;

            if ($resolvedTenantId !== null && $resolvedTenantId !== $branchTenantId) {
                throw new AuthorizationException('Cabang pada data tidak sesuai dengan tenant pemilik.');
            }

            $resolvedTenantId = $branchTenantId;
        }

        return $resolvedTenantId;
    }
}
