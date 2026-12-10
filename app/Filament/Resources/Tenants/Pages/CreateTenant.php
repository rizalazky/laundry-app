<?php

namespace App\Filament\Resources\Tenants\Pages;

use App\Filament\Resources\Tenants\TenantResource;
use App\Models\Plan;
use App\Models\User;
use App\Services\SubscriptionService;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class CreateTenant extends CreateRecord
{
    protected static string $resource = TenantResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        return DB::transaction(function () use ($data): Model {
            $plan = Plan::query()
                ->whereKey($data['plan_id'])
                ->where('is_active', true)
                ->with('features')
                ->first();

            if ($plan === null) {
                throw ValidationException::withMessages([
                    'data.plan_id' => 'Paket yang dipilih tidak tersedia atau sudah dinonaktifkan.',
                ]);
            }

            $outletLimit = $plan->features->firstWhere('feature_code', 'max_outlets')?->value;
            $legacyPlan = in_array($plan->code, ['starter', 'pro', 'enterprise'], true)
                ? $plan->code
                : 'starter';

            $tenant = static::getModel()::create([
                'name' => $data['name'],
                'slug' => $data['slug'],
                'owner_email' => $data['owner_email'],
                'phone' => $data['phone'] ?? null,
                // Keep legacy columns populated while Subscription/PlanFeature
                // remains the source of truth for billing and entitlements.
                'plan' => $legacyPlan,
                'max_branches' => is_numeric($outletLimit)
                    ? max(1, (int) $outletLimit)
                    : ($outletLimit === 'unlimited' ? 999 : 1),
                'subscription_ends_at' => null,
                'is_active' => $data['is_active'] ?? true,
            ]);

            $branch = $tenant->branches()->create([
                'name' => $data['initial_branch_name'],
                'code' => strtoupper($data['initial_branch_code']),
                'is_active' => true,
            ]);

            $owner = User::query()->create([
                'tenant_id' => $tenant->getKey(),
                'name' => $data['owner_name'],
                'email' => $data['owner_email'],
                'password' => Hash::make($data['owner_password']),
                'role' => 'tenant_owner',
                'is_active' => true,
            ]);

            $owner->branches()->attach($branch->getKey());

            $subscription = app(SubscriptionService::class)->startTrial($tenant, $plan);

            if ($subscription === null) {
                throw ValidationException::withMessages([
                    'data.plan_id' => 'Langganan awal tidak dapat dibuat. Periksa konfigurasi paket dan masa trial SaaS.',
                ]);
            }

            return $tenant;
        });
    }
}
