<?php

namespace App\Filament\Owner\Resources\Branches\Schemas;

use App\Models\Branch;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Unique;

class BranchForm
{
    public static function configure(Schema $schema): Schema
    {
        $tenantId = Auth::user()?->tenant_id;

        return $schema->components([
            Section::make('Informasi Lokasi')
                ->columns(2)
                ->schema([
                    TextInput::make('name')
                        ->label('Nama Lokasi')
                        ->required()
                        ->maxLength(255),

                    TextInput::make('code')
                        ->label('Kode Lokasi')
                        ->required()
                        ->maxLength(20)
                        ->alphaDash()
                        ->unique(
                            ignoreRecord: true,
                            modifyRuleUsing: fn (Unique $rule): Unique => $rule->where('tenant_id', $tenantId),
                        ),

                    Select::make('is_workshop')
                        ->label('Jenis Lokasi')
                        ->options([
                            0 => 'Outlet',
                            1 => 'Workshop',
                        ])
                        ->default(0)
                        ->required()
                        ->live()
                        ->native(false)
                        ->visible(fn (?Branch $record): bool => $record === null),

                    TextInput::make('location_type_display')
                        ->label('Jenis Lokasi')
                        ->formatStateUsing(fn (?Branch $record): string => $record?->is_workshop ? 'Workshop' : 'Outlet')
                        ->disabled()
                        ->dehydrated(false)
                        ->helperText('Jenis lokasi tidak dapat diubah setelah lokasi dibuat.')
                        ->visible(fn (?Branch $record): bool => $record !== null),

                    TextInput::make('phone')
                        ->label('Nomor Telepon')
                        ->tel()
                        ->maxLength(25),

                    Textarea::make('address')
                        ->label('Alamat')
                        ->rows(3)
                        ->columnSpanFull(),

                    Toggle::make('is_active')
                        ->label('Lokasi Aktif')
                        ->default(true)
                        ->inline(false),
                ]),

            Section::make('Pengaturan Paket Produksi')
                ->description('Tentukan siapa yang mengelompokkan item order menjadi paket produksi.')
                ->visible(fn (Get $get): bool => ! (bool) $get('is_workshop'))
                ->schema([
                    Select::make('package_grouping_mode')
                        ->label('Pengelompokan Paket Produksi')
                        ->options([
                            'operator' => 'Operator Produksi',
                            'cashier' => 'Kasir',
                        ])
                        ->default('operator')
                        ->required()
                        ->native(false)
                        ->helperText('Mode Kasir menampilkan kontrol grouping opsional saat membuat order. Jika dilewati, sistem tetap membuat satu Paket Utama.'),
                ]),

            Section::make('Pengaturan Workshop')
                ->description('Tentukan workshop yang melayani proses pencucian untuk outlet ini.')
                ->visible(fn (Get $get): bool => ! (bool) $get('is_workshop'))
                ->schema([
                    Select::make('workshop_ids')
                        ->label('Workshop yang Ditugaskan')
                        ->multiple()
                        ->searchable()
                        ->preload()
                        ->options(fn (): array => Branch::query()
                            ->where('tenant_id', $tenantId)
                            ->where('is_workshop', true)
                            ->where('is_active', true)
                            ->orderBy('name')
                            ->pluck('name', 'id')
                            ->all())
                        ->helperText('Satu outlet dapat dilayani oleh beberapa workshop.'),

                    Select::make('default_workshop_id')
                        ->label('Workshop Default')
                        ->searchable()
                        ->native(false)
                        ->options(fn (Get $get): array => Branch::query()
                            ->where('tenant_id', $tenantId)
                            ->where('is_workshop', true)
                            ->where('is_active', true)
                            ->whereIn('id', $get('workshop_ids') ?? [])
                            ->orderBy('name')
                            ->pluck('name', 'id')
                            ->all())
                        ->placeholder('Pilih setelah workshop ditugaskan')
                        ->helperText('Digunakan sebagai workshop tujuan otomatis untuk order baru.'),
                ]),
        ]);
    }
}
