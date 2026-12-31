<?php

namespace App\Filament\Owner\Widgets;

use App\Models\Tenant;
use App\Models\User;
use App\Support\OwnerOnboardingChecklist;
use Filament\Widgets\Widget;
use Illuminate\Support\Facades\Auth;

class OnboardingChecklist extends Widget
{
    protected string $view = 'filament.owner.widgets.onboarding-checklist';

    protected static ?int $sort = -10;

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        $user = static::authenticatedActor();
        $tenant = $user?->tenant;

        return $user !== null
            && $user->is_active
            && $user->role === 'tenant_owner'
            && $tenant instanceof Tenant
            && OwnerOnboardingChecklist::shouldShow($tenant, $user);
    }

    /**
     * Filament menjalankan bootCanAuthorizeAccess() sebelum mount/hydrate
     * pada setiap request Livewire dan abort 403 bila canView() false.
     * canView() di sini juga mencakup shouldShow(), jadi setelah dismiss
     * interaksi berikutnya ikut 403. Boot hanya menjaga eligibility owner;
     * tampil/tidak checklist diputuskan saat render (lihat getViewData()),
     * sedangkan canView() tetap dipakai dashboard untuk menyaring widget
     * pada muat halaman awal.
     */
    public function bootCanAuthorizeAccess(): void
    {
        if ($this->hasAuthorizedAccess) {
            return;
        }

        abort_unless(static::eligibleOwner() !== null, 403);

        $this->hasAuthorizedAccess = true;
    }

    public function hydrate(): void
    {
        abort_unless(static::eligibleOwner() !== null, 403);
    }

    public function dismiss(): void
    {
        $user = static::eligibleOwner();
        $tenant = $user?->tenant;

        abort_unless($user !== null && $tenant instanceof Tenant, 403);

        OwnerOnboardingChecklist::dismiss($tenant, $user);
    }

    protected function getViewData(): array
    {
        $user = static::authenticatedActor();
        $tenant = $user?->tenant;

        abort_unless($user !== null && $tenant instanceof Tenant, 403);

        // Dicek ulang setiap render agar checklist langsung hilang pada
        // respons dismiss yang sama, tanpa menunggu reload.
        $visible = $user->is_active
            && $user->role === 'tenant_owner'
            && OwnerOnboardingChecklist::shouldShow($tenant, $user);

        return [
            'visible' => $visible,
            'tenant' => $tenant,
            'steps' => $visible ? OwnerOnboardingChecklist::steps($tenant) : [],
            'progress' => $visible ? OwnerOnboardingChecklist::coreProgressPercent($tenant) : 0,
        ];
    }

    private static function eligibleOwner(): ?User
    {
        $user = static::authenticatedActor();

        return $user !== null
            && $user->is_active
            && $user->role === 'tenant_owner'
            && $user->tenant instanceof Tenant
                ? $user
                : null;
    }

    private static function authenticatedActor(): ?User
    {
        $authenticatedUserId = Auth::id();

        return $authenticatedUserId === null
            ? null
            : User::query()->with('tenant')->find($authenticatedUserId);
    }
}
