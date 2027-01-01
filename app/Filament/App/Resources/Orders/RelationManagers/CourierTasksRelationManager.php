<?php

namespace App\Filament\App\Resources\Orders\RelationManagers;

use App\Enums\CodDepositStatus;
use App\Enums\CourierTaskStatus;
use App\Models\CourierTask;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class CourierTasksRelationManager extends RelationManager
{
    protected static string $relationship = 'courierTasks';

    protected static ?string $title = 'Tugas Pickup & Delivery';

    // Render with the order detail page instead of a second lazy Livewire
    // request: on staging that request could stall and leave the tab stuck
    // on the "Loading..." placeholder once a courier task existed.
    protected static ?bool $isLazyLoaded = false;

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['courier', 'codDepositedBy']))
            ->emptyStateHeading('Belum ada tugas kurir')
            ->emptyStateDescription('Gunakan menu Produksi & Kurir untuk menugaskan kurir antar atau jemput.')
            ->recordTitleAttribute('task_type')
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('task_type')
                    ->label('Jenis')
                    ->badge()
                    ->formatStateUsing(fn ($state): string => $state?->label() ?? '—'),

                TextColumn::make('courier.name')
                    ->label('Kurir'),

                TextColumn::make('address')
                    ->label('Alamat')
                    ->limit(50)
                    ->tooltip(fn ($record): string => $record->address),

                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(fn (CourierTaskStatus $state): string => $state->color())
                    ->formatStateUsing(fn (CourierTaskStatus $state): string => $state->label()),

                TextColumn::make('notes')
                    ->label('Catatan')
                    ->limit(50)
                    ->tooltip(fn ($record): ?string => $record->notes)
                    ->placeholder('—'),

                TextColumn::make('recipient_name')
                    ->label('Penerima/Pemberi')
                    ->placeholder('—'),

                TextColumn::make('proof_photo_path')
                    ->label('Foto Bukti')
                    ->state(fn ($record): ?string => $record->proof_photo_path !== null ? 'Lihat foto' : null)
                    ->url(fn ($record): ?string => $record->proof_photo_path !== null
                        ? route('courier-tasks.proof.show', $record)
                        : null)
                    ->openUrlInNewTab()
                    ->placeholder('—'),

                TextColumn::make('cod_amount')
                    ->label('COD Diterima')
                    ->money('IDR', locale: 'id', decimalPlaces: 2)
                    ->placeholder('—'),

                TextColumn::make('cod_difference')
                    ->label('Selisih COD')
                    ->state(fn (CourierTask $record): ?string => $record->codDifferenceLabel())
                    ->placeholder('—'),

                TextColumn::make('cod_deposit_status')
                    ->label('Status Setoran COD')
                    ->badge()
                    ->color(fn (?CodDepositStatus $state): string => $state?->color() ?? 'gray')
                    ->formatStateUsing(fn (?CodDepositStatus $state): string => $state?->label() ?? '—'),

                TextColumn::make('cod_deposited_amount')
                    ->label('Setoran COD')
                    ->money('IDR', locale: 'id', decimalPlaces: 2)
                    ->placeholder('—'),

                TextColumn::make('codDepositedBy.name')
                    ->label('Setoran Dikonfirmasi Oleh')
                    ->placeholder('—'),

                TextColumn::make('cod_deposited_at')
                    ->label('Waktu Konfirmasi Setoran')
                    ->dateTime('d M Y H:i')
                    ->placeholder('—'),

                TextColumn::make('scheduled_at')
                    ->label('Jadwal')
                    ->dateTime('d M Y H:i')
                    ->placeholder('—'),

                TextColumn::make('started_at')
                    ->label('Mulai')
                    ->dateTime('d M Y H:i')
                    ->placeholder('—'),

                TextColumn::make('completed_at')
                    ->label('Selesai')
                    ->dateTime('d M Y H:i')
                    ->placeholder('—'),
            ])
            ->stackedOnMobile();
    }
}
