<?php

namespace App\Filament\App\Pages;

use App\Actions\Loyalty\RedeemCustomerReward;
use App\Filament\Concerns\HasSubscriptionReadOnlyState;
use App\Models\Customer;
use App\Models\PointReward;
use App\Models\User;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * Dedicated "Tukar Poin" menu (Serasi decision 2027-01-02): pick a
 * customer, pick an affordable active reward, confirm. A discount
 * reward issues a customer-bound voucher code to hand to the customer
 * (entered later in POS like a normal voucher); an item reward is
 * handed over at the counter. Points are debited here, not in POS.
 */
class TukarPoin extends Page
{
    use HasSubscriptionReadOnlyState;

    protected string $view = 'filament.app.pages.tukar-poin';

    protected static ?string $slug = 'tukar-poin';

    protected static ?string $title = 'Tukar Poin';

    protected static ?string $navigationLabel = 'Tukar Poin';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-gift';

    protected static string|UnitEnum|null $navigationGroup = 'Pelanggan & CRM';

    protected static ?int $navigationSort = 34;

    public string $customerSearch = '';

    public ?int $customerId = null;

    public ?int $pointRewardId = null;

    public ?string $lastVoucherCode = null;

    public ?string $lastVoucherExpiresAt = null;

    public ?string $lastRewardName = null;

    public ?string $lastCustomerName = null;

    public ?int $lastPointsSpent = null;

    public ?int $lastRemainingBalance = null;

    public static function canAccess(): bool
    {
        $user = static::authenticatedActor();

        return $user !== null
            && $user->is_active
            && $user->tenant_id !== null
            && in_array($user->role, ['tenant_owner', 'branch_manager', 'cashier'], true)
            && $user->hasPermissionTo('loyalty.redeem');
    }

    private static function authenticatedActor(): ?User
    {
        $authenticatedUserId = Auth::id();

        return $authenticatedUserId === null
            ? null
            : User::query()->find($authenticatedUserId);
    }

    private function tenantId(): int
    {
        return (int) static::authenticatedActor()?->tenant_id;
    }

    /**
     * @return list<array{id: int, name: string, phone: string|null, loyalty_points: int}>
     */
    public function customerSearchResults(): array
    {
        $search = trim($this->customerSearch);

        if ($search === '') {
            return [];
        }

        return Customer::query()
            ->where('tenant_id', $this->tenantId())
            ->where(fn ($query) => $query
                ->where('name', 'like', '%'.$search.'%')
                ->orWhere('phone', 'like', '%'.$search.'%'))
            ->orderBy('name')
            ->limit(10)
            ->get()
            ->map(fn (Customer $customer): array => [
                'id' => (int) $customer->getKey(),
                'name' => $customer->name,
                'phone' => $customer->phone,
                'loyalty_points' => (int) $customer->loyalty_points,
            ])
            ->all();
    }

    public function selectCustomer(int $customerId): void
    {
        $customer = Customer::query()
            ->where('tenant_id', $this->tenantId())
            ->findOrFail($customerId);

        $this->customerId = (int) $customer->getKey();
        $this->customerSearch = '';
        $this->pointRewardId = null;
        $this->clearResult();
    }

    public function clearCustomer(): void
    {
        $this->customerId = null;
        $this->pointRewardId = null;
        $this->clearResult();
    }

    public function selectedCustomer(): ?Customer
    {
        if ($this->customerId === null) {
            return null;
        }

        return Customer::query()
            ->where('tenant_id', $this->tenantId())
            ->find($this->customerId);
    }

    /**
     * Active rewards with stock, marking which ones the selected
     * customer's balance can afford.
     *
     * @return list<array{id: int, reward_name: string, points_required: int, discount_amount: string, stock: string|null, affordable: bool}>
     */
    public function rewardOptions(): array
    {
        $balance = (int) ($this->selectedCustomer()?->loyalty_points ?? 0);

        return PointReward::query()
            ->where('tenant_id', $this->tenantId())
            ->where('is_active', true)
            ->where(fn ($query) => $query->whereNull('stock')->orWhere('stock', '>=', 1))
            ->orderBy('points_required')
            ->get()
            ->map(fn (PointReward $reward): array => [
                'id' => (int) $reward->getKey(),
                'reward_name' => $reward->reward_name,
                'points_required' => (int) $reward->points_required,
                'discount_amount' => (string) $reward->discount_amount,
                'stock' => $reward->stock === null ? null : (string) $reward->stock,
                'affordable' => $balance >= (int) $reward->points_required,
            ])
            ->all();
    }

