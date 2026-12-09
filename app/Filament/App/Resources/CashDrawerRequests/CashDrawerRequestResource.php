<?php

namespace App\Filament\App\Resources\CashDrawerRequests;

use App\Filament\Forms\Components\IdrInput;
use App\Filament\App\Resources\CashDrawerRequests\Pages\CreateCashDrawerRequest;
use App\Filament\App\Resources\CashDrawerRequests\Pages\ListCashDrawerRequests;
use App\Models\CashDrawerRequest;
use App\Models\Branch;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

class CashDrawerRequestResource extends Resource
{
    protected static ?string $model = CashDrawerRequest::class;
    protected static bool $isScopedToTenant = false;
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-banknotes';
    protected static string|UnitEnum|null $navigationGroup = 'Keuangan & Laporan';
    protected static ?int $navigationSort = 16;
    protected static ?string $navigationLabel = 'Permintaan Kas Laci';
    protected static ?string $modelLabel = 'Permintaan Kas Laci';
    protected static ?string $pluralModelLabel = 'Permintaan Kas Laci';

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user !== null && $user->is_active && $user->tenant_id !== null
            && $user->hasPermissionTo('cash_drawer_requests.create');
    }

    public static function canCreate(): bool
    {
        return static::canAccess();
    }

    public static function getEloquentQuery(): Builder
    {
        $user = Auth::user();
        $query = parent::getEloquentQuery()
            ->where('tenant_id', $user?->tenant_id)
            ->with(['branch', 'requester', 'approver', 'fulfiller', 'sourceBank'])
            ->latest('requested_at');

        if ($user?->role !== 'tenant_owner') {
            $query->where('branch_id', Filament::getTenant()?->getKey());
        }

        return $query;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Ajukan Dana Kas Laci')->columns(['default' => 1, 'md' => 2])->schema([
                IdrInput::make('amount')
                    ->label('Nominal yang Dibutuhkan')
                    ->rule('numeric')->minValue(0.01)->step('0.01')->prefix('Rp')->required(),
                Textarea::make('purpose')
                    ->label('Keperluan Dana')
                    ->rows(4)->maxLength(2000)->columnSpanFull()->required(),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('requested_at')->label('Tanggal Pengajuan')->dateTime('d M Y H:i')->sortable(),
                TextColumn::make('branch.name')->label('Outlet / Workshop'),
                TextColumn::make('amount')->label('Nominal')->money('IDR', locale: 'id', decimalPlaces: 2)->sortable(),
                TextColumn::make('purpose')->label('Keperluan')->limit(55),
                TextColumn::make('status')->label('Status')->badge()
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        CashDrawerRequest::STATUS_PENDING => 'Menunggu',
                        CashDrawerRequest::STATUS_APPROVED => 'Disetujui',
                        CashDrawerRequest::STATUS_REJECTED => 'Ditolak',
                        CashDrawerRequest::STATUS_FULFILLED => 'Direalisasikan',
                        default => $state,
                    })
                    ->color(fn (string $state): string => match ($state) {
                        CashDrawerRequest::STATUS_PENDING => 'warning',
                        CashDrawerRequest::STATUS_APPROVED => 'info',
                        CashDrawerRequest::STATUS_REJECTED => 'danger',
                        CashDrawerRequest::STATUS_FULFILLED => 'success',
                        default => 'gray',
                    }),
                TextColumn::make('review_note')->label('Catatan Owner')->limit(40)->placeholder('—')->visibleFrom('md'),
                TextColumn::make('reference_number')->label('Bukti Realisasi')->placeholder('—')->visibleFrom('md'),
            ])
            ->filters([
                SelectFilter::make('status')->options([
                    CashDrawerRequest::STATUS_PENDING => 'Menunggu',
                    CashDrawerRequest::STATUS_APPROVED => 'Disetujui',
                    CashDrawerRequest::STATUS_REJECTED => 'Ditolak',
                    CashDrawerRequest::STATUS_FULFILLED => 'Direalisasikan',
                ]),
            ])
            ->stackedOnMobile();
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCashDrawerRequests::route('/'),
            'create' => CreateCashDrawerRequest::route('/create'),
        ];
    }
}
