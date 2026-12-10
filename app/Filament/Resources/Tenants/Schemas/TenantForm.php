<?php

namespace App\Filament\Resources\Tenants\Schemas;

use App\Models\Plan;
use App\Models\Tenant;
use App\Models\User;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class TenantForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Profil Bisnis Laundry')
                    ->columns(2)
                    ->schema([
                        TextInput::make('name')
                            ->label('Nama Brand Laundry')
                            ->required()
                            ->maxLength(255)
                            ->live(onBlur: true)
                            ->afterStateUpdated(fn ($state, callable $set) => $set('slug', Str::slug($state))),

                        TextInput::make('slug')
                            ->required()
                            ->unique(table: Tenant::class, column: 'slug', ignoreRecord: true)
                            ->maxLength(255),

                        TextInput::make('owner_email')
                            ->label('Email Owner')
                            ->email()
                            ->required()
                            ->visibleOn('create')
                            ->unique(table: Tenant::class, column: 'owner_email')
                            ->rules([Rule::unique(User::class, 'email')]),

                        TextInput::make('phone')
                            ->label('No. WhatsApp Bisnis')
                            ->tel()
                            ->maxLength(25),
                    ]),

                Section::make('Paket & Langganan')
                    ->description('Tenant baru akan langsung mendapatkan subscription sesuai paket dan konfigurasi trial platform.')
                    ->columns(2)
                    ->visibleOn('create')
                    ->schema([
                        Select::make('plan_id')
                            ->label('Paket SaaS')
                            ->options(fn (): array => Plan::query()
                                ->where('is_active', true)
                                ->orderBy('sort_order')
                                ->orderBy('name')
                                ->pluck('name', 'id')
                                ->all())
                            ->default(fn (): ?int => app(\App\Services\SubscriptionService::class)->defaultPlan()?->getKey())
                            ->rules([
                                'required',
                                Rule::exists('plans', 'id')->where('is_active', true),
                            ])
                            ->searchable()
                            ->native(false)
                            ->required(),
                    ]),

                Section::make('Status Tenant')
                    ->columns(2)
                    ->schema([
                        Toggle::make('is_active')
                            ->label('Status Aktif')
                            ->default(true)
                            ->inline(false),
                    ]),

                Section::make('Setup Awal Owner & Cabang Utama')
                    ->columns(2)
                    ->visibleOn('create')
                    ->schema([
                        TextInput::make('owner_name')
                            ->label('Nama Lengkap Owner')
                            ->required()
                            ->maxLength(255),

                        TextInput::make('owner_password')
                            ->label('Password Login Owner')
                            ->password()
                            ->revealable()
                            ->required()
                            ->minLength(8)
                            ->dehydrated(),

                        TextInput::make('initial_branch_name')
                            ->label('Nama Cabang Pertama')
                            ->default('Cabang Pusat')
                            ->required()
                            ->maxLength(255),

                        TextInput::make('initial_branch_code')
                            ->label('Kode Cabang (URL & Invoice)')
                            ->default('PUSAT')
                            ->alphaNum()
                            ->maxLength(15)
                            ->required(),
                    ]),
            ]);
    }
}
