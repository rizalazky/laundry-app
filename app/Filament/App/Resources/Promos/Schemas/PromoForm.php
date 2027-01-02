<?php

namespace App\Filament\App\Resources\Promos\Schemas;

use App\Filament\Forms\Components\IdrInput;
use App\Models\Promo;
use Closure;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

class PromoForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Informasi Promo')->columns(2)->schema([
                TextInput::make('name')->label('Nama Promo')->required()->maxLength(255),
                Select::make('category')->label('Kategori')->options([
                    Promo::CATEGORY_BASIC => 'Basic',
                    Promo::CATEGORY_GENERAL => 'General',
                ])->required(),
                Select::make('reward_type')->label('Jenis Benefit')->options([
                    Promo::REWARD_PERCENT => 'Diskon Persentase',
                    Promo::REWARD_FIXED => 'Potongan Nominal',
                ])->required()->live(),
                IdrInput::make('reward_value')->label('Nilai Benefit')->rule('numeric')->minValue(0)->required()
                    ->rules(fn (Get $get): array => [
                        function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                            if (! is_numeric($value)) {
                                return;
                            }

                            if ($get('reward_type') === Promo::REWARD_PERCENT) {
                                if ((float) $value <= 0 || (float) $value > 100) {
                                    $fail('Persentase promo harus lebih dari 0 dan maksimal 100%.');
                                }
                            } elseif ((float) $value <= 0) {
                                $fail('Nominal promo harus lebih dari 0.');
                            }
                        },
                    ])
                    ->suffix(fn ($get): string => $get('reward_type') === Promo::REWARD_PERCENT ? '%' : 'Rp'),
                DateTimePicker::make('start_at')->label('Mulai Promo')->seconds(false),
                DateTimePicker::make('end_at')->label('Akhir Promo')->seconds(false)->afterOrEqual('start_at')
                    ->validationMessages(['after_or_equal' => 'Akhir Promo tidak boleh sebelum Mulai Promo.']),
                Toggle::make('is_active')->label('Promo Aktif')->default(true)->inline(false),
                Toggle::make('auto_apply')->label('Terapkan otomatis di POS')->default(false)->inline(false)
                    ->helperText('Promo otomatis langsung terpasang di POS tanpa kode voucher. Jika beberapa promo otomatis memenuhi syarat, hanya diskon terbesar yang diterapkan. Kode voucher yang dimasukkan kasir menggantikan promo otomatis.'),
            ]),
            Section::make('Ketentuan')->schema([
                IdrInput::make('minimum_order_amount')->label('Minimum Total Order (Rp)')
                    ->rule('numeric')->minValue(0)->nullable()->suffix('Rp')
                    ->helperText('Opsional. Kosongkan jika tanpa minimum. Berlaku untuk voucher yang terhubung ke promo ini dan untuk promo otomatis di POS; subtotal order harus mencapai nilai ini agar diskon diterapkan.'),
            ]),
        ]);
    }
}
