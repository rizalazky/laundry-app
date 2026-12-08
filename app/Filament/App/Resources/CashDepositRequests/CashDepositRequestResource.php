<?php

namespace App\Filament\App\Resources\CashDepositRequests;

use App\Actions\Accounting\GetFinancialClearingBalance;
use App\Filament\App\Resources\CashDepositRequests\Pages\CreateCashDepositRequest;
use App\Filament\App\Resources\CashDepositRequests\Pages\ListCashDepositRequests;
use App\Models\Branch;
use App\Models\CashDepositRequest;
use App\Models\CashSettlement;
use Filament\Facades\Filament;
use Filament\Forms\Components\Placeholder;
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
use BackedEnum;
use DomainException;
use UnitEnum;

class CashDepositRequestResource extends Resource
{
    protected static ?string $model = CashDepositRequest::class;
    protected static bool $isScopedToTenant = false;
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-banknotes';
    protected static string|UnitEnum|null $navigationGroup = 'Keuangan & Laporan';
    protected static ?int $navigationSort = 15;
    protected static ?string $navigationLabel = 'Pengajuan Setoran Kas';
    protected static ?string $modelLabel = 'Pengajuan Setoran Kas';
    protected static ?string $pluralModelLabel = 'Pengajuan Setoran Kas';

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user !== null && $user->is_active && $user->tenant_id !== null
            && $user->role !== 'tenant_owner'
            && $user->hasPermissionTo('cash_settlements.request');
    }

    public static function canCreate(): bool
    {
        return static::canAccess();
    }

    public static function getEloquentQuery(): Builder
    {
        $user = Auth::user();

        return parent::getEloquentQuery()
            ->where('tenant_id', $user?->tenant_id)
            ->where('branch_id', \Filament\Facades\Filament::getTenant()?->getKey())
            ->with(['branch', 'requester', 'reviewer', 'targetBank', 'settlement'])
            ->latest('requested_at');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Setoran Kas Laci')
                ->description('Ajukan nominal setoran kas yang akan diserahkan ke rekening bank tenant. Jurnal dibuat setelah owner memverifikasi dan menyetujui pengajuan.')
                ->columns(2)
                ->schema([
                    Placeholder::make('available_cash_balance')
                        ->label('Saldo Kas Laci Menurut Pembukuan')
                        ->content(function (): string {
                            $branch = Filament::getTenant();

                            if (! $branch instanceof Branch) {
                                return 'Cabang aktif tidak ditemukan.';
                            }

                            try {
                                $sourceType = $branch->is_workshop
                                    ? CashSettlement::SOURCE_WORKSHOP_CASH
                                    : CashSettlement::SOURCE_OUTLET_CASH;

                                $balance = app(GetFinancialClearingBalance::class)->handle(
                                    tenantId: (int) $branch->tenant_id,
                                    branchId: (int) $branch->getKey(),
                                    sourceType: $sourceType,
                                );

                                return 'Rp '.number_format((float) $balance, 2, ',', '.')
                                    .' — saldo buku, cocokkan dengan uang fisik sebelum mengajukan setoran.';
                            } catch (DomainException $exception) {
                                return $exception->getMessage();
                            }
                        })
                        ->columnSpanFull(),
                    TextInput::make('amount')
                        ->label('Nominal Setoran')
                        ->helperText('Masukkan jumlah uang tunai yang benar-benar akan disetorkan. Owner akan memverifikasi nominal sebelum jurnal dibuat.')
                        ->numeric()->minValue(0.01)->step('0.01')->prefix('Rp')->required(),
                    Textarea::make('notes')
                        ->label('Catatan Setoran')
                        ->placeholder('Contoh: Setoran kas akhir shift pagi')
                        ->rows(3)->maxLength(2000)->columnSpanFull(),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('requested_at')->label('Tanggal Pengajuan')->dateTime('d M Y H:i')->sortable(),
                TextColumn::make('amount')->label('Diajukan')->money('IDR')->sortable(),
                TextColumn::make('verified_amount')->label('Diverifikasi')->money('IDR')->placeholder('—'),
                TextColumn::make('notes')->label('Catatan')->limit(50)->placeholder('—'),
                TextColumn::make('status')->label('Status')->badge()
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        CashDepositRequest::STATUS_PENDING => 'Menunggu Owner',
                        CashDepositRequest::STATUS_POSTED => 'Disetujui & Dijurnal',
                        CashDepositRequest::STATUS_REJECTED => 'Ditolak',
                        default => $state,
                    })
                    ->color(fn (string $state): string => match ($state) {
                        CashDepositRequest::STATUS_PENDING => 'warning',
                        CashDepositRequest::STATUS_POSTED => 'success',
                        CashDepositRequest::STATUS_REJECTED => 'danger',
                        default => 'gray',
                    }),
                TextColumn::make('review_note')->label('Catatan Owner')->limit(45)->placeholder('—'),
                TextColumn::make('reference_number')->label('Referensi Setoran')->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('status')->label('Status')->options([
                    CashDepositRequest::STATUS_PENDING => 'Menunggu Owner',
                    CashDepositRequest::STATUS_POSTED => 'Disetujui & Dijurnal',
                    CashDepositRequest::STATUS_REJECTED => 'Ditolak',
                ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCashDepositRequests::route('/'),
            'create' => CreateCashDepositRequest::route('/create'),
        ];
    }
}
