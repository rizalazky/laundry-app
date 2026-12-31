<?php

namespace App\Filament\App\Widgets;

use App\Enums\CourierTaskStatus;
use App\Enums\OrderStatus;
use App\Filament\App\Resources\Attendances\AttendanceResource;
use App\Filament\App\Resources\CourierTasks\CourierTaskResource;
use App\Models\CourierTask;
use App\Models\InventoryItem;
use App\Models\Order;
use App\Models\User;
use App\Support\MoneyFormatter;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Auth;

class StaffDashboardOverview extends StatsOverviewWidget
{
    protected static ?int $sort = 0;

    public static function canView(): bool
    {
        $user = static::authenticatedActor();

        return $user !== null
            && $user->is_active
            && $user->tenant_id !== null
            && in_array($user->role, ['branch_manager', 'cashier', 'operator', 'courier'], true);
    }

    public function hydrate(): void
    {
        abort_unless(static::canView(), 403);
    }

    protected function getStats(): array
    {
        $user = static::authenticatedActor();

        if ($user === null) {
            return [];
        }

        return match ($user->role) {
            'courier' => $this->courierStats($user),
            'branch_manager' => $this->managerStats($user),
            default => [
                Stat::make('Peran', match ($user->role) {
                    'cashier' => 'Kasir',
                    'operator' => 'Operator Produksi',
                    default => 'Staf',
                })->description('Gunakan menu di samping untuk mulai bekerja.'),
            ],
        };
    }

    /** @return array<int, Stat> */
    private function courierStats(User $user): array
    {
        $branchIds = $user->branches()
            ->where('branches.tenant_id', $user->tenant_id)
            ->where('branches.is_active', true)
            ->pluck('branches.id');

        $tasks = CourierTask::query()
            ->where('tenant_id', $user->tenant_id)
            ->where('courier_id', $user->getKey())
            ->whereHas('order', fn ($orders) => $orders->whereIn('branch_id', $branchIds));

        $active = (clone $tasks)
            ->whereIn('status', [CourierTaskStatus::Assigned->value, CourierTaskStatus::InProgress->value])
            ->count();
        $completedToday = (clone $tasks)
            ->where('status', CourierTaskStatus::Completed->value)
            ->whereDate('completed_at', today())
            ->count();
        $next = (clone $tasks)
            ->whereIn('status', [CourierTaskStatus::Assigned->value, CourierTaskStatus::InProgress->value])
            ->with('order')
            ->orderByRaw('scheduled_at is null')
            ->orderBy('scheduled_at')
            ->orderBy('created_at')
            ->first();

        $stats = [
            Stat::make('Tugas Aktif', (string) $active)
                ->description($active === 0 ? 'Belum ada tugas. Tugas baru akan muncul di sini.' : 'Pickup dan delivery yang belum selesai.')
                ->icon('heroicon-o-truck')
                ->url($this->resourceUrl(CourierTaskResource::class)),
            Stat::make('Selesai Hari Ini', (string) $completedToday)
                ->description('Tugas yang sudah Anda selesaikan hari ini.')
                ->icon('heroicon-o-check-circle')
                ->url($this->resourceUrl(CourierTaskResource::class)),
            Stat::make('Tugas Berikutnya', $next?->order?->invoice_no ?? '—')
                ->description($next === null
                    ? 'Tidak ada tugas menunggu.'
                    : $next->task_type->label().($next->scheduled_at !== null ? ' · '.$next->scheduled_at->format('d M Y H:i') : ''))
                ->icon('heroicon-o-clock')
                ->url($this->resourceUrl(CourierTaskResource::class)),
        ];

        if (AttendanceResource::canAccess()) {
            $stats[] = Stat::make('Presensi', 'Absen')
                ->description('Catat kehadiran masuk dan keluar.')
                ->icon('heroicon-o-identification')
                ->url($this->resourceUrl(AttendanceResource::class));
        }

        return $stats;
    }

    /** @return array<int, Stat> */
    private function managerStats(User $user): array
    {
        $branchIds = $user->branches()
            ->where('branches.tenant_id', $user->tenant_id)
            ->where('branches.is_active', true)
            ->pluck('branches.id');

        $orders = Order::query()
            ->where('tenant_id', $user->tenant_id)
            ->whereIn('branch_id', $branchIds);

        $ordersToday = (clone $orders)->whereDate('created_at', today())->count();
        $ready = (clone $orders)->where('status', OrderStatus::Ready->value)->count();
        // Match GetDashboardFinancialSummary: handover does not require full
        // payment, so completed orders can still carry a receivable. Only
        // cancelled orders are excluded, and only unpaid balances count.
        $receivables = (clone $orders)
            ->where('status', '!=', OrderStatus::Cancelled->value)
            ->whereColumn('paid_amount', '<', 'total')
            ->selectRaw('COALESCE(SUM(total - paid_amount), 0) as balance')
            ->value('balance');
        $branchPlaceholders = $branchIds->isEmpty()
            ? 'NULL'
            : implode(',', array_fill(0, $branchIds->count(), '?'));
        $lowStock = InventoryItem::query()
            ->where('tenant_id', $user->tenant_id)
            ->where('min_stock', '>', 0)
            ->whereRaw(
                "(SELECT COALESCE(SUM(quantity), 0) FROM location_stocks WHERE location_stocks.inventory_item_id = inventory_items.id AND location_stocks.tenant_id = inventory_items.tenant_id AND location_stocks.branch_id IN ({$branchPlaceholders})) <= min_stock",
                $branchIds->all(),
            )
            ->count();

        return [
            Stat::make('Order Hari Ini', (string) $ordersToday)
                ->description('Order masuk di cabang Anda hari ini.')
                ->icon('heroicon-o-clipboard-document-list'),
            Stat::make('Siap Diambil', (string) $ready)
                ->description('Order menunggu diambil pelanggan.')
                ->icon('heroicon-o-shopping-bag'),
            Stat::make('Piutang', MoneyFormatter::format((string) $receivables))
                ->description('Sisa tagihan order yang belum lunas.')
                ->icon('heroicon-o-banknotes'),
            Stat::make('Stok Rendah', (string) $lowStock)
                ->description($lowStock === 0 ? 'Tidak ada item di bawah stok minimum.' : 'Item di bawah atau sama dengan stok minimum.')
                ->icon('heroicon-o-archive-box'),
        ];
    }

    private function resourceUrl(string $resource): ?string
    {
        try {
            return $resource::getUrl('index', panel: 'app');
        } catch (\Throwable) {
            return null;
        }
    }

    private static function authenticatedActor(): ?User
    {
        $authenticatedUserId = Auth::id();

        return $authenticatedUserId === null
            ? null
            : User::query()->find($authenticatedUserId);
    }
}
