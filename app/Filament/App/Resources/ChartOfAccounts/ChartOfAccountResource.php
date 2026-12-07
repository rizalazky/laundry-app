<?php

namespace App\\Filament\\App\\Resources\\ChartOfAccounts;

use App\\Filament\\App\\Resources\\ChartOfAccounts\\Pages\\CreateChartOfAccount;
use App\\Filament\\App\\Resources\\ChartOfAccounts\\Pages\\ListChartOfAccounts;
use App\\Models\\ChartOfAccount;
use BackedEnum;
use Closure;
use Filament\\Actions\\EditAction;
use Filament\\Forms\\Components\\Select;
use Filament\\Forms\\Components\\TextInput;
use Filament\\Forms\\Components\\Toggle;
use Filament\\Resources\\Resource;
use Filament\\Schemas\\Components\\Section;
use Filament\\Schemas\\Components\\Utilities\\Get;
use Filament\\Schemas\\Schema;
use Filament\\Tables\\Columns\\TextColumn;
use Filament\\Tables\\Filters\\SelectFilter;
use Filament\\Tables\\Grouping\\Group;
use Filament\\Tables\\Table;
use Illuminate\\Database\\Eloquent\\Builder;
use Illuminate\\Database\\Eloquent\\Model;
use Illuminate\\Support\\Facades\\Auth;
use Illuminate\\Validation\\Rules\\Unique;
use Illuminate\\Validation\\Rule;
use UnitEnum;

