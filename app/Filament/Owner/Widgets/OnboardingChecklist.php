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

    public function hydrate(): void
    {
        abort_unless(static::canView(), 403);
    }

    public function dismiss(): void
    {
        $user = static::authenticatedActor();
        $tenant = $user?->tenant;

        abort_unless(
            $user !== null
                && $user->is_active
                && $user->role === 'tenant_owner'
                && $tenant instanceof Tenant,
            403,
        );

        OwnerOnboardingChecklist::dismiss($tenant, $user);
    }

    protected function getViewData(): array
    {
        $user = static::authenticatedActor();
        $tenant = $user?->tenant;

        abort_unless($user !== null && $tenant instanceof Tenant, 403);

        return [
            'tenant' => $tenant,
            'steps' => OwnerOnboardingChecklist::steps($tenant),
            'progress' => OwnerOnboardingChecklist::coreProgressPercent($tenant),
        ];
    }

    private static function authenticatedActor(): ?User
    {
        $authenticatedUserId = Auth::id();

        return $authenticatedUserId === null
            ? null
            : User::query()->with('tenant')->find($authenticatedUserId);
    }
}