    /**
     * @return array{id: int, reward_name: string, points_required: int, discount_amount: string, stock: string|null, affordable: bool}|null
     */
    public function selectedReward(): ?array
    {
        if ($this->pointRewardId === null) {
            return null;
        }

        foreach ($this->rewardOptions() as $option) {
            if ($option['id'] === $this->pointRewardId) {
                return $option;
            }
        }

        return null;
    }

    /**
     * Filament confirmation modal for the redemption (replaces the
     * native browser confirm dialog, which cannot be driven reliably
     * and looks foreign next to the rest of the panel).
     */
    public function redeemAction(): Action
    {
        return Action::make('redeem')
            ->label('Tukar Poin')
            ->icon('heroicon-m-gift')
            ->requiresConfirmation()
            ->modalHeading('Konfirmasi Tukar Poin')
            ->modalDescription(function (): string {
                $customer = $this->selectedCustomer();
                $reward = $this->selectedReward();

                if ($customer === null || $reward === null) {
                    return 'Pilih pelanggan dan hadiah terlebih dahulu.';
                }

                $points = number_format($reward['points_required'], 0, ',', '.');
                $outcome = (float) $reward['discount_amount'] > 0
                    ? 'Pelanggan menerima kode voucher yang hanya dapat digunakan oleh pelanggan ini di POS.'
                    : 'Serahkan hadiah barang ke pelanggan setelah penukaran berhasil.';

                return "{$points} poin milik {$customer->name} akan langsung dipotong untuk {$reward['reward_name']}. {$outcome}";
            })
            ->modalSubmitActionLabel('Ya, Tukar Poin')
            ->modalCancelActionLabel('Batalkan')
            ->disabled(fn (): bool => $this->isReadOnly())
            ->action(fn () => $this->redeem());
    }

    public function redeem(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->validate([
            'customerId' => ['required', 'integer'],
            'pointRewardId' => ['required', 'integer'],
        ], [
            'customerId.required' => 'Pilih pelanggan terlebih dahulu.',
            'pointRewardId.required' => 'Pilih hadiah yang akan ditukar.',
        ]);

        $customer = $this->selectedCustomer();
        $reward = $this->selectedReward();

        try {
            $result = app(RedeemCustomerReward::class)->handle(
                static::authenticatedActor(),
                (int) $this->customerId,
                (int) $this->pointRewardId,
            );
        } catch (AuthorizationException $exception) {
            Notification::make()->title('Penukaran poin gagal.')
                ->body($exception->getMessage())
                ->danger()->send();

            return;
        } catch (ValidationException $exception) {
            Notification::make()->title('Penukaran poin gagal.')
                ->body(collect($exception->errors())->flatten()->implode(' '))
                ->danger()->send();

            return;
        }

        $customer = $this->selectedCustomer();
        $voucher = $result['voucher'];

        $this->lastVoucherCode = $voucher?->code;
        $this->lastVoucherExpiresAt = $voucher?->expires_at?->format('d M Y');
        $this->lastRewardName = $reward['reward_name'] ?? null;
        $this->lastCustomerName = $customer?->name;
        $this->lastPointsSpent = (int) $result['point_log']->points;
        $this->lastRemainingBalance = (int) ($customer?->loyalty_points ?? 0);
        $this->pointRewardId = null;

        Notification::make()
            ->title($voucher === null
                ? 'Hadiah barang berhasil ditukar. Serahkan hadiah ke pelanggan.'
                : 'Voucher berhasil diterbitkan. Berikan kode voucher ke pelanggan.')
            ->success()->send();
    }

    public function resetRedemption(): void
    {
        $this->customerId = null;
        $this->pointRewardId = null;
        $this->customerSearch = '';
        $this->clearResult();
    }

    private function clearResult(): void
    {
        $this->lastVoucherCode = null;
        $this->lastVoucherExpiresAt = null;
        $this->lastRewardName = null;
        $this->lastCustomerName = null;
        $this->lastPointsSpent = null;
        $this->lastRemainingBalance = null;
    }
}