class ChartOfAccountResource extends Resource
{
    protected static ?string $model = ChartOfAccount::class;
    protected static bool $isScopedToTenant = false;
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-rectangle-stack';
    protected static string|UnitEnum|null $navigationGroup = 'Keuangan & Laporan';
    protected static ?int $navigationSort = 10;
    protected static ?string $navigationLabel = 'Data Akun (COA)';
    protected static ?string $modelLabel = 'Akun';
    protected static ?string $pluralModelLabel = 'Daftar Akun';

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user !== null
            && $user->is_active
            && $user->tenant_id !== null
            && $user->hasPermissionTo('finance.view');
    }

    public static function canCreate(): bool
    {
        return static::canAccess()
            && (Auth::user()?->hasPermissionTo('finance.manage') ?? false);
    }

    public static function canEdit(Model $record): bool
    {
        return static::canCreate()
            && (int) $record->tenant_id === (int) Auth::user()?->tenant_id
            && ! $record->is_system;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where('tenant_id', Auth::user()?->tenant_id)
            ->with(['parent.parent'])
            ->withCount(['journalEntries', 'bankAccounts', 'children'])
            ->orderByRaw('COALESCE(parent_id, id)')
            ->orderByDesc('is_group')
            ->orderBy('code');
    }

    public static function form(Schema $schema): Schema
    {
        $tenantId = Auth::user()?->tenant_id;

        $hasJournalHistory = fn (?ChartOfAccount $record): bool => $record !== null
            && $record->journalEntries()->exists();

        $hasChildren = fn (?ChartOfAccount $record): bool => $record !== null
            && $record->children()->exists();

        $isStructurallyLocked = fn (?ChartOfAccount $record): bool => ($record?->is_system ?? false)
            || $hasJournalHistory($record)
            || $hasChildren($record);

        return $schema->components([
            Section::make('Informasi Akun')
                ->columns(2)
                ->schema([
                    Toggle::make('is_group')
                        ->label('Kategori / Group')
                        ->default(false)
                        ->live()
                        ->disabled(fn (?ChartOfAccount $record): bool => $isStructurallyLocked($record))
                        ->helperText('Aktifkan untuk membuat kategori. Akun kategori tidak dapat menerima jurnal.'),

                    Select::make('parent_id')
                        ->label('Kategori Induk')
                        ->options(fn (Get $get, ?ChartOfAccount $record): array => static::parentOptions(
                            tenantId: $tenantId,
                            accountType: $get('account_type'),
                            record: $record,
                            selectedParentId: $get('parent_id'),
                        ))
                        ->searchable()
                        ->native(false)
                        ->live()
                        ->required(fn (Get $get): bool => ! (bool) $get('is_group'))
                        ->rules(fn (Get $get, ?ChartOfAccount $record): array => blank($get('parent_id')) && (bool) $get('is_group')
                            ? []
                            : [
                                Rule::exists('chart_of_accounts', 'id')
                                    ->where('tenant_id', $tenantId)
                                    ->whereNull('branch_id')
                                    ->where('is_group', true)
                                    ->where('is_active', true)
                                    ->where('account_type', $get('account_type')),
                                function (string $attribute, mixed $value, Closure $fail) use ($tenantId, $record): void {
                                    if (blank($value)) {
                                        return;
                                    }

                                    if ($record !== null && in_array((int) $value, static::descendantIds($record), true)) {
                                        $fail('Kategori induk tidak boleh merupakan turunan dari akun ini.');
                                    }

                                    if ($record !== null && (int) $value === (int) $record->getKey()) {
                                        $fail('Akun tidak dapat menjadi kategori induk bagi dirinya sendiri.');
                                    }

                                    if ($tenantId === null) {
                                        $fail('Tenant akun tidak valid.');
                                    }
                                },
                            ])
                        ->helperText('Akun detail wajib berada di bawah kategori dengan tipe akun yang sama.'),

                    TextInput::make('code')
                        ->label('Kode Akun')
                        ->required()
                        ->maxLength(30)
                        ->unique(
                            ignoreRecord: true,
                            modifyRuleUsing: fn (Unique $rule): Unique => $rule->where('tenant_id', $tenantId),
                        )
                        ->disabled(fn (?ChartOfAccount $record): bool => ($record?->is_system ?? false)
                            || $hasJournalHistory($record)),

                    TextInput::make('name')
                        ->label('Nama Akun')
                        ->required()
                        ->maxLength(255)
                        ->disabled(fn (?ChartOfAccount $record): bool => $record?->is_system ?? false),

                    Select::make('account_type')
                        ->label('Tipe Akun')
                        ->options([
                            'asset' => 'Aset',
                            'liability' => 'Liabilitas',
                            'equity' => 'Ekuitas',
                            'revenue' => 'Pendapatan',
                            'expense' => 'Beban',
                        ])
                        ->required()
                        ->native(false)
                        ->live()
                        ->disabled(fn (?ChartOfAccount $record): bool => $isStructurallyLocked($record)),

                    Toggle::make('is_active')
                        ->label('Akun Aktif')
                        ->default(true)
                        ->disabled(fn (?ChartOfAccount $record): bool => ($record?->is_system ?? false)
                            || $hasJournalHistory($record)
                            || $hasChildren($record)),
                ]),
        ]);
    }

    /**
     * @return array<int, string>
     */
    protected static function parentOptions(
        ?int $tenantId,
        ?string $accountType,
        ?ChartOfAccount $record,
        mixed $selectedParentId,
    ): array {
        if ($tenantId === null || blank($accountType)) {
            return [];
        }

        $excludedIds = $record === null ? [] : [
            (int) $record->getKey(),
            ...static::descendantIds($record),
        ];

        return ChartOfAccount::query()
            ->where('tenant_id', $tenantId)
            ->whereNull('branch_id')
            ->where('is_group', true)
            ->where('account_type', $accountType)
            ->where(function (Builder $query) use ($selectedParentId): void {
                $query->where('is_active', true);

                if (filled($selectedParentId)) {
                    $query->orWhereKey($selectedParentId);
                }
            })
            ->when($excludedIds !== [], fn (Builder $query) => $query->whereNotIn('id', $excludedIds))
            ->orderBy('code')
            ->get(['id', 'code', 'name'])
            ->mapWithKeys(fn (ChartOfAccount $account): array => [
                $account->getKey() => $account->code.' — '.$account->name,
            ])
            ->all();
    }

    /**
     * @return list<int>
     */
    protected static function descendantIds(ChartOfAccount $record): array
    {
        $tenantId = (int) $record->tenant_id;
        $frontier = [(int) $record->getKey()];
        $descendants = [];

        while ($frontier !== []) {
            $children = ChartOfAccount::withoutGlobalScope('tenant')
                ->where('tenant_id', $tenantId)
                ->whereIn('parent_id', $frontier)
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->all();

            $descendants = [...$descendants, ...$children];
            $frontier = $children;
        }

        return $descendants;
    }

    public static function table(Table $table): Table
    {
        $accountTypes = [
            'asset' => 'Aset',
            'liability' => 'Liabilitas',
            'equity' => 'Ekuitas',
            'revenue' => 'Pendapatan',
            'expense' => 'Beban',
        ];

        return $table
            ->columns([
                TextColumn::make('code')
                    ->label('Kode')
                    ->searchable()
                    ->sortable()
                    ->weight('medium')
                    ->copyable(),

                TextColumn::make('name')
                    ->label('Nama Akun')
                    ->searchable()
                    ->sortable()
                    ->description(fn (ChartOfAccount $record): ?string => $record->is_group
                        ? 'Kategori akun'
                        : 'Akun posting'),

                TextColumn::make('account_type')
                    ->label('Tipe')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => $accountTypes[$state] ?? $state)
                    ->color(fn (string $state): string => match ($state) {
                        'asset' => 'info',
                        'liability' => 'warning',
                        'equity' => 'success',
                        'revenue' => 'primary',
                        'expense' => 'danger',
                        default => 'gray',
                    }),

                TextColumn::make('is_group')
                    ->label('Klasifikasi')
                    ->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Kategori' : 'Akun Detail')
                    ->color(fn (bool $state): string => $state ? 'info' : 'gray'),

                TextColumn::make('journal_entries_count')
                    ->label('Baris Jurnal')
                    ->numeric()
                    ->alignEnd()
                    ->toggleable(),

                TextColumn::make('bank_accounts_count')
                    ->label('Rekening Bank')
                    ->numeric()
                    ->alignEnd()
                    ->toggleable(),

                TextColumn::make('is_active')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Aktif' : 'Nonaktif')
                    ->color(fn (bool $state): string => $state ? 'success' : 'gray'),
            ])
            ->groups([
                Group::make('parent.name')
                    ->label('Kategori Induk')
                    ->getTitleFromRecordUsing(fn (ChartOfAccount $record): string => $record->parent === null
                        ? 'Kategori Utama'
                        : $record->parent->code.' — '.$record->parent->name)
                    ->getDescriptionFromRecordUsing(fn (ChartOfAccount $record): string => $record->parent === null
                        ? 'Kelompok akun tingkat teratas'
                        : 'Tipe akun: '.($accountTypes[$record->parent->account_type] ?? $record->parent->account_type))
                    ->getKeyFromRecordUsing(fn (ChartOfAccount $record): string => (string) ($record->parent_id ?? 'root'))
                    ->scopeQueryByKeyUsing(fn (Builder $query, string $key): Builder => $key === 'root'
                        ? $query->whereNull('parent_id')
                        : $query->where('parent_id', $key))
                    ->groupQueryUsing(fn (Builder $query): Builder => $query->groupBy('parent_id'))
                    ->collapsible(),
                Group::make('account_type')
                    ->label('Tipe Akun')
                    ->getTitleFromRecordUsing(fn (ChartOfAccount $record): string => $accountTypes[$record->account_type] ?? $record->account_type)
                    ->collapsible(),
                Group::make('is_group')
                    ->label('Klasifikasi')
                    ->getTitleFromRecordUsing(fn (ChartOfAccount $record): string => $record->is_group ? 'Kategori' : 'Akun Detail')
                    ->collapsible(),
            ])
            ->defaultGroup('parent.name')
            ->collapsedGroupsByDefault()
            ->groupingSettingsInDropdownOnDesktop()
            ->filters([
                SelectFilter::make('account_type')
                    ->label('Tipe Akun')
                    ->options($accountTypes),
                SelectFilter::make('is_group')
                    ->label('Klasifikasi')
                    ->options([
                        '1' => 'Kategori',
                        '0' => 'Akun Detail',
                    ]),
            ])
            ->recordActions([
                EditAction::make()
                    ->visible(fn (ChartOfAccount $record): bool => static::canEdit($record)),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListChartOfAccounts::route('/'),
            'create' => CreateChartOfAccount::route('/create'),
        ];
    }
}
