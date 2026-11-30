<?php

namespace App\Filament\Pages;

use App\Models\Subscription;
use App\Models\User;
use Filament\Pages\Page;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Livewire\WithPagination;
use UnitEnum;

class SubscriptionManagement extends Page
{
    use WithPagination;

    protected string $view = 'filament.pages.subscription-management';

    protected static ?string $slug = 'subscription-management';

    protected static ?string $navigationLabel = 'Subscription Tenants';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-building-office-2';

    protected static string|UnitEnum|null $navigationGroup = 'SaaS Platform';

    protected static ?int $navigationSort = 20;

    public string $search = '';

    public string $status = 'all';

    public static function canAccess(): bool
    {
        $userId = Auth::id();
        $user = $userId === null ? null : User::query()->find($userId);

        return $user !== null
            && $user->is_active
            && $user->role === 'super_admin'
            && $user->tenant_id === null;
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public function hydrate(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedStatus(): void
    {
        $this->resetPage();
    }

    protected function getViewData(): array
    {
        abort_unless(static::canAccess(), 403);

        $subscriptions = Subscription::query()
            ->with(['tenant', 'plan'])
            ->when($this->status !== 'all', fn (Builder $query) => $query->where('status', $this->status))
            ->when(trim($this->search) !== '', function (Builder $query): void {
                $term = '%'.trim($this->search).'%';

                $query->where(function (Builder $query) use ($term): void {
                    $query->whereHas('tenant', fn (Builder $tenantQuery) => $tenantQuery
                        ->where('name', 'like', $term)
                        ->orWhere('owner_email', 'like', $term))
                        ->orWhereHas('plan', fn (Builder $planQuery) => $planQuery
                            ->where('name', 'like', $term)
                            ->orWhere('code', 'like', $term));
                });
            })
            ->latest('updated_at')
            ->paginate(25);

        return ['subscriptions' => $subscriptions];
    }
}
