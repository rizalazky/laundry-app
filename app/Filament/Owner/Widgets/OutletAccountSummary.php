<?php

namespace App\Filament\Owner\Widgets;

use App\Models\JournalEntry;
use App\Models\User;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

class OutletAccountSummary extends TableWidget
{
    protected static ?int $sort = 4;

    protected int|string|array $columnSpan = 'full';

    protected static ?string $heading = 'Ringkasan Akun per Outlet';

    public static function canView(): bool
    {
        $user = static::authenticatedActor();

        return $user !== null
            && $user->is_active
            && $user->tenant_id !== null
            && $user->role === 'tenant_owner';
    }

    public function hydrate(): void
    {
        abort_unless(static::canView(), 403);
    }

    private static function authenticatedActor(): ?User
    {
        $authenticatedUserId = Auth::id();

        return $authenticatedUserId === null
            ? null
            : User::query()->find($authenticatedUserId);
    }

    public function table(Table $table): Table
    {
        $user = static::authenticatedActor();

        abort_unless(
            $user !== null
                && $user->is_active
                && $user->tenant_id !== null
                && $user->role === 'tenant_owner',
            403,
        );

        $query = JournalEntry::withoutGlobalScope('tenant')
            ->selectRaw('
                MIN(journal_entries.id) as id,
                journals.branch_id as branch_id,
                branches.name as branch_name,
                chart_of_accounts.code as account_code,
                chart_of_accounts.name as account_name,
                chart_of_accounts.account_type as account_type,
                SUM(journal_entries.debit) as total_debit,
                SUM(journal_entries.credit) as total_credit,
                CASE
                    WHEN chart_of_accounts.account_type IN ("asset", "expense")
                    THEN SUM(journal_entries.debit) - SUM(journal_entries.credit)
                    ELSE SUM(journal_entries.credit) - SUM(journal_entries.debit)
                END as balance
            ')
            ->join('journals', 'journals.id', '=', 'journal_entries.journal_id')
            ->join('branches', 'branches.id', '=', 'journals.branch_id')
            ->join('chart_of_accounts', 'chart_of_accounts.id', '=', 'journal_entries.coa_id')
            ->where('journal_entries.tenant_id', $user->tenant_id)
            ->where('journals.tenant_id', $user->tenant_id)
            ->where('branches.tenant_id', $user->tenant_id)
            ->where('chart_of_accounts.tenant_id', $user->tenant_id)
            ->where('branches.is_active', true)
            ->where('branches.is_workshop', false)
            ->groupBy([
                'journals.branch_id',
                'branches.name',
                'chart_of_accounts.id',
                'chart_of_accounts.code',
                'chart_of_accounts.name',
                'chart_of_accounts.account_type',
            ]);

        return $table
            ->query($query)
            ->columns([
                TextColumn::make('branch_name')
                    ->label('Outlet')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('account_code')
                    ->label('Kode Akun')
                    ->sortable(),

                TextColumn::make('account_name')
                    ->label('Nama Akun')
                    ->searchable(),

                TextColumn::make('account_type')
                    ->label('Jenis Akun')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'asset' => 'Aset',
                        'liability' => 'Liabilitas',
                        'equity' => 'Ekuitas',
                        'revenue' => 'Pendapatan',
                        'expense' => 'Beban',
                        default => $state,
                    })
                    ->color(fn (string $state): string => match ($state) {
                        'asset' => 'success',
                        'liability' => 'warning',
                        'equity' => 'info',
                        'revenue' => 'primary',
                        'expense' => 'danger',
                        default => 'gray',
                    })
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('total_debit')
                    ->label('Total Debit')
                    ->alignEnd()
                    ->formatStateUsing(fn ($state): string => $this->formatCurrency($state))
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('total_credit')
                    ->label('Total Kredit')
                    ->alignEnd()
                    ->formatStateUsing(fn ($state): string => $this->formatCurrency($state))
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('balance')
                    ->label('Saldo')
                    ->alignEnd()
                    ->weight('semibold')
                    ->formatStateUsing(fn ($state): string => $this->formatCurrency($state)),
            ])
            ->defaultSort('branch_name')
            ->defaultPaginationPageOption(25)
            ->emptyStateHeading('Belum ada saldo akun per outlet')
            ->emptyStateDescription('Saldo akan muncul setelah outlet memiliki jurnal keuangan.');
    }

    private function formatCurrency(string|int|float|null $amount): string
    {
        return 'Rp '.number_format((float) ($amount ?? 0), 2, ',', '.');
    }
}
