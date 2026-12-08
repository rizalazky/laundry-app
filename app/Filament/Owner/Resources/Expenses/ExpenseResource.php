<?php

namespace App\Filament\Owner\Resources\Expenses;

use App\Actions\Accounting\ReviewExpense;
use App\Models\Expense;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use Illuminate\Database\Eloquent\Builder;

class ExpenseResource extends \App\Filament\App\Resources\Expenses\ExpenseResource
{
    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user !== null && $user->role === 'tenant_owner' && $user->is_active
            && $user->tenant_id !== null && $user->hasPermissionTo('finance.view');
    }

    public static function canCreate(): bool
    {
        return static::canAccess() && (Auth::user()?->hasPermissionTo('finance.manage') ?? false);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where('tenant_id', Auth::user()?->tenant_id)
            ->with(['approver']);
    }

    public static function table(Table $table): Table
    {
        return parent::table($table)->recordActions([
            Action::make('approve')
                ->label('Approve')
                ->color('success')
                ->icon('heroicon-o-check-circle')
                ->visible(fn (Expense $record): bool => $record->status === Expense::STATUS_PENDING
                    && Auth::user()?->hasPermissionTo('finance.manage') === true)
                ->requiresConfirmation()
                ->modalHeading('Setujui Pengeluaran')
                ->modalDescription('Pengeluaran akan dicatat ke jurnal dan saldo kas outlet akan berkurang.')
                ->action(fn (Expense $record) => app(ReviewExpense::class)->approve((int) $record->getKey()))
                ->successNotificationTitle('Pengeluaran berhasil disetujui dan dijurnal'),
            Action::make('reject')
                ->label('Tolak')
                ->color('danger')
                ->icon('heroicon-o-x-circle')
                ->visible(fn (Expense $record): bool => $record->status === Expense::STATUS_PENDING
                    && Auth::user()?->hasPermissionTo('finance.manage') === true)
                ->schema([
                    Textarea::make('rejection_note')
                        ->label('Alasan Penolakan')
                        ->rows(3)
                        ->required()
                        ->maxLength(2000),
                ])
                ->action(fn (Expense $record, array $data) => app(ReviewExpense::class)->reject(
                    (int) $record->getKey(),
                    (string) $data['rejection_note'],
                ))
                ->successNotificationTitle('Pengajuan pengeluaran ditolak'),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListExpenses::route('/'),
            'create' => Pages\CreateExpense::route('/create'),
        ];
    }
}
