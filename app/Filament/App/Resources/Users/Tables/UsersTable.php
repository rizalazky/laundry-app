<?php

namespace App\Filament\App\Resources\Users\Tables;

use App\Models\User;
use App\Services\ActivityLogger;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class UsersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label('Nama')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('email')
                    ->label('Email Login')
                    ->searchable(),

                TextColumn::make('phone_whatsapp')
                    ->label('WhatsApp')
                    ->searchable()
                    ->placeholder('—'),

                TextColumn::make('role')
                    ->label('Role')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'branch_manager' => 'Branch Manager',
                        'cashier' => 'Kasir',
                        'operator' => 'Operator Produksi',
                        'courier' => 'Kurir',
                        default => $state,
                    })
                    ->color(fn (string $state): string => match ($state) {
                        'tenant_owner' => 'primary',
                        'branch_manager' => 'warning',
                        'cashier' => 'success',
                        'operator' => 'info',
                        'courier' => 'warning',
                        default => 'gray',
                    }),

                TextColumn::make('branches.name')
                    ->label('Cabang Tugas')
                    ->badge()
                    ->placeholder('Semua Cabang (Owner)'),

                IconColumn::make('is_active')
                    ->label('Aktif')
                    ->boolean(),
            ])
            ->filters([
                SelectFilter::make('role')
                    ->label('Jabatan')
                    ->options(fn (): array => Auth::user()?->role === 'tenant_owner'
                        ? [
                            'branch_manager' => 'Branch Manager',
                            'cashier' => 'Kasir',
                            'operator' => 'Operator Produksi',
                            'courier' => 'Kurir',
                        ]
                        : [
                            'cashier' => 'Kasir',
                            'operator' => 'Operator Produksi',
                            'courier' => 'Kurir',
                        ]),

                TernaryFilter::make('is_active')
                    ->label('Status Akun')
                    ->placeholder('Semua status')
                    ->trueLabel('Aktif')
                    ->falseLabel('Nonaktif'),
            ])
            ->recordActions([
                EditAction::make(),
                Action::make('changePassword')
                    ->label('Ubah Kata Sandi')
                    ->icon('heroicon-o-key')
                    ->color('warning')
                    ->visible(fn (User $record): bool => Auth::user()?->can('update', $record) ?? false)
                    ->modalHeading(fn (User $record): string => "Ubah kata sandi {$record->name}")
                    ->modalDescription('Karyawan akan masuk dengan kata sandi baru ini. Sampaikan kata sandi baru langsung kepada karyawan yang bersangkutan.')
                    ->modalSubmitActionLabel('Simpan kata sandi baru')
                    ->schema([
                        TextInput::make('password')
                            ->label('Kata sandi baru')
                            ->password()
                            ->revealable()
                            ->required()
                            ->minLength(8)
                            ->confirmed(),
                        TextInput::make('password_confirmation')
                            ->label('Konfirmasi kata sandi baru')
                            ->password()
                            ->revealable()
                            ->required(),
                    ])
                    ->action(function (User $record, array $data): void {
                        $actor = Auth::user();

                        abort_unless($actor instanceof User && $actor->can('update', $record), 403);

                        $record->forceFill([
                            'password' => Hash::make($data['password']),
                            'remember_token' => Str::random(60),
                        ])->save();

                        // End the employee's existing sessions so the old
                        // password cannot keep a signed-in device alive.
                        DB::table('sessions')->where('user_id', $record->getKey())->delete();

                        app(ActivityLogger::class)->record($actor, 'staff.password_changed', $record);

                        Notification::make()
                            ->title('Kata sandi karyawan berhasil diubah')
                            ->success()
                            ->send();
                    }),
            ]);
    }
}
