<?php

namespace App\Filament\App\Resources\Customers\Schemas;

use App\Models\Customer;
use App\Rules\IndonesianMobilePhone;
use App\Support\MoneyFormatter;
use Closure;
use Filament\Forms\Components\Placeholder;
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

                Section::make('Ringkasan Pelanggan')
                    ->description('Dihitung dari riwayat order pelanggan ini; order dibatalkan tidak dihitung.')
                    ->columns(['default' => 2, 'md' => 4])
                    ->visible(fn (?Customer $record): bool => $record !== null)
                    ->schema([
                        Placeholder::make('total_spent_summary')
                            ->label('Total Belanja')
                            ->content(fn (?Customer $record): string => $record === null
                                ? '—'
                                : 'Rp '.MoneyFormatter::format($record->totalSpent())),

                        Placeholder::make('outstanding_balance_summary')
                            ->label('Piutang')
                            ->content(fn (?Customer $record): string => $record === null
                                ? '—'
                                : 'Rp '.MoneyFormatter::format($record->outstandingBalance())),

                        Placeholder::make('membership_summary')
                            ->label('Membership')
                            ->content(function (?Customer $record): string {
                                $membership = $record?->activeMembership();

                                if ($membership === null) {
                                    return 'Tidak ada membership aktif';
                                }

                                $tier = $membership->memberTier?->name ?? 'Member';
                                $expiry = $membership->expired_at?->format('d M Y');

                                return $expiry === null ? $tier : $tier.' (s.d. '.$expiry.')';
                            }),

                        Placeholder::make('loyalty_points_summary')
                            ->label('Poin')
                            ->content(fn (?Customer $record): string => number_format((int) ($record?->loyalty_points ?? 0), 0, ',', '.').' poin'),
                    ]),
            ]);
    }
}
