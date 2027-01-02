<?php

namespace App\Filament\App\Resources\PointRewards\Schemas;

use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class PointRewardForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Informasi Hadiah')->columns(2)->schema([
                TextInput::make('reward_name')->label('Nama Hadiah')->required()->maxLength(255),
                TextInput::make('points_required')->label('Poin yang Dibutuhkan')->numeric()->integer()->minValue(1)->required(),
                TextInput::make('discount_amount')->label('Nilai Voucher Hasil Tukar Poin (Rp)')->numeric()->minValue(0)->default(0)
                    ->helperText('Isi lebih dari 0 agar penukaran di menu Tukar Poin menerbitkan voucher diskon sebesar nilai ini. Kosong/0 = hadiah barang saja.'),
                TextInput::make('stock')->label('Stok')->numeric()->minValue(0)
                    ->helperText('Kosongkan jika stok tidak dibatasi.'),
                Toggle::make('is_active')->label('Hadiah Aktif')->default(true)->inline(false),
            ]),
        ]);
    }
}
