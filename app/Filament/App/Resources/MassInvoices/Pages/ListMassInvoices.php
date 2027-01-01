<?php

namespace App\Filament\App\Resources\MassInvoices\Pages;

use App\Actions\MassInvoices\CreateManualMassInvoice;
use App\Filament\App\Resources\MassInvoices\MassInvoiceResource;
use App\Models\Customer;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Facades\Auth;

class ListMassInvoices extends ListRecords
{
    protected static string $resource = MassInvoiceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('createManualInvoice')
                ->label('Buat Faktur Manual')
                ->icon('heroicon-o-document-plus')
                ->modalHeading('Buat Faktur Manual dari Order Terpilih')
                ->modalDescription('Pilih pelanggan, lalu centang order belum lunas yang ingin digabung menjadi satu faktur. Order yang sudah masuk faktur lain tidak ditampilkan.')
                ->modalSubmitActionLabel('Buat Faktur')
                ->form([
                    Select::make('customer_id')
                        ->label('Pelanggan')
                        ->options(fn (): array => Customer::query()
                            ->where('tenant_id', Auth::user()?->tenant_id)
                            ->orderBy('name')
                            ->pluck('name', 'id')
                            ->all())
                        ->searchable()
                        ->required()
                        ->live(),
                    CheckboxList::make('order_ids')
                        ->label('Order Belum Lunas')
                        ->options(function (Get $get): array {
                            $customerId = $get('customer_id');
                            $user = Auth::user();

                            if (! $customerId || $user === null) {
                                return [];
                            }

                            return app(CreateManualMassInvoice::class)
                                ->eligibleOrders($user, (int) $customerId)
                                ->mapWithKeys(fn ($order): array => [
                                    $order->id => $order->invoice_no
                                        .' · '.($order->order_date?->format('d M Y') ?? '-')
                                        .' · Sisa Rp'.number_format((float) $order->balanceDue(), 0, ',', '.'),
                                ])
                                ->all();
                        })
                        ->required()
                        ->helperText('Total faktur adalah jumlah sisa tagihan order terpilih saat faktur dibuat.'),
                ])
                ->action(function (array $data): void {
                    if (Auth::user() === null) {
                        return;
                    }

                    try {
                        $invoice = app(CreateManualMassInvoice::class)->handle(
                            Auth::user(),
                            (int) $data['customer_id'],
                            $data['order_ids'] ?? [],
                        );

                        Notification::make()
                            ->title('Faktur '.$invoice->invoice_no.' berhasil dibuat.')
                            ->success()
                            ->send();
                    } catch (DomainException $exception) {
                        Notification::make()
                            ->title('Faktur manual gagal dibuat.')
                            ->body($exception->getMessage())
                            ->danger()
                            ->send();
                    }
                }),
        ];
    }
}
