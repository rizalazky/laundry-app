<?php

namespace App\Filament\App\Resources\Services\Schemas;

use App\Enums\ServiceUnit;
use App\Models\Branch;
use App\Filament\Forms\Components\IdrInput;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Unique;

class ServiceForm
{
    public static function configure(Schema $schema): Schema
    {
        $tenantId = Auth::user()?->tenant_id;

        return $schema
            ->components([
                Section::make('Informasi Layanan')
                    ->columns(2)
                    ->schema([
                        TextInput::make('name')
                            ->label('Nama Layanan')
                            ->required()
                            ->maxLength(255)
                            ->unique(
                                ignoreRecord: true,
                                modifyRuleUsing: fn (Unique $rule): Unique => $rule
                                    ->where('tenant_id', $tenantId)
                                    ->whereNull('deleted_at'),
                            ),

                        Select::make('unit')
                            ->label('Satuan')
                            ->options(ServiceUnit::options())
                            ->default(ServiceUnit::Kilogram->value)
                            ->required()
                            ->native(false),

                        IdrInput::make('price')
                            ->label('Harga Standar')
                            ->rule('numeric')
                            ->minValue(0)
                            ->maxValue(9999999999)
                            ->prefix('Rp')
                            ->required(),

                        Select::make('commission_method')
                            ->label('Metode Komisi')
                            ->options([
                                'fixed' => 'Nominal Tetap per Satuan',
                                'percentage' => 'Persentase dari Harga Setelah Diskon',
                            ])
                            ->default('fixed')
                            ->required()
                            ->native(false),

                        IdrInput::make('commission_value')
                            ->label(fn (Get $get): string => $get('commission_method') === 'percentage' ? 'Persentase Komisi' : 'Komisi per Satuan')
                            ->rule('numeric')
                            ->minValue(0)
                            ->maxValue(fn (Get $get): int => $get('commission_method') === 'percentage' ? 100 : 9999999999)
                            ->prefix(fn (Get $get): ?string => $get('commission_method') === 'percentage' ? null : 'Rp')
                            ->suffix(fn (Get $get): ?string => $get('commission_method') === 'percentage' ? '%' : null)
                            ->default(0)
                            ->required(),

                        TextInput::make('estimated_hours')
                            ->label('Estimasi Pengerjaan')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->maxValue(2160)
                            ->suffix('jam'),

                        Toggle::make('is_active')
                            ->label('Layanan Aktif')
                            ->default(true)
                            ->inline(false),
                    ]),

                Section::make('Harga Khusus per Cabang')
                    ->description('Kosongkan jika semua cabang memakai harga standar.')
                    ->schema([
                        Repeater::make('branchPrices')
                            ->hiddenLabel()
                            ->relationship('branchPrices')
                            ->defaultItems(0)
                            ->addActionLabel('Tambah harga cabang')
                            ->columns(2)
                            ->schema([
                                Select::make('branch_id')
                                    ->label('Cabang')
                                    ->options(fn (Get $get): array => self::branchOptions($tenantId, $get('branch_id')))
                                    ->required()
                                    ->native(false)
                                    ->distinct()
                                    ->disableOptionsWhenSelectedInSiblingRepeaterItems(),

                                IdrInput::make('price')
                                    ->label('Harga di Cabang Ini')
                                    ->rule('numeric')
                                    ->minValue(0)
                                    ->maxValue(9999999999)
                                    ->prefix('Rp')
                                    ->required(),
                            ]),
                    ]),
            ]);
    }

    public static function branchOptions(?int $tenantId, mixed $selectedBranchId): array
    {
        if ($tenantId === null) {
            return [];
        }

        return Branch::query()
            ->where('tenant_id', $tenantId)
            ->where(function ($query) use ($selectedBranchId): void {
                $query->where('is_active', true);

                if (filled($selectedBranchId)) {
                    $query->orWhereKey($selectedBranchId);
                }
            })
            ->orderBy('name')
            ->get(['id', 'name', 'is_active'])
            ->mapWithKeys(fn (Branch $branch): array => [
                $branch->getKey() => $branch->name . ($branch->is_active ? '' : ' (Inactive)'),
            ])
            ->all();
    }
}
