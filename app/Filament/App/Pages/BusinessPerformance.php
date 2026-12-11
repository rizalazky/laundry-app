<?php

namespace App\Filament\App\Pages;

use App\Actions\Analytics\GetBusinessPerformanceAnalytics;
use App\Models\Branch;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use DomainException;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;
use BackedEnum;
use UnitEnum;

class BusinessPerformance extends Page implements HasSchemas
{
    use InteractsWithSchemas;

    protected string $view = 'filament.app.pages.business-performance';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-chart-pie';

    protected static ?string $navigationLabel = 'Performa Usaha';

    protected static string|UnitEnum|null $navigationGroup = 'Keuangan & Laporan';

    protected static ?int $navigationSort = 11;

    protected static ?string $slug = 'performa-usaha';

    public ?array $data = [];

    protected function getForms(): array
    {
        return ['filtersForm'];
    }

    public static function canAccess(): bool
    {
        $user = static::authenticatedActor();

        return $user !== null
            && $user->is_active
            && $user->tenant_id !== null
            && $user->hasPermissionTo('reports.view');
    }

    /**
     * Re-check page access for every subsequent Livewire request.
     */
    public function hydrate(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public function mount(): void
    {
        $today = CarbonImmutable::today();

        $this->filtersForm->fill([
            'fromDate' => $today->startOfMonth()->toDateString(),
            'toDate' => $today->toDateString(),
            'branchId' => Auth::user()?->role === 'tenant_owner'
                ? 'all'
                : (string) (Filament::getTenant()?->getKey() ?? ''),
        ]);
    }

    public function filtersForm(Schema $schema): Schema
    {
        return $schema
            ->components([
                DatePicker::make('fromDate')
                    ->label('Dari tanggal')
                    ->format('Y-m-d')
                    ->native(false)
                    ->required()
                    ->live(),
                DatePicker::make('toDate')
                    ->label('Sampai tanggal')
                    ->format('Y-m-d')
                    ->native(false)
                    ->required()
                    ->live(),
                Select::make('branchId')
                    ->label('Outlet')
                    ->options(fn (): array => ['all' => 'Semua outlet'] + $this->getBranchOptions())
                    ->searchable()
                    ->native(false)
                    ->required()
                    ->live()
                    ->visible(fn (): bool => Auth::user()?->role === 'tenant_owner'),
            ])
            ->columns(3)
            ->statePath('data');
    }

    /**
     * @return array<int|string, string>
     */
    public function getBranchOptions(): array
    {
        abort_unless(static::canAccess(), 403);

        $user = static::authenticatedActor();

        abort_unless($user !== null, 403);

        return Branch::query()
            ->where('tenant_id', $user->tenant_id)
            ->where('is_active', true)
            ->where('is_workshop', false)
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function getAnalytics(): array
    {
        abort_unless(static::canAccess(), 403);

        try {
            $today = CarbonImmutable::today();
            $fromDate = $this->data['fromDate'] ?? $today->startOfMonth()->toDateString();
            $toDate = $this->data['toDate'] ?? $today->toDateString();

            if (! is_string($fromDate) || ! is_string($toDate) || trim($fromDate) === '' || trim($toDate) === '') {
                return ['error' => 'Pilih tanggal laporan yang valid.'];
            }

            $from = CarbonImmutable::parse($fromDate)->startOfDay();
            $to = CarbonImmutable::parse($toDate)->endOfDay();

            if ($from->greaterThan($to)) {
                return ['error' => 'Tanggal awal tidak boleh melewati tanggal akhir.'];
            }

            $user = static::authenticatedActor();

            abort_unless($user !== null, 403);
            $branchId = $user?->role === 'tenant_owner'
                ? (($this->data['branchId'] ?? 'all') === 'all' ? null : (int) $this->data['branchId'])
                : (int) (Filament::getTenant()?->getKey() ?? 0);

            return app(GetBusinessPerformanceAnalytics::class)->handle(
                (int) $user->tenant_id,
                $from,
                $to,
                $branchId,
            );
        } catch (DomainException $exception) {
            return ['error' => $exception->getMessage()];
        } catch (\InvalidArgumentException) {
            return ['error' => 'Pilih tanggal laporan yang valid.'];
        }
    }

    private static function authenticatedActor(): ?User
    {
        $authenticatedUserId = Auth::id();

        return $authenticatedUserId === null
            ? null
            : User::query()->find($authenticatedUserId);
    }

    public function formatMoney(string|int|float|null $amount): string
    {
        $value = (string) ($amount ?? '0');
        $negative = str_starts_with($value, '-');
        $value = ltrim($value, '-');
        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '00');
        $fraction = str_pad(substr($fraction, 0, 2), 2, '0');
        $whole = preg_replace('/\B(?=(\d{3})+(?!\d))/', '.', $whole) ?? $whole;

        return ($negative ? '-' : '').'Rp '.$whole.','.$fraction;
    }
}
