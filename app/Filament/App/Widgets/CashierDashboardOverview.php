<?php

namespace App\Filament\App\Widgets;

use App\Enums\OrderStatus;
use App\Filament\App\Pages\CashierDashboard;
use App\Filament\App\Pages\PointOfSale;
use App\Filament\App\Resources\Attendances\AttendanceResource;
use App\Filament\App\Resources\CashDrawerRequests\CashDrawerRequestResource;
use App\Filament\App\Resources\Customers\CustomerResource;
use App\Filament\App\Resources\Orders\OrderResource;
use App\Models\Attendance;
use App\Models\Branch;
use App\Models\Order;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;
use Illuminate\Support\Facades\Auth;

class CashierDashboardOverview extends Widget
{
    protected string $view = 'filament.app.widgets.cashier-dashboard-overview';

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        $user = static::authenticatedActor();

        return $user !== null
            && $user->is_active
            && $user->tenant_id !== null
            && $user->role === 'cashier';
    }

    public function hydrate(): void
    {
        abort_unless(static::canView(), 403);
    }

    protected function getViewData(): array
    {
        $user = static::authenticatedActor();
        $branch = Filament::getTenant();

        abort_unless($user !== null && $branch instanceof Branch, 404);
        abort_unless((int) $branch->tenant_id === (int) $user->tenant_id, 403);

        $activeStatuses = array_values(array_filter(
            OrderStatus::cases(),
            fn (OrderStatus $status): bool => ! $status->isFinal(),
        ));
        $activeStatusValues = array_map(
            fn (OrderStatus $status): string => $status->value,
            $activeStatuses,
        );

        $orders = Order::query()
            ->where('tenant_id', $branch->tenant_id)
            ->where('branch_id', $branch->getKey());

        $todayStart = today()->startOfDay();
        $todayEnd = today()->endOfDay();

        $attendance = Attendance::query()
            ->where('tenant_id', $branch->tenant_id)
            ->where('branch_id', $branch->getKey())
            ->where('user_id', $user->getKey())
            ->whereDate('clock_in', today())
            ->latest('clock_in')
            ->first();

        $shortcuts = [
            [
                'label' => 'Buat Transaksi',
                'description' => 'Input order pelanggan',
                'url' => PointOfSale::getUrl(),
                'icon' => 'heroicon-o-plus-circle',
                'primary' => true,
            ],
            [
                'label' => 'Daftar Order',
                'description' => 'Cari dan proses order',
                'url' => OrderResource::getUrl('index'),
                'icon' => 'heroicon-o-clipboard-document-list',
                'primary' => false,
            ],
            [
                'label' => 'Pelanggan',
                'description' => 'Data konsumen',
                'url' => CustomerResource::getUrl('index'),
                'icon' => 'heroicon-o-users',
                'primary' => false,
            ],
            [
                'label' => 'Siap Diambil',
                'description' => 'Order menunggu pickup',
                'url' => OrderResource::getUrl('index', ['activeTab' => OrderStatus::Ready->value]),
                'icon' => 'heroicon-o-shopping-bag',
                'primary' => false,
            ],
            [
                'label' => 'Presensi',
                'description' => 'Absen masuk dan keluar',
                'url' => AttendanceResource::getUrl('index'),
                'icon' => 'heroicon-o-clock',
                'primary' => false,
            ],
        ];

        if (CashDrawerRequestResource::canAccess()) {
            $shortcuts[] = [
                'label' => 'Permintaan Kas',
                'description' => 'Ajukan dana kas laci',
                'url' => CashDrawerRequestResource::getUrl('index'),
                'icon' => 'heroicon-o-banknotes',
                'primary' => false,
            ];
        }

        return [
            'cashier' => $user,
            'branch' => $branch,
            'attendance' => $attendance,
            'metrics' => [
                'overdue' => (clone $orders)
                    ->whereIn('status', $activeStatusValues)
                    ->whereNotNull('due_at')
                    ->where('due_at', '<', now())
                    ->count(),
                'dueToday' => (clone $orders)
                    ->whereIn('status', $activeStatusValues)
                    ->whereBetween('due_at', [$todayStart, $todayEnd])
                    ->count(),
                'newToday' => (clone $orders)
                    ->where('status', OrderStatus::Received->value)
                    ->whereBetween('created_at', [$todayStart, $todayEnd])
                    ->count(),
                'ready' => (clone $orders)
                    ->where('status', OrderStatus::Ready->value)
                    ->count(),
            ],
            'shortcuts' => $shortcuts,
            'navigation' => [
                [
                    'label' => 'Beranda',
                    'url' => CashierDashboard::getUrl(),
                    'icon' => 'heroicon-o-home',
                    'active' => true,
                ],
                [
                    'label' => 'Pelanggan',
                    'url' => CustomerResource::getUrl('index'),
                    'icon' => 'heroicon-o-users',
                    'active' => false,
                ],
                [
                    'label' => 'Kasir',
                    'url' => PointOfSale::getUrl(),
                    'icon' => 'heroicon-o-plus-circle',
                    'active' => false,
                    'primary' => true,
                ],
                [
                    'label' => 'Order',
                    'url' => OrderResource::getUrl('index'),
                    'icon' => 'heroicon-o-clipboard-document-list',
                    'active' => false,
                ],
                [
                    'label' => 'Lainnya',
                    'url' => CashDrawerRequestResource::canAccess()
                        ? CashDrawerRequestResource::getUrl('index')
                        : AttendanceResource::getUrl('index'),
                    'icon' => 'heroicon-o-ellipsis-horizontal-circle',
                    'active' => false,
                ],
            ],
        ];
    }

    private static function authenticatedActor(): ?User
    {
        $authenticatedUserId = Auth::id();

        return $authenticatedUserId === null
            ? null
            : User::query()->find($authenticatedUserId);
    }
}
