<?php

namespace App\Filament\Pages;

use App\Models\Plan;
use App\Models\PlatformSetting;
use App\Models\User;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use UnitEnum;

class SubscriptionSettings extends Page implements HasSchemas
{
    use InteractsWithSchemas;

    protected string $view = 'filament.pages.subscription-settings';

    protected static ?string $slug = 'subscription-settings';

    protected static ?string $navigationLabel = 'Subscription Settings';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-adjustments-horizontal';

    protected static string|UnitEnum|null $navigationGroup = 'SaaS Platform';

    protected static ?int $navigationSort = 80;

    public ?array $data = [];

    /** @var array<string, string> */
    public array $planOptions = [];

    public static function canAccess(): bool
    {
        $userId = Auth::id();
        $user = $userId === null ? null : User::query()->find($userId);

        return $user !== null
            && $user->is_active
            && $user->role === 'super_admin'
            && $user->tenant_id === null;
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->planOptions = Plan::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->pluck('name', 'code')
            ->all();

        $this->form->fill([
            'registrationEnabled' => (bool) $this->setting('registration_enabled', true),
            'trialEnabled' => (bool) $this->setting('trial_enabled', true),
            'trialDays' => max(0, (int) $this->setting('trial_days', 30)),
            'gracePeriodDays' => max(0, (int) $this->setting('grace_period_days', 3)),
            'defaultPlanCode' => (string) $this->setting('default_plan_code', 'starter'),
        ]);
    }

    public function hydrate(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public function form(Schema $schema): Schema
    {
        abort_unless(static::canAccess(), 403);

        return $schema
            ->components([
                Section::make('Registrasi & Trial')
                    ->description('Pengaturan ini berlaku untuk tenant baru. Perubahan durasi dan paket default tidak mengubah snapshot subscription tenant yang sudah berjalan.')
                    ->columns(2)
                    ->schema([
                        Toggle::make('registrationEnabled')
                            ->label('Buka pendaftaran tenant baru')
                            ->helperText('Jika dinonaktifkan, pengunjung tidak dapat membuat akun bisnis baru.')
                            ->default(true)
                            ->columnSpanFull(),

                        Toggle::make('trialEnabled')
                            ->label('Aktifkan masa trial')
                            ->helperText('Jika dinonaktifkan, tenant baru tidak mendapatkan masa trial.')
                            ->default(true)
                            ->columnSpanFull(),

                        TextInput::make('trialDays')
                            ->label('Durasi Trial (Hari)')
                            ->helperText('Isi 0 untuk tidak memberikan durasi trial.')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->maxValue(3650)
                            ->required(),

                        TextInput::make('gracePeriodDays')
                            ->label('Grace Period (Hari)')
                            ->helperText('Masa toleransi setelah periode berbayar berakhir.')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->maxValue(3650)
                            ->required(),

                        Select::make('defaultPlanCode')
                            ->label('Paket Default Tenant Baru')
                            ->options(fn (): array => Plan::query()
                                ->where('is_active', true)
                                ->orderBy('sort_order')
                                ->orderBy('name')
                                ->pluck('name', 'code')
                                ->all())
                            ->searchable()
                            ->required()
                            ->rules([
                                Rule::exists('plans', 'code')->where('is_active', true),
                            ])
                            ->helperText('Hanya paket yang masih aktif yang dapat dipilih sebagai paket default.')
                            ->columnSpanFull(),
                    ]),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        abort_unless(static::canAccess(), 403);

        $validated = $this->form->getState();

        DB::transaction(function () use ($validated): void {
            foreach ([
                'registration_enabled' => (bool) $validated['registrationEnabled'],
                'trial_enabled' => (bool) $validated['trialEnabled'],
                'trial_days' => (int) $validated['trialDays'],
                'grace_period_days' => (int) $validated['gracePeriodDays'],
                'default_plan_code' => $validated['defaultPlanCode'],
            ] as $key => $value) {
                PlatformSetting::query()->updateOrCreate(
                    ['key' => $key],
                    ['value' => $value],
                );
            }
        });

        Notification::make()
            ->title('Pengaturan subscription berhasil disimpan')
            ->success()
            ->send();
    }

    private function setting(string $key, mixed $default): mixed
    {
        return PlatformSetting::query()
            ->where('key', $key)
            ->first()
            ?->value ?? $default;
    }
}
