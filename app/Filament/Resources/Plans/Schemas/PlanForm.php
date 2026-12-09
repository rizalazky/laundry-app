<?php

namespace App\Filament\Resources\Plans\Schemas;


use App\Filament\Forms\Components\IdrInput;use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class PlanForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Informasi Paket')
                ->description('Atur identitas paket yang akan ditampilkan pada halaman Billing milik Owner.')
                ->columns(2)
                ->schema([
                    TextInput::make('name')
                        ->label('Nama Paket')
                        ->required()
                        ->maxLength(255),

                    TextInput::make('code')
                        ->label('Kode Paket')
                        ->required()
                        ->alphaDash()
                        ->maxLength(50)
                        ->unique(ignoreRecord: true),

                    Textarea::make('description')
                        ->label('Deskripsi')
                        ->rows(3)
                        ->columnSpanFull(),

                    TextInput::make('sort_order')
                        ->label('Urutan Tampilan')
                        ->numeric()
                        ->integer()
                        ->minValue(0)
                        ->default(0)
                        ->required(),

                    Toggle::make('is_active')
                        ->label('Tampilkan pada katalog Owner')
                        ->default(true)
                        ->inline(false),
                ]),

            Section::make('Harga Langganan')
                ->description('Harga disimpan sebagai snapshot pada invoice saat invoice dibuat. Gunakan 0 untuk paket gratis.')
                ->columns(2)
                ->schema([
                    IdrInput::make('monthly_price')
                        ->label('Harga Bulanan')
                        ->rule('numeric')
                        ->minValue(0)
                        ->maxValue(9999999999999.99)
                        ->prefix('Rp')
                        ->default(0)
                        ->required(),

                    IdrInput::make('yearly_price')
                        ->label('Harga Tahunan')
                        ->rule('numeric')
                        ->minValue(0)
                        ->maxValue(9999999999999.99)
                        ->prefix('Rp')
                        ->nullable(),

                    TextInput::make('currency')
                        ->label('Mata Uang')
                        ->required()
                        ->default('IDR')
                        ->length(3)
                        ->dehydrateStateUsing(fn ($state): string => strtoupper($state)),
                ]),

            Section::make('Fitur & Batas Penggunaan')
                ->description('Gunakan kode fitur yang dibaca EntitlementService, misalnya max_outlets, max_users, atau kode fitur boolean. Nilai true/false disimpan sebagai boolean, angka sebagai angka, dan unlimited sebagai teks khusus.')
                ->schema([
                    Repeater::make('features')
                        ->relationship()
                        ->label('Daftar fitur paket')
                        ->schema([
                            TextInput::make('feature_code')
                                ->label('Kode Fitur')
                                ->required()
                                ->alphaDash()
                                ->maxLength(100),

                            TextInput::make('value')
                                ->label('Nilai')
                                ->helperText('Contoh: true, false, 5, 2.5, unlimited, atau teks lain.')
                                ->required()
                                ->maxLength(255)
                                ->formatStateUsing(fn ($state): string => is_bool($state)
                                    ? ($state ? 'true' : 'false')
                                    : (string) $state)
                                ->dehydrateStateUsing(fn ($state): mixed => self::castFeatureValue($state)),
                        ])
                        ->columns(2)
                        ->defaultItems(0)
                        ->addActionLabel('Tambah fitur atau limit')
                        ->reorderable(false)
                        ->collapsible(),
                ]),
        ]);
    }

    private static function castFeatureValue(mixed $state): mixed
    {
        $value = trim((string) $state);
        $normalized = strtolower($value);

        if ($normalized === 'true' || $normalized === 'false') {
            return $normalized === 'true';
        }

        if ($normalized === 'unlimited') {
            return 'unlimited';
        }

        if (preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }

        if (is_numeric($value)) {
            return (float) $value;
        }

        return $value;
    }
}
