<?php

namespace App\Filament\Owner\Resources\EmployeeLoans\Pages;

use App\Actions\EmployeeLoans\CreateEmployeeLoan;
use App\Actions\EmployeeLoans\RecordEmployeeLoanRepayment;
use App\Filament\Owner\Resources\EmployeeLoans\EmployeeLoanResource;
use App\Filament\App\Support\EmployeeLoanPostingAccountOptions;
use App\Models\EmployeeLoan;
use App\Models\User;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Hidden;
use Illuminate\Support\Str;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

class ListEmployeeLoans extends ListRecords
{
    protected static string $resource = EmployeeLoanResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('grantLoan')
                ->label('Buat Kasbon')
                ->icon('heroicon-o-plus')
                ->visible(fn (): bool => EmployeeLoanResource::canAccess() && Auth::user()?->hasPermissionTo('staff.manage'))
                ->schema([
                    Select::make('user_id')
                        ->label('Karyawan')
                        ->options(fn (): array => User::query()
                            ->where('tenant_id', Auth::user()?->tenant_id)
                            ->where('is_active', true)
                            ->whereIn('role', ['branch_manager', 'cashier', 'operator', 'courier'])
                            ->orderBy('name')->pluck('name', 'id')->all())
                        ->searchable()
                        ->required(),
                    Select::make('funding_coa_id')
                        ->label('Sumber Dana Kasbon')
                        ->options(fn (): array => EmployeeLoanPostingAccountOptions::forActor(Auth::user()))
                        ->searchable()->required()
                        ->helperText('Pilih kas cabang atau rekening bank yang benar-benar digunakan.'),
                    Hidden::make('idempotency_key')->default(fn (): string => (string) Str::uuid())->required(),
                    TextInput::make('amount')->label('Nominal Kasbon')->numeric()->minValue(0.01)
                        ->maxValue(9999999999999.99)->prefix('Rp')->required(),
                    Textarea::make('notes')->label('Catatan')->rows(2),
                ])
                ->action(function (array $data): void {
                    try {
                        app(CreateEmployeeLoan::class)->handle(Auth::user(), (int) $data['user_id'], $data['amount'], $data['notes'] ?? null, (int) $data['funding_coa_id'], (string) $data['idempotency_key']);
                        Notification::make()->title('Kasbon karyawan berhasil dibuat.')->success()->send();
                    } catch (DomainException $exception) {
                        Notification::make()->title('Kasbon gagal dibuat.')->body($exception->getMessage())->danger()->send();
                    }
                }),
        ];
    }
}
