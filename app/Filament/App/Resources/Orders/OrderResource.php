<?php

namespace App\Filament\App\Resources\Orders;

use App\Filament\App\Resources\Orders\Pages\CreateOrder;
use App\Filament\App\Resources\Orders\Pages\ListOrders;
use App\Filament\App\Resources\Orders\Pages\ViewOrder;
use App\Filament\App\Resources\Orders\RelationManagers\CommissionLogsRelationManager;
use App\Filament\App\Resources\Orders\RelationManagers\CourierTasksRelationManager;
use App\Filament\App\Resources\Orders\RelationManagers\PaymentsRelationManager;
use App\Filament\App\Resources\Orders\RelationManagers\ProductionLogsRelationManager;
use App\Filament\App\Resources\Orders\RelationManagers\StatusLogsRelationManager;
use App\Filament\App\Resources\Orders\RelationManagers\TransferPaymentSubmissionsRelationManager;
use App\Filament\App\Resources\Orders\Schemas\OrderForm;
use App\Filament\App\Resources\Orders\Schemas\OrderInfolist;
use App\Filament\App\Resources\Orders\Tables\OrdersTable;
use App\Models\Branch;
use App\Models\Order;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

class OrderResource extends Resource
{
    protected static ?string $model = Order::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-shopping-bag';

    protected static string|UnitEnum|null $navigationGroup = 'Operasional';

    protected static ?int $navigationSort = 10;

    protected static ?string $recordTitleAttribute = 'invoice_no';

    protected static ?string $navigationLabel = 'Order';

    protected static ?string $modelLabel = 'Order';

    protected static ?string $pluralModelLabel = 'Order';

    public static function canAccess(): bool
    {
        $user = Auth::user();

        // The Order pages are the cashier's workspace (receipts, payments,
        // handover). Production operators work from the workshop queue, so
        // the resource stays hidden from them even when their role matrix
        // grants orders.view for production screens.
        return $user !== null
            && $user->is_active
            && $user->tenant_id !== null
            && in_array($user->role, ['tenant_owner', 'branch_manager', 'cashier'], true)
            && $user->hasPermissionTo('orders.view');
    }

    public static function getEloquentQuery(): Builder
    {
        $user = Auth::user();

        $query = parent::getEloquentQuery()
            ->where('tenant_id', $user?->tenant_id);

        if ($user === null || $user->tenant_id === null) {
            return $query->whereRaw('1 = 0');
        }

        if ($user->role === 'tenant_owner') {
            return $query;
        }

        $assignedBranchIds = $user->branches()
            ->where('branches.tenant_id', $user->tenant_id)
            ->where('branches.is_active', true)
            ->pluck('branches.id')
            ->all();

        // Orders handled by a workshop belong to the outlet branch and only
        // carry workshop_id = workshop, so matching branch_id alone (and
        // Filament's tenancy scope, which filters branch_id = current
        // branch) left the operator Order page empty in workshop context.
        // Bypass that scope and re-check tenant + assigned location here,
        // keeping the current branch context as the visible location.
        $query->withoutGlobalScope(Filament::getCurrentPanel()?->getTenancyScopeName() ?? 'app_tenancy');

        $currentBranch = Filament::getTenant();

        if ($currentBranch instanceof Branch && (int) $currentBranch->tenant_id === (int) $user->tenant_id) {
            return $query
                ->where(fn (Builder $location): Builder => $location
                    ->where('branch_id', $currentBranch->getKey())
                    ->orWhere('workshop_id', $currentBranch->getKey()))
                ->where(fn (Builder $assigned): Builder => $assigned
                    ->whereIn('branch_id', $assignedBranchIds)
                    ->orWhereIn('workshop_id', $assignedBranchIds));
        }

        return $query->where(fn (Builder $assigned): Builder => $assigned
            ->whereIn('branch_id', $assignedBranchIds)
            ->orWhereIn('workshop_id', $assignedBranchIds));
    }

    public static function form(Schema $schema): Schema
    {
        return OrderForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return OrderInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return OrdersTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            PaymentsRelationManager::class,
            TransferPaymentSubmissionsRelationManager::class,
            CommissionLogsRelationManager::class,
            CourierTasksRelationManager::class,
            StatusLogsRelationManager::class,
            ProductionLogsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListOrders::route('/'),
            'create' => CreateOrder::route('/create'),
            'view' => ViewOrder::route('/{record}'),
        ];
    }
}
