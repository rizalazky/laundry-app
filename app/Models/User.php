<?php

namespace App\Models;

use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthentication;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthenticationRecovery;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasDefaultTenant;
use Filament\Models\Contracts\HasTenants;
use Filament\Panel;
use Illuminate\Auth\MustVerifyEmail;
use Illuminate\Contracts\Auth\MustVerifyEmail as MustVerifyEmailContract;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;

class User extends Authenticatable implements FilamentUser, HasDefaultTenant, HasTenants, HasAppAuthentication, HasAppAuthenticationRecovery, MustVerifyEmailContract
{
    use HasFactory, Notifiable, InteractsWithAppAuthentication, InteractsWithAppAuthenticationRecovery, MustVerifyEmail;

    protected $fillable = [
        'tenant_id',
        'name',
        'email',
        'phone_whatsapp',
        'password',
        'role',
        'is_active',
        'email_verification_required',
        'monthly_base_salary',
    ];

    protected $hidden = ['password', 'remember_token'];

    /** @var array<int, string>|null Permission slugs for this user's role, loaded once per instance. */
    private ?array $permissionSlugs = null;

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'email_verification_required' => 'boolean',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'monthly_base_salary' => 'decimal:2',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function branches(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class)
            ->using(BranchUser::class)
            ->withPivot('tenant_id');
    }

    public function hasPermissionTo(string $permission): bool
    {
        if (! $this->is_active) {
            return false;
        }

        if (in_array($this->role, ['super_admin', 'tenant_owner'], true)) {
            return true;
        }

        if ($this->tenant_id === null) {
            return false;
        }

        // Navigation and page rendering check dozens of permissions per
        // request; load the role's slugs once instead of querying per check.
        $this->permissionSlugs ??= RolePermission::query()
            ->where('tenant_id', $this->tenant_id)
            ->where('role', $this->role)
            ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->pluck('permissions.slug')
            ->all();

        return in_array($permission, $this->permissionSlugs, true);
    }

    public function canAccessPanel(Panel $panel): bool
    {
        if (! $this->is_active) {
            return false;
        }

        return match ($panel->getId()) {
            'admin' => $this->role === 'super_admin' && $this->tenant_id === null,
            'owner' => $this->role === 'tenant_owner' && $this->tenant_id !== null,
            'app' => in_array($this->role, ['branch_manager', 'cashier', 'operator', 'courier'], true)
                && $this->tenant_id !== null,
            default => false,
        };
    }

    public function getTenants(Panel $panel): array|Collection
    {
        if (! $this->is_active || $this->tenant_id === null) {
            return collect();
        }

        if ($panel->getId() === 'owner') {
            if ($this->role !== 'tenant_owner') {
                return collect();
            }

            return Tenant::query()
                ->whereKey($this->tenant_id)
                ->where('is_active', true)
                ->get();
        }

        if ($panel->getId() !== 'app') {
            return collect();
        }

        if (! in_array($this->role, ['branch_manager', 'cashier', 'operator', 'courier'], true)) {
            return collect();
        }

        return $this->branches()
            ->where('branches.tenant_id', $this->tenant_id)
            ->where('branches.is_active', true)
            ->get();
    }

    public function canAccessTenant(Model $tenant): bool
    {
        if (! $this->is_active || $this->tenant_id === null) {
            return false;
        }

        if ($tenant instanceof Tenant) {
            return $this->role === 'tenant_owner'
                && (int) $tenant->getKey() === (int) $this->tenant_id
                && (bool) $tenant->is_active;
        }

        if (! $tenant instanceof Branch || (int) $tenant->tenant_id !== (int) $this->tenant_id) {
            return false;
        }

        if ($this->role === 'tenant_owner') {
            return (bool) $tenant->is_active;
        }

        if (! in_array($this->role, ['branch_manager', 'cashier', 'operator', 'courier'], true)) {
            return false;
        }

        return $this->branches()
            ->whereKey($tenant->getKey())
            ->where('branches.tenant_id', $this->tenant_id)
            ->where('branches.is_active', true)
            ->exists();
    }

    public function getDefaultTenant(Panel $panel): ?Model
    {
        return $this->getTenants($panel)->first();
    }
}
