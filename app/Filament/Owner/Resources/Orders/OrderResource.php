<?php

namespace App\Filament\Owner\Resources\Orders;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Filament\App\Resources\Orders\RelationManagers\PaymentsRelationManager;
use App\Filament\App\Resources\Orders\RelationManagers\TransferPaymentSubmissionsRelationManager;
use App\Filament\App\Resources\Orders\Schemas\OrderInfolist;
use App\Models\Branch;
use App\Models\Order;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

class OrderResource extends Resource
{
    protected static ?string $model = Order::class;

    protected static bool $isScopedToTenant = false;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-clipboard-document-list';

    protected static string|UnitEnum|null $navigationGroup = 'Outlet & Workshop';

    protected static ?int $navigationSort = 5;

    protected static ?string $recordTitleAttribute = 'invoice_no';

    protected static ?string $navigationLabel = 'Pesanan';

    protected static ?string $modelLabel = 'Pesanan';

    protected static ?string $pluralModelLabel = 'Pesanan';

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user !== null
            && $user->is_active
            && $user->role === 'tenant_owner'
            && $user->tenant_id !== null;
    }

    public static function canViewAny(): bool
    {
        return static::canAccess()
            && Auth::user()->hasPermissionTo('orders.view');
    }

    public static function canView(Model $record): bool
    {
        $user = Auth::user();

        return static::canViewAny()
            && (int) $record->tenant_id === (int) $user->tenant_id
            && $record->branch !== null
            && (int) $record->branch->tenant_id === (int) $user->tenant_id;
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        $tenantId = Auth::user()?->tenant_id;

        if ($tenantId === null || Auth::user()?->role !== 'tenant_owner') {
            return parent::getEloquentQuery()->whereRaw('1 = 0');
        }

        return parent::getEloquentQuery()
            ->where('orders.tenant_id', $tenantId)
            ->whereHas('branch', fn (Builder $query): Builder => $query->where('branches.tenant_id', $tenantId))
            ->with(['branch', 'customer']);
    }

    public static function infolist(Schema $schema): Schema
    {
        return OrderInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        $tenantId = Auth::user()?->tenant_id;

        return $table
            ->defaultSort('order_date', 'desc')
            ->columns([
                TextColumn::make('invoice_no')
                    ->label('No. Nota')
                    ->searchable()
                    ->sortable()
                    ->copyable(),
                TextColumn::make('branch.name')
                    ->label('Outlet')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('customer.name')
                    ->label('Pelanggan')
                    ->searchable(),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn ($state): string => $state?->label() ?? '—')
                    ->color(fn ($state): string => $state?->color() ?? 'gray'),
                TextColumn::make('delivery_confirmation')
                    ->label('Pengantaran')
                    ->state(fn ($record): ?string => $record->isDeliveredAwaitingConfirmation()
                        ? 'Diantar — menunggu konfirmasi'
                        : null)
                    ->badge()
                    ->color('info')
                    ->placeholder('—'),
                TextColumn::make('payment_status')
                    ->label('Pembayaran')
                    ->badge()
                    ->formatStateUsing(fn ($state): string => $state?->label() ?? '—')
                    ->color(fn ($state): string => $state?->color() ?? 'gray'),
                TextColumn::make('total')
                    ->label('Total')
                    ->money('IDR', locale: 'id', decimalPlaces: 2)
                    ->sortable(),
                TextColumn::make('paid_amount')
                    ->label('Dibayar')
                    ->money('IDR', locale: 'id', decimalPlaces: 2),
                TextColumn::make('balance_due')
                    ->label('Sisa Tagihan')
                    ->state(fn (Order $record): string => $record->balanceDue())
                    ->money('IDR', locale: 'id', decimalPlaces: 2),
                TextColumn::make('order_date')
                    ->label('Tanggal')
                    ->dateTime('d M Y H:i')
                    ->sortable(),
                TextColumn::make('due_at')
                    ->label('Estimasi Selesai')
                    ->dateTime('d M Y H:i')
                    ->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('branch_id')
                    ->label('Outlet')
                    ->options(fn (): array => Branch::query()
                        ->where('tenant_id', $tenantId)
                        ->orderBy('name')
                        ->pluck('name', 'id')
                        ->all()),
                SelectFilter::make('status')
                    ->label('Status')
                    ->options(OrderStatus::options())
                    ->multiple(),
                SelectFilter::make('payment_status')
                    ->label('Pembayaran')
                    ->options(PaymentStatus::options()),
            ])
            ->recordActions([
                ViewAction::make(),
            ])
            ->stackedOnMobile();
    }

    public static function getRelations(): array
    {
        return [
            PaymentsRelationManager::class,
            TransferPaymentSubmissionsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListOrders::route('/'),
            'view' => Pages\ViewOrder::route('/{record}'),
        ];
    }
}
