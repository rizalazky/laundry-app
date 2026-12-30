<?php

namespace App\Filament\App\Resources\Customers\Schemas;

use App\Models\Customer;
use App\Rules\IndonesianMobilePhone;
use Closure;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Unique;

class CustomerForm
{
    public static function configure(Schema $schema): Schema
    {
        $tenantId = Auth::user()?->tenant_id;

        return $schema
            ->components([
                Section::make('Informasi Pelanggan')
                    ->columns(['default' => 1, 'md' => 2])
                    ->schema([
                        TextInput::make('name')
                            ->label('Nama Pelanggan')
                            ->required()
                            ->maxLength(255),

                        TextInput::make('phone')
                            ->label('Nomor Telepon / WhatsApp')
                            ->tel()
                            ->required()
                            ->maxLength(25)
                            ->helperText('Wajib diisi. Invoice dan pemberitahuan siap ambil dikirim ke nomor WhatsApp ini.')
                            ->live(onBlur: true)
                            ->afterStateUpdated(fn ($set, ?string $state) => $set('phone', Customer::normalizePhone($state)))
                            ->dehydrateStateUsing(fn (?string $state): ?string => Customer::normalizePhone($state))
                            ->rules(function (?Customer $record) use ($tenantId): array {
                                return [
                                    new IndonesianMobilePhone,
                                    function (string $attribute, mixed $value, Closure $fail) use ($tenantId, $record): void {
                                        $normalizedPhone = Customer::normalizePhone(is_string($value) ? $value : null);

                                        if ($normalizedPhone === null) {
                                            return;
                                        }

                                        $duplicateExists = Customer::query()
                                            ->where('tenant_id', $tenantId)
                                            ->where('phone', $normalizedPhone)
                                            ->when($record !== null, fn ($query) => $query->whereKeyNot($record->getKey()))
                                            ->exists();

                                        if ($duplicateExists) {
                                            $fail('Nomor telepon / WhatsApp sudah digunakan oleh pelanggan lain.');
                                        }
                                    },
                                ];
                            }),

                        TextInput::make('email')
                            ->label('Email')
                            ->email()
                            ->maxLength(255)
                            ->unique(
                                ignoreRecord: true,
                                modifyRuleUsing: fn (Unique $rule): Unique => $rule
                                    ->where('tenant_id', $tenantId)
                                    ->whereNull('deleted_at'),
                            ),

                        Textarea::make('address')
                            ->label('Alamat')
                            ->rows(3)
                            ->columnSpanFull(),
                    ]),
            ]);
    }
}
