<?php

namespace App\Filament\App\Resources\Orders\Pages;

use App\Actions\CourierTasks\CreateCourierTask;
use App\Actions\Orders\ChangeOrderItemsStatus;
use App\Actions\Orders\ChangeOrderStatus;
use App\Actions\Orders\CompleteOrderHandover;
use App\Actions\Orders\CompleteOrderPackageHandover;
use App\Actions\Orders\ManageOrderAdjustment;
use App\Actions\Orders\ManageOrderCancellationRequest;
use App\Actions\Orders\ManageOrderPackages;
use App\Actions\Orders\RecordPayment;
use App\Actions\Orders\SubmitTransferPayment;
use App\Actions\Orders\UpdateOrderItems;
use App\Enums\CourierTaskType;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Filament\App\Resources\Orders\OrderResource;
use App\Filament\Forms\Components\IdrInput;
use App\Models\BankAccount;
use App\Models\ChartOfAccount;
use App\Models\EdcMachine;
use App\Models\Order;
use App\Models\OrderAdjustment;
use App\Models\OrderCancellationRequest;
use App\Models\OrderGatewayPaymentAttempt;
use App\Models\OrderItemProgress;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\TenantPaymentMethod;
use App\Models\TransferPaymentSubmission;
use App\Models\User;
use App\Services\PaymentGateways\TenantOrderMidtransPaymentService;
use App\Support\MoneyFormatter;
use App\Support\OrderWhatsAppLink;
use Brick\Math\BigDecimal;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

class ViewOrder extends ViewRecord
{
    protected static string $resource = OrderResource::class;

    protected function getHeaderActions(): array
    {
        return [
            // Keep the most common cashier actions directly accessible.
            $this->printReceiptAction(),
            $this->whatsappReadyForPickupAction(),
            $this->recordPaymentAction(),
            $this->editOrderItemsAction(),
            $this->reconcileGatewayPaymentAction(),
            $this->showQrisPaymentAction(),
            $this->completeHandoverAction(),
            $this->changeStatusAction(),

            ActionGroup::make([
                $this->manageProductionPackagesAction(),
                $this->printProductionLabelAction(),
                $this->assignCourierTaskAction(),
            ])
                ->label('Produksi & Kurir')
                ->icon('heroicon-o-ellipsis-horizontal')
                ->button(),

            ActionGroup::make([
                $this->revokeTrackingAction(),
                $this->requestCancellationAction(),
                $this->approveCancellationAction(),
                $this->rejectCancellationAction(),
                $this->cancelOrderAction(),
                $this->requestAdjustmentAction(),
                $this->approveAdjustmentAction(),
                $this->rejectAdjustmentAction(),
                $this->payAdjustmentAction(),
                $this->adjustmentHistoryAction(),
            ])
                ->label('Administrasi')
                ->icon('heroicon-o-ellipsis-horizontal')
                ->button(),
        ];
    }

    private function editOrderItemsAction(): Action
    {
        $canEdit = fn (Order $record): bool => in_array(Auth::user()?->role, ['tenant_owner', 'branch_manager', 'cashier'], true)
            && Auth::user()?->hasPermissionTo('orders.update') === true
            && $record->status === OrderStatus::Received
            && ! OrderItemProgress::query()
                ->withoutGlobalScopes()
                ->where('order_id', $record->getKey())
                ->where('status', '!=', OrderStatus::Received->value)
                ->exists();

        return Action::make('editOrderItems')
            ->label('Ubah Layanan')
            ->icon('heroicon-o-pencil-square')
            ->color('warning')
            ->authorize('editItems')
            ->visible($canEdit)
            ->modalHeading('Ubah Layanan Order')
            ->modalDescription('Hanya sebelum produksi dimulai. Total dan sisa tagihan dihitung ulang; selisih pembayaran yang sudah masuk akan terlihat sebagai sisa atau kelebihan bayar.')
            ->fillForm(fn (Order $record): array => [
                'items' => $record->items()->orderBy('id')->get()
                    ->map(fn ($item): array => [
                        'item_id' => $item->getKey(),
                        'service_id' => $item->service_id,
                        'quantity' => (string) $item->quantity,
                    ])->all(),
            ])
            ->schema(fn (Order $record): array => [
                Repeater::make('items')
                    ->label('Layanan')
                    ->addable(false)
                    ->deletable(false)
                    ->reorderable(false)
                    ->schema([
                        Hidden::make('item_id'),
                        Select::make('service_id')
                            ->label('Layanan')
                            ->options(fn (): array => Service::query()
                                ->where('tenant_id', $record->tenant_id)
                                ->where('is_active', true)
                                ->orderBy('name')
                                ->pluck('name', 'id')
                                ->all())
                            ->searchable()
                            ->native(false)
                            ->required(),
                        TextInput::make('quantity')
                            ->label('Berat / Jumlah')
                            ->numeric()
                            ->minValue(0.01)
                            ->step(0.01)
                            ->required(),
                    ])
                    ->columns(2),
            ])
            ->action(function (array $data, Order $record): void {
                try {
                    $edited = app(UpdateOrderItems::class)->handle(
                        order: $record,
                        user: Auth::user(),
                        items: $data['items'] ?? [],
                    );
                } catch (DomainException $exception) {
                    Notification::make()->danger()->title('Gagal')->body($exception->getMessage())->send();

                    return;
                }

                $this->record->refresh();

                $balance = BigDecimal::of($edited->balanceDue());
                $body = 'Total baru Rp '.MoneyFormatter::format($edited->total).'. '
                    .($balance->isGreaterThan(0)
                        ? 'Sisa tagihan Rp '.MoneyFormatter::format((string) $balance).'.'
                        : ($balance->isLessThan(0)
                            ? 'Kelebihan bayar Rp '.MoneyFormatter::format((string) $balance->abs()).' — kembalikan ke pelanggan atau catat refund.'
                            : 'Order lunas.'));

                Notification::make()->success()->title('Layanan order diperbarui')->body($body)->send();
            });
    }

    private function printReceiptAction(): Action
    {
        return Action::make('printReceipt')
            ->label('Cetak Nota')
            ->icon('heroicon-o-printer')
            ->color('gray')
            ->authorize('view')
            ->url(fn (Order $record): string => route('orders.receipt', $record))
            ->openUrlInNewTab();
    }

    private function whatsappReadyForPickupAction(): Action
    {
        return Action::make('whatsappReadyForPickup')
            ->label('Kirim via WhatsApp')
            ->icon('heroicon-o-chat-bubble-left-right')
            ->color('success')
            ->authorize('view')
            ->visible(fn (Order $record): bool => in_array(Auth::user()?->role, ['tenant_owner', 'branch_manager', 'cashier'], true)
                && OrderWhatsAppLink::readyForPickupUrl($record) !== null)
            ->url(fn (Order $record): ?string => OrderWhatsAppLink::readyForPickupUrl($record))
            ->openUrlInNewTab();
    }

    private function manageProductionPackagesAction(): Action
    {
        return Action::make('manageProductionPackages')
            ->label('Atur Paket Produksi')
            ->icon('heroicon-o-archive-box')
            ->color('info')
            ->authorize('view')
            ->visible(fn (Order $record): bool => $record->items()->exists()
                && ! in_array($record->status, [OrderStatus::Cancelled, OrderStatus::Completed], true))
            ->modalHeading('Atur Paket Produksi')
            ->modalDescription('Kelompokkan item utuh ke dalam paket. Satu item hanya boleh berada di satu paket.')
            ->fillForm(function (Order $record): array {
                $packages = $record->packages()->with('items')->orderBy('id')->get();

                if ($packages->isEmpty()) {
                    return ['packages' => [[
                        'name' => 'Paket 1',
                        'item_ids' => $record->items()->orderBy('id')->pluck('id')->all(),
                    ]]];
                }

                return ['packages' => $packages->map(fn ($package): array => [
                    'id' => $package->getKey(),
                    'name' => $package->name,
                    'item_ids' => $package->items->pluck('id')->all(),
                ])->all()];
            })
            ->schema(fn (Order $record): array => [
                Repeater::make('packages')
                    ->label('Daftar Paket')
                    ->schema([
                        Hidden::make('id'),
                        TextInput::make('name')
                            ->label('Nama Paket')
                            ->required()
                            ->maxLength(100),
                        Select::make('item_ids')
                            ->label('Item dalam paket')
                            ->options($record->items()->orderBy('id')->get()->mapWithKeys(fn ($item): array => [
                                $item->getKey() => $item->service_name.' — '.rtrim(rtrim((string) $item->quantity, '0'), '.').' '.$item->unit->value,
                            ])->all())
                            ->multiple()
                            ->searchable()
                            ->required()
                            ->rules(['array', 'min:1']),
                    ])
                    ->minItems(1)
                    ->addActionLabel('Tambah paket')
                    ->reorderable(),
            ])
            ->action(function (array $data, Order $record): void {
                try {
                    app(ManageOrderPackages::class)->handle(
                        order: $record,
                        packages: $data['packages'] ?? [],
                        user: Auth::user(),
                    );

                    Notification::make()
                        ->title('Paket produksi berhasil disimpan')
                        ->success()
                        ->send();

                    $this->record->refresh();
                } catch (DomainException $exception) {
                    Notification::make()
                        ->title('Paket produksi tidak dapat disimpan')
                        ->body($exception->getMessage())
                        ->danger()
                        ->send();
                }
            });
    }

    private function printProductionLabelAction(): Action
    {
        return Action::make('printProductionLabel')
            ->label('Cetak Label Produksi')
            ->icon('heroicon-o-tag')
            ->color('gray')
            ->authorize('view')
            ->visible(fn (Order $record): bool => $record->packages()->exists())
            ->modalHeading('Cetak Label Produksi')
            ->schema(fn (Order $record): array => [
                Select::make('package_id')
                    ->label('Paket')
                    ->options($record->packages()->orderBy('id')->get()
                        ->mapWithKeys(fn ($package): array => [
                            $package->getKey() => $package->code.' — '.$package->name,
                        ])->all())
                    ->required()
                    ->native(false),
            ])
            ->action(function (array $data, Order $record): void {
                $package = $record->packages()->findOrFail((int) $data['package_id']);

                $this->redirect(route('orders.packages.label', [
                    'order' => $record,
                    'package' => $package,
                ]));
            });
    }

    private function revokeTrackingAction(): Action
    {
        return Action::make('revokeTracking')
            ->label('Nonaktifkan Link Tracking')
            ->icon('heroicon-o-link-slash')
            ->color('danger')
            ->authorize('view')
            ->visible(fn (Order $record): bool => in_array(Auth::user()?->role, ['tenant_owner', 'branch_manager'], true)
                && $record->tracking_revoked_at === null)
            ->requiresConfirmation()
            ->modalHeading('Nonaktifkan link tracking?')
            ->modalDescription('QR pada nota tidak akan dapat digunakan lagi untuk melihat status pesanan.')
            ->action(function (Order $record): void {
                $record->revokeTracking();

                Notification::make()
                    ->title('Link tracking dinonaktifkan.')
                    ->success()
                    ->send();

                $this->record->refresh();
            });
    }

    protected function assignCourierTaskAction(): Action
    {
        return Action::make('assignCourierTask')
            ->label('Tugaskan Kurir')
            ->icon('heroicon-o-truck')
            ->color('info')
            ->authorize('view')
            ->visible(fn (Order $record): bool => in_array($record->status, [OrderStatus::Received, OrderStatus::Ready], true)
                && Auth::user()?->hasPermissionTo('courier_tasks.manage') === true)
            ->modalHeading('Buat Tugas Pickup / Delivery')
            ->schema(fn (Order $record): array => [
                Select::make('task_type')
                    ->label('Jenis Tugas')
                    ->options($record->status === OrderStatus::Ready
                        ? [CourierTaskType::Delivery->value => CourierTaskType::Delivery->label()]
                        : [CourierTaskType::Pickup->value => CourierTaskType::Pickup->label()])
                    ->default($record->status === OrderStatus::Ready ? CourierTaskType::Delivery->value : CourierTaskType::Pickup->value)
                    ->required()
                    ->native(false),
                Select::make('courier_id')
                    ->label('Kurir')
                    ->options(fn (Order $record): array => User::query()
                        ->where('tenant_id', $record->tenant_id)
                        ->where('role', 'courier')
                        ->where('is_active', true)
                        ->whereHas('branches', fn ($query) => $query
                            ->whereKey($record->branch_id)
                            ->where('branches.tenant_id', $record->tenant_id)
                            ->where('branches.is_active', true))
                        ->orderBy('name')
                        ->pluck('name', 'id')
                        ->all())
                    ->searchable()
                    ->required()
                    ->native(false),
                Textarea::make('address')
                    ->label('Alamat Pickup / Delivery')
                    ->default(fn (Order $record): ?string => $record->customer?->address)
                    ->rows(3)
                    ->required()
                    ->maxLength(2000),
                DateTimePicker::make('scheduled_at')
                    ->label('Jadwal Antar / Jemput')
                    ->seconds(false)
                    ->native(false)
                    ->minDate(fn (): Carbon => now()->startOfMinute())
                    ->validationMessages(['after_or_equal' => 'Jadwal antar/jemput tidak boleh berada di masa lalu.']),
                Textarea::make('notes')
                    ->label('Catatan untuk Kurir')
                    ->rows(2)
                    ->maxLength(1000),
            ])
            ->action(function (array $data, Order $record): void {
                try {
                    app(CreateCourierTask::class)->handle(
                        order: $record,
                        type: CourierTaskType::from($data['task_type']),
                        address: $data['address'],
                        courierId: (int) $data['courier_id'],
                        user: Auth::user(),
                        scheduledAt: filled($data['scheduled_at'] ?? null)
                            ? Carbon::parse($data['scheduled_at'])
                            : null,
                        notes: $data['notes'] ?? null,
                    );

                    Notification::make()->title('Tugas kurir berhasil dibuat.')->success()->send();
                    $this->record->refresh();
                } catch (DomainException $exception) {
                    Notification::make()->title('Gagal membuat tugas kurir.')->body($exception->getMessage())->danger()->send();
                }
            });
    }

    private function reconcileGatewayPaymentAction(): Action
    {
        return Action::make('reconcileGatewayPayment')
            ->label('Periksa Status QRIS')
            ->icon('heroicon-o-arrow-path')
            ->color('warning')
            ->authorize('recordPayment')
            ->visible(fn (Order $record): bool => OrderGatewayPaymentAttempt::query()
                ->where('tenant_id', $record->tenant_id)
                ->where('branch_id', $record->branch_id)
                ->where('order_id', $record->getKey())
                ->whereIn('status', [
                    OrderGatewayPaymentAttempt::STATUS_CREATING,
                    OrderGatewayPaymentAttempt::STATUS_PENDING,
                ])
                ->exists())
            ->requiresConfirmation()
            ->modalHeading('Periksa Status Pembayaran')
            ->modalDescription('Sistem akan memeriksa status transaksi langsung ke Midtrans. Jangan membuat pembayaran baru sebelum status transaksi ini dipastikan.')
            ->action(function (Order $record): void {
                $attempt = OrderGatewayPaymentAttempt::query()
                    ->where('tenant_id', $record->tenant_id)
                    ->where('branch_id', $record->branch_id)
                    ->where('order_id', $record->getKey())
                    ->whereIn('status', [
                        OrderGatewayPaymentAttempt::STATUS_CREATING,
                        OrderGatewayPaymentAttempt::STATUS_PENDING,
                    ])
                    ->latest('id')
                    ->firstOrFail();

                try {
                    app(TenantOrderMidtransPaymentService::class)->refreshStatus(
                        $attempt,
                        Auth::user(),
                    );

                    $attempt->refresh();

                    if ($attempt->status === OrderGatewayPaymentAttempt::STATUS_PENDING) {
                        Notification::make()
                            ->title('Pembayaran QRIS masih menunggu')
                            ->body('Midtrans belum mengonfirmasi pembayaran. Jika pelanggan sudah membayar, periksa kembali statusnya beberapa saat lagi.')
                            ->warning()
                            ->send();

                        // The current confirmation modal must finish before the cashier
                        // opens the sibling header action to display the QR code.
                        return;
                    }

                    if ($attempt->status === OrderGatewayPaymentAttempt::STATUS_SETTLED) {
                        Notification::make()
                            ->title('Pembayaran sudah diterima')
                            ->success()
                            ->send();

                        return;
                    }

                    if ($attempt->status === OrderGatewayPaymentAttempt::STATUS_CREATING) {
                        Notification::make()
                            ->title('Status transaksi belum tersedia')
                            ->body('Midtrans belum dapat memastikan transaksi ini. Coba periksa kembali beberapa saat lagi. Pembayaran baru tetap dikunci untuk mencegah transaksi ganda.')
                            ->warning()
                            ->send();

                        return;
                    }

                    Notification::make()
                        ->title('Status transaksi diperbarui')
                        ->body('Status Midtrans: '.$attempt->status)
                        ->warning()
                        ->send();
                } catch (\Throwable $exception) {
                    Notification::make()
                        ->title('Status pembayaran belum dapat diperiksa')
                        ->body($exception->getMessage())
                        ->danger()
                        ->send();
                }
            });
    }

    private function showQrisPaymentAction(): Action
    {
        return Action::make('showQrisPayment')
            ->label('Tampilkan QRIS')
            ->icon('heroicon-o-qr-code')
            ->color('info')
            ->authorize('recordPayment')
            ->visible(fn (Order $record): bool => OrderGatewayPaymentAttempt::query()
                ->where('tenant_id', $record->tenant_id)
                ->where('branch_id', $record->branch_id)
                ->where('order_id', $record->getKey())
                ->where('status', OrderGatewayPaymentAttempt::STATUS_PENDING)
                ->exists())
            ->modalHeading('Scan QRIS untuk Pembayaran')
            ->modalDescription('Minta pelanggan memindai kode QR di bawah ini. Pembayaran akan dikonfirmasi otomatis melalui webhook Midtrans.')
            ->modalContent(function (array $arguments, Order $record): View {
                $attemptId = (int) ($arguments['attempt_id'] ?? OrderGatewayPaymentAttempt::query()
                    ->where('tenant_id', $record->tenant_id)
                    ->where('branch_id', $record->branch_id)
                    ->where('order_id', $record->getKey())
                    ->where('status', OrderGatewayPaymentAttempt::STATUS_PENDING)
                    ->latest('id')
                    ->value('id'));

                $attempt = OrderGatewayPaymentAttempt::query()
                    ->where('tenant_id', $record->tenant_id)
                    ->where('branch_id', $record->branch_id)
                    ->where('order_id', $record->getKey())
                    ->whereKey($attemptId)
                    ->where('status', OrderGatewayPaymentAttempt::STATUS_PENDING)
                    ->firstOrFail();

                return view('filament.app.resources.orders.qris-payment', [
                    'attempt' => $attempt,
                ]);
            })
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Tutup')
            ->modalWidth('md');
    }

    private function unreservedPaymentBalance(Order $record): BigDecimal
    {
        $pendingTransferAmount = TransferPaymentSubmission::query()
            ->where('tenant_id', $record->tenant_id)
            ->where('order_id', $record->getKey())
            ->where('status', TransferPaymentSubmission::STATUS_PENDING)
            ->sum('amount');

        return BigDecimal::of($record->balanceDue())
            ->minus((string) $pendingTransferAmount)
            ->toScale(2);
    }

    private function recordPaymentAction(): Action
    {
        return Action::make('recordPayment')
            ->label('Catat Pembayaran')
            ->icon('heroicon-o-banknotes')
            ->color('success')
            ->authorize('recordPayment')
            ->visible(fn (Order $record): bool => ! $record->status->isFinal()
                && BigDecimal::of($record->balanceDue())->isGreaterThan(0))
            ->modalHeading('Catat Pembayaran')
            ->modalDescription('Pilih metode pembayaran yang tersedia. Pembayaran online akan dibuat melalui gateway dan dikonfirmasi otomatis.')
            ->fillForm(fn (Order $record): array => [
                'amount' => MoneyFormatter::format($this->unreservedPaymentBalance($record)),
                'method' => TenantPaymentMethod::query()
                    ->where('tenant_id', $record->tenant_id)
                    ->where('code', 'cash')
                    ->where('is_active', true)
                    ->value('id'),
                'idempotency_key' => (string) Str::uuid(),
            ])
            ->schema(fn (Order $record): array => [
                Select::make('method')
                    ->label('Metode Pembayaran')
                    ->live()
                    ->options(function () use ($record): array {
                        $activeAttempt = OrderGatewayPaymentAttempt::query()
                            ->where('tenant_id', $record->tenant_id)
                            ->where('branch_id', $record->branch_id)
                            ->where('order_id', $record->getKey())
                            ->whereIn('status', [
                                OrderGatewayPaymentAttempt::STATUS_CREATING,
                                OrderGatewayPaymentAttempt::STATUS_PENDING,
                            ])
                            ->latest('id')
                            ->first();

                        $methods = TenantPaymentMethod::query()
                            ->where('tenant_id', $record->tenant_id)
                            ->where('is_active', true)
                            ->when($activeAttempt !== null, fn ($query) => $query->whereKey($activeAttempt->payment_method_id))
                            ->get()
                            ->filter(fn (TenantPaymentMethod $method): bool => $method->isAvailableAt($record->branch));

                        return $methods->mapWithKeys(fn (TenantPaymentMethod $method): array => [
                            $method->getKey() => $method->name,
                        ])->all();
                    })
                    ->default(TenantPaymentMethod::query()
                        ->where('tenant_id', $record->tenant_id)
                        ->where('code', 'cash')
                        ->where('is_active', true)
                        ->value('id'))
                    ->native(false)
                    ->required(),
                IdrInput::make('amount')
                    ->label('Nominal')
                    ->helperText('Sisa tagihan: Rp '.MoneyFormatter::format($record->balanceDue()))
                    ->rule('numeric')
                    ->minValue(0.01)
                    ->maxValue((float) (string) $this->unreservedPaymentBalance($record))
                    ->live(debounce: 300)
                    ->afterStateUpdated(function (Set $set, ?string $state) use ($record): void {
                        $pendingTransferAmount = TransferPaymentSubmission::query()
                            ->where('tenant_id', $record->tenant_id)
                            ->where('order_id', $record->getKey())
                            ->where('status', TransferPaymentSubmission::STATUS_PENDING)
                            ->sum('amount');
                        $availableBalance = BigDecimal::of($record->balanceDue())
                            ->minus((string) $pendingTransferAmount)
                            ->toScale(2);
                        if (! filled($state)) {
                            return;
                        }

                        $normalizedAmount = str_contains($state, ',')
                            ? str_replace(',', '.', str_replace('.', '', $state))
                            : (preg_match('/^[0-9]{1,3}(?:[.][0-9]{3})+$/', $state) === 1
                                ? str_replace('.', '', $state)
                                : $state);

                        if (! is_numeric($normalizedAmount)) {
                            return;
                        }

                        if (BigDecimal::of($normalizedAmount)->isGreaterThan($availableBalance)) {
                            $set('amount', MoneyFormatter::format($availableBalance));
                        }
                    })
                    ->prefix('Rp')
                    ->required()
                    ->visible(fn (Get $get): bool => TenantPaymentMethod::query()
                        ->whereKey((int) $get('method'))
                        ->where('processing_type', 'manual')
                        ->exists()),
                Select::make('bank_account_id')
                    ->label('Akun Tujuan')
                    ->options(fn (): array => BankAccount::query()
                        ->where('tenant_id', $record->tenant_id)
                        ->where('is_active', true)
                        ->with('account')
                        ->orderBy('bank_name')
                        ->get()
                        ->filter(fn (BankAccount $bank): bool => $bank->account !== null
                            && $bank->account->is_active
                            && $bank->account->account_type === 'asset'
                            && ! $bank->account->is_group
                            && $bank->account->branch_id === null)
                        ->mapWithKeys(fn (BankAccount $bank): array => [
                            $bank->getKey() => $bank->bank_name.' — '.$bank->account_number.' · '.$bank->account?->code,
                        ])->all())
                    ->searchable()
                    ->native(false)
                    ->required(fn (Get $get): bool => TenantPaymentMethod::query()
                        ->whereKey((int) $get('method'))
                        ->where('category', PaymentMethod::Transfer->value)
                        ->where('processing_type', 'manual')
                        ->exists())
                    ->visible(fn (Get $get): bool => TenantPaymentMethod::query()
                        ->whereKey((int) $get('method'))
                        ->where('category', PaymentMethod::Transfer->value)
                        ->where('processing_type', 'manual')
                        ->exists()),
                Select::make('edc_machine_id')
                    ->label('Mesin EDC')
                    ->options(fn (): array => EdcMachine::query()
                        ->where('tenant_id', $record->tenant_id)
                        ->where('branch_id', $record->branch_id)
                        ->where('is_active', true)
                        ->with('bankAccount')
                        ->orderBy('terminal_name')
                        ->get()
                        ->mapWithKeys(fn (EdcMachine $machine): array => [
                            $machine->getKey() => $machine->terminal_name.($machine->bankAccount !== null
                                ? ' — '.$machine->bankAccount->bank_name.' '.$machine->bankAccount->account_number
                                : ''),
                        ])->all())
                    ->searchable()
                    ->native(false)
                    ->required(fn (Get $get): bool => TenantPaymentMethod::query()
                        ->whereKey((int) $get('method'))
                        ->whereIn('category', [PaymentMethod::EdcDebit->value, PaymentMethod::EdcCredit->value])
                        ->where('processing_type', 'manual')
                        ->exists()
                        && EdcMachine::query()
                            ->where('tenant_id', $record->tenant_id)
                            ->where('branch_id', $record->branch_id)
                            ->where('is_active', true)
                            ->exists())
                    ->visible(fn (Get $get): bool => TenantPaymentMethod::query()
                        ->whereKey((int) $get('method'))
                        ->whereIn('category', [PaymentMethod::EdcDebit->value, PaymentMethod::EdcCredit->value])
                        ->where('processing_type', 'manual')
                        ->exists()),
                FileUpload::make('proof_path')
                    ->label('Foto Bukti Pembayaran (opsional)')
                    ->image()
                    ->maxSize(5120)
                    ->disk('local')
                    ->directory('transfer-payment-proofs')
                    ->visibility('private')
                    ->visible(fn (Get $get): bool => TenantPaymentMethod::query()
                        ->whereKey((int) $get('method'))
                        ->where('category', PaymentMethod::Transfer->value)
                        ->where('processing_type', 'manual')
                        ->exists()),
                TextInput::make('reference')->label('No. Referensi')->maxLength(255)
                    ->visible(fn (Get $get): bool => TenantPaymentMethod::query()
                        ->whereKey((int) $get('method'))
                        ->where('processing_type', 'manual')
                        ->exists()),
                Textarea::make('notes')->label('Keterangan')->rows(2)->maxLength(500)
                    ->visible(fn (Get $get): bool => TenantPaymentMethod::query()
                        ->whereKey((int) $get('method'))
                        ->where('processing_type', 'manual')
                        ->exists()),
                Hidden::make('idempotency_key'),
            ])
            ->action(function (array $data, Order $record): void {
                $method = TenantPaymentMethod::query()
                    ->where('tenant_id', $record->tenant_id)
                    ->where('is_active', true)
                    ->findOrFail((int) $data['method']);

                if (! $method->isAvailableAt($record->branch)) {
                    Notification::make()
                        ->title('Metode pembayaran tidak tersedia di outlet ini')
                        ->danger()
                        ->send();

                    return;
                }

                if ($method->processing_type === 'gateway') {
                    try {
                        app(TenantOrderMidtransPaymentService::class)->start(
                            order: $record,
                            method: $method,
                            user: Auth::user(),
                        );

                        Notification::make()
                            ->title('QRIS berhasil dibuat')
                            ->body('Pembayaran online sudah dibuat. Gunakan aksi Tampilkan QRIS untuk memperlihatkan kode kepada pelanggan.')
                            ->success()
                            ->send();
                    } catch (\Throwable $exception) {
                        Notification::make()
                            ->title('Pembayaran online belum dapat dimulai')
                            ->body($exception->getMessage())
                            ->danger()
                            ->send();
                    }

                    return;
                }

                if ($method->category === PaymentMethod::Transfer) {
                    $requiresVerification = Tenant::query()->find($record->tenant_id)?->requiresTransferPaymentVerification() ?? false;

                    $this->runLedgerAction(fn () => app(SubmitTransferPayment::class)->handle(
                        order: $record,
                        amount: $data['amount'],
                        method: $method,
                        bankAccountId: (int) ($data['bank_account_id'] ?? 0),
                        user: Auth::user(),
                        proofPath: $data['proof_path'] ?? null,
                        reference: $data['reference'] ?? null,
                        notes: $data['notes'] ?? null,
                        idempotencyKey: $data['idempotency_key'] ?? null,
                    ), $requiresVerification ? 'Pengajuan transfer menunggu verifikasi' : 'Pembayaran transfer berhasil dicatat');

                    return;
                }

                $this->runLedgerAction(fn () => app(RecordPayment::class)->handle(
                    order: $record,
                    amount: $data['amount'],
                    method: $method,
                    user: Auth::user(),
                    reference: $data['reference'] ?? null,
                    notes: $data['notes'] ?? null,
                    idempotencyKey: $data['idempotency_key'] ?? null,
                    edcMachineId: filled($data['edc_machine_id'] ?? null) ? (int) $data['edc_machine_id'] : null,
                ), 'Pembayaran dicatat');
            });
    }

    private function requestAdjustmentAction(): Action
    {
        return Action::make('requestAdjustment')->label('Refund / Kompensasi')->icon('heroicon-o-scale')
            ->color('warning')->authorize('view')->modalHeading('Ajukan Refund / Kompensasi')
            ->modalDescription('Pengajuan dari pengguna yang memiliki izin finance.manage akan langsung disetujui. Pengajuan dari pengguna tanpa izin tersebut tetap menunggu persetujuan.')
            ->schema([
                Select::make('type')->label('Jenis Pengajuan')->options([
                    OrderAdjustment::TYPE_REFUND => 'Refund (pengembalian pembayaran)',
                    OrderAdjustment::TYPE_COMPENSATION => 'Kompensasi (ganti rugi)',
                ])->required()->native(false),
                IdrInput::make('amount')->label('Nominal Pengajuan')->rule('numeric')->minValue(0.01)->prefix('Rp')->required(),
                TextInput::make('reason')->label('Alasan')->required()->maxLength(2000),
                Textarea::make('notes')->label('Catatan Tambahan')->rows(2)->maxLength(2000),
            ])
            ->action(function (array $data, Order $record): void {
                try {
                    $adjustment = app(ManageOrderAdjustment::class)->request(
                        order: $record, type: $data['type'], amount: $data['amount'], reason: $data['reason'],
                        user: Auth::user(), notes: $data['notes'] ?? null,
                    );

                    $this->record->refresh();

                    Notification::make()
                        ->success()
                        ->title($adjustment->status === OrderAdjustment::STATUS_APPROVED
                            ? 'Pengajuan langsung disetujui'
                            : 'Pengajuan berhasil dikirim ke owner')
                        ->send();
                } catch (DomainException $exception) {
                    Notification::make()->danger()->title('Pengajuan gagal')->body($exception->getMessage())->send();
                }
            });
    }

    protected function approveAdjustmentAction(): Action
    {
        return Action::make('approveAdjustment')->label('Setujui Pengajuan')->icon('heroicon-o-check-circle')
            ->color('success')->visible(fn (Order $record): bool => in_array(Auth::user()?->role, ['tenant_owner', 'branch_manager', 'cashier'], true)
                && Auth::user()?->hasPermissionTo('finance.manage') === true
                && $record->adjustments()->where('status', OrderAdjustment::STATUS_PENDING)->exists())
            ->authorize(fn (): bool => in_array(Auth::user()?->role, ['tenant_owner', 'branch_manager', 'cashier'], true)
                && Auth::user()?->hasPermissionTo('finance.manage') === true)
            ->modalHeading('Setujui Refund / Kompensasi')
            ->schema(fn (Order $record): array => [
                Select::make('adjustment_id')->label('Pengajuan Pending')
                    ->options($record->adjustments()->where('status', OrderAdjustment::STATUS_PENDING)->orderBy('requested_at')->get()
                        ->mapWithKeys(fn (OrderAdjustment $item): array => [$item->id => strtoupper($item->type).' — Rp '.MoneyFormatter::format($item->requested_amount).' — '.$item->reason])->all())
                    ->required()->searchable()->native(false),
                IdrInput::make('approved_amount')->label('Nominal Disetujui')->rule('numeric')->minValue(0.01)->prefix('Rp')->required(),
            ])
            ->action(function (array $data, Order $record): void {
                $adjustment = $record->adjustments()->findOrFail($data['adjustment_id']);
                $this->runLedgerAction(fn () => app(ManageOrderAdjustment::class)->approve($adjustment, $data['approved_amount'], Auth::user()), 'Pengajuan disetujui');
            });
    }

    protected function rejectAdjustmentAction(): Action
    {
        return Action::make('rejectAdjustment')->label('Tolak Pengajuan')->icon('heroicon-o-x-circle')->color('danger')
            ->visible(fn (Order $record): bool => in_array(Auth::user()?->role, ['tenant_owner', 'branch_manager', 'cashier'], true)
                && Auth::user()?->hasPermissionTo('finance.manage') === true
                && $record->adjustments()->where('status', OrderAdjustment::STATUS_PENDING)->exists())
            ->authorize(fn (): bool => in_array(Auth::user()?->role, ['tenant_owner', 'branch_manager', 'cashier'], true)
                && Auth::user()?->hasPermissionTo('finance.manage') === true)
            ->modalHeading('Tolak Refund / Kompensasi')
            ->schema(fn (Order $record): array => [
                Select::make('adjustment_id')->label('Pengajuan Pending')
                    ->options($record->adjustments()->where('status', OrderAdjustment::STATUS_PENDING)->orderBy('requested_at')->get()
                        ->mapWithKeys(fn (OrderAdjustment $item): array => [$item->id => strtoupper($item->type).' — Rp '.MoneyFormatter::format($item->requested_amount).' — '.$item->reason])->all())
                    ->required()->searchable()->native(false),
                Textarea::make('rejection_reason')->label('Alasan Penolakan')->required()->rows(2)->maxLength(2000),
            ])
            ->action(function (array $data, Order $record): void {
                $adjustment = $record->adjustments()->findOrFail($data['adjustment_id']);
                $this->runLedgerAction(fn () => app(ManageOrderAdjustment::class)->reject($adjustment, $data['rejection_reason'], Auth::user()), 'Pengajuan ditolak');
            });
    }

    protected function payAdjustmentAction(): Action
    {
        return Action::make('payAdjustment')->label('Bayar Pengajuan Disetujui')->icon('heroicon-o-banknotes')->color('success')
            ->visible(fn (Order $record): bool => in_array(Auth::user()?->role, ['tenant_owner', 'branch_manager'], true)
                && Auth::user()?->hasPermissionTo('finance.manage') === true
                && $record->adjustments()->where('status', OrderAdjustment::STATUS_APPROVED)->exists())
            ->authorize(fn (): bool => in_array(Auth::user()?->role, ['tenant_owner', 'branch_manager'], true)
                && Auth::user()?->hasPermissionTo('finance.manage') === true)
            ->modalHeading('Realisasi Refund / Kompensasi')
            ->schema(fn (Order $record): array => [
                Select::make('adjustment_id')->label('Pengajuan Disetujui')
                    ->options($record->adjustments()->where('status', OrderAdjustment::STATUS_APPROVED)->orderBy('approved_at')->get()
                        ->mapWithKeys(fn (OrderAdjustment $item): array => [$item->id => strtoupper($item->type).' — Rp '.MoneyFormatter::format($item->approved_amount)])->all())
                    ->required()->searchable()->native(false),
                Select::make('method')->label('Metode Refund')->options(PaymentMethod::options())->default(PaymentMethod::Cash->value)
                    ->native(false)->visible(fn (Get $get): bool => $get('adjustment_id') !== null
                        && $record->adjustments()->whereKey($get('adjustment_id'))->value('type') === OrderAdjustment::TYPE_REFUND),
                TextInput::make('reference')->label('No. Referensi')->maxLength(255),
                Select::make('expense_account_id')->label('Akun Beban Kompensasi')
                    ->options(fn (): array => ChartOfAccount::query()
                        ->with('parent:id,code,name')
                        ->where('account_type', 'expense')
                        ->where('is_active', true)
                        ->where('is_group', false)
                        ->orderBy('code')
                        ->get()
                        ->mapWithKeys(fn (ChartOfAccount $account): array => [
                            $account->id => ($account->parent
                                ? $account->parent->code.' — '.$account->parent->name.' / '
                                : '').$account->code.' — '.$account->name,
                        ])->all())
                    ->searchable()->preload()->native(false)->visible(fn (Get $get): bool => $get('adjustment_id') !== null
                        && $record->adjustments()->whereKey($get('adjustment_id'))->value('type') === OrderAdjustment::TYPE_COMPENSATION),
                Select::make('payment_source_type')->label('Sumber Dana')->options(['cash' => 'Kas', 'bank' => 'Bank'])->default('cash')->native(false)
                    ->visible(fn (Get $get): bool => $get('adjustment_id') !== null
                        && $record->adjustments()->whereKey($get('adjustment_id'))->value('type') === OrderAdjustment::TYPE_COMPENSATION),
                Select::make('bank_account_id')->label('Rekening Bank')
                    ->options(fn (): array => BankAccount::query()->where('is_active', true)->orderBy('bank_name')->get()
                        ->mapWithKeys(fn (BankAccount $bank): array => [$bank->id => $bank->bank_name.' — '.$bank->account_number])->all())
                    ->searchable()->native(false)->visible(fn (Get $get): bool => $get('payment_source_type') === 'bank'),
            ])
            ->action(function (array $data, Order $record): void {
                $adjustment = $record->adjustments()->findOrFail($data['adjustment_id']);
                $this->runLedgerAction(fn () => app(ManageOrderAdjustment::class)->markPaid(
                    adjustment: $adjustment, user: Auth::user(),
                    method: isset($data['method']) ? PaymentMethod::from($data['method']) : null,
                    reference: $data['reference'] ?? null,
                    expenseAccountId: isset($data['expense_account_id']) ? (int) $data['expense_account_id'] : null,
                    paymentSourceType: $data['payment_source_type'] ?? 'cash',
                    bankAccountId: isset($data['bank_account_id']) ? (int) $data['bank_account_id'] : null,
                ), 'Pembayaran pengajuan berhasil dicatat');
            });
    }

    protected function adjustmentHistoryAction(): Action
    {
        return Action::make('adjustmentHistory')->label('Riwayat Refund / Kompensasi')->icon('heroicon-o-clipboard-document-list')
            ->color('gray')
            ->visible(fn (): bool => Auth::user()?->hasPermissionTo('finance.view') === true)
            ->authorize(fn (): bool => Auth::user()?->hasPermissionTo('finance.view') === true)
            ->modalHeading('Riwayat Refund / Kompensasi')
            ->modalSubmitAction(false)->modalCancelActionLabel('Tutup')
            ->modalContent(fn (Order $record) => view('filament.app.resources.orders.adjustment-history', [
                'adjustments' => $record->adjustments()->with(['requester', 'approver', 'payer'])->latest('requested_at')->get(),
            ]));
    }

    private function requestCancellationAction(): Action
    {
        return Action::make('requestCancellation')
            ->label('Ajukan Pembatalan')
            ->icon('heroicon-o-document-minus')
            ->color('warning')
            ->authorize('view')
            ->visible(fn (Order $record): bool => Auth::user()?->hasPermissionTo('orders.cancel.request') === true
                && ! $record->status->isFinal()
                && BigDecimal::of($record->netPaidAmount())->isZero()
                && ! $record->cancellationRequests()->where('status', OrderCancellationRequest::STATUS_PENDING)->exists())
            ->modalHeading('Ajukan Pembatalan Order')
            ->modalDescription('Pengajuan akan menunggu persetujuan pemilik atau manajer cabang. Order belum dibatalkan sampai disetujui.')
            ->schema([
                Textarea::make('reason')
                    ->label('Alasan Pengajuan')
                    ->placeholder('Jelaskan alasan pembatalan pesanan')
                    ->rows(3)
                    ->required()
                    ->minLength(5)
                    ->maxLength(500),
            ])
            ->action(function (array $data, Order $record): void {
                $this->runLedgerAction(fn () => app(ManageOrderCancellationRequest::class)->request(
                    order: $record,
                    reason: trim($data['reason']),
                    user: Auth::user(),
                ), 'Pengajuan pembatalan dikirim');
            });
    }

    protected function approveCancellationAction(): Action
    {
        return Action::make('approveCancellation')
            ->label('Setujui Pembatalan')
            ->icon('heroicon-o-check-circle')
            ->color('success')
            ->authorize('view')
            ->visible(fn (Order $record): bool => in_array(Auth::user()?->role, ['tenant_owner', 'branch_manager'], true)
                && Auth::user()?->hasPermissionTo('orders.cancel') === true
                && $record->cancellationRequests()->where('status', OrderCancellationRequest::STATUS_PENDING)->exists())
            ->requiresConfirmation()
            ->modalHeading('Setujui Pembatalan Order')
            ->modalDescription(fn (Order $record): string => $this->cancellationRequestDescription($record).' Order akan langsung berubah menjadi Dibatalkan.')
            ->action(function (Order $record): void {
                $request = $record->cancellationRequests()
                    ->where('status', OrderCancellationRequest::STATUS_PENDING)
                    ->latest('id')
                    ->firstOrFail();

                $this->runLedgerAction(fn () => app(ManageOrderCancellationRequest::class)->approve(
                    cancellationRequest: $request,
                    user: Auth::user(),
                ), 'Pembatalan disetujui dan order dibatalkan');
            });
    }

    protected function rejectCancellationAction(): Action
    {
        return Action::make('rejectCancellation')
            ->label('Tolak Pengajuan')
            ->icon('heroicon-o-x-circle')
            ->color('danger')
            ->authorize('view')
            ->visible(fn (Order $record): bool => in_array(Auth::user()?->role, ['tenant_owner', 'branch_manager'], true)
                && Auth::user()?->hasPermissionTo('orders.cancel') === true
                && $record->cancellationRequests()->where('status', OrderCancellationRequest::STATUS_PENDING)->exists())
            ->modalHeading('Tolak Pengajuan Pembatalan')
            ->modalDescription(fn (Order $record): string => $this->cancellationRequestDescription($record))
            ->schema([
                Textarea::make('reason')
                    ->label('Alasan Penolakan')
                    ->rows(3)
                    ->required()
                    ->minLength(5)
                    ->maxLength(500),
            ])
            ->action(function (array $data, Order $record): void {
                $request = $record->cancellationRequests()
                    ->where('status', OrderCancellationRequest::STATUS_PENDING)
                    ->latest('id')
                    ->firstOrFail();

                $this->runLedgerAction(fn () => app(ManageOrderCancellationRequest::class)->reject(
                    cancellationRequest: $request,
                    reason: trim($data['reason']),
                    user: Auth::user(),
                ), 'Pengajuan pembatalan ditolak');
            });
    }

    protected function cancellationRequestDescription(Order $record): string
    {
        $request = $record->cancellationRequests()
            ->with('requester')
            ->where('status', OrderCancellationRequest::STATUS_PENDING)
            ->latest('id')
            ->first();

        if ($request === null) {
            return 'Tidak ada pengajuan pembatalan yang menunggu persetujuan.';
        }

        return 'Diajukan oleh '.($request->requester?->name ?? 'Pengguna tidak tersedia')
            .'. Alasan: '.$request->reason;
    }

    private function cancelOrderAction(): Action
    {
        return Action::make('cancelOrder')
            ->label('Batalkan Order')
            ->icon('heroicon-o-x-circle')
            ->color('danger')
            ->authorize('cancel')
            ->visible(fn (Order $record): bool => ! $record->status->isFinal()
                && BigDecimal::of($record->netPaidAmount())->isZero())
            ->requiresConfirmation()
            ->modalHeading('Batalkan Order')
            ->modalDescription('Order yang dibatalkan tidak dapat diproses kembali. Pastikan alasan pembatalan sudah benar.')
            ->schema([
                Textarea::make('reason')
                    ->label('Alasan Pembatalan')
                    ->placeholder('Contoh: pelanggan membatalkan pesanan sebelum proses dimulai')
                    ->rows(3)
                    ->required()
                    ->minLength(5)
                    ->maxLength(500),
            ])
            ->action(function (array $data, Order $record): void {
                $this->runLedgerAction(fn () => app(ChangeOrderStatus::class)->handle(
                    order: $record,
                    to: OrderStatus::Cancelled,
                    user: Auth::user(),
                    note: trim($data['reason']),
                ), 'Order dibatalkan');
            });
    }

    private function completeHandoverAction(): Action
    {
        return Action::make('completeHandover')
            ->label('Serahkan Paket')
            ->icon('heroicon-o-check-circle')
            ->color('success')
            ->authorize('completeHandover')
            ->visible(fn (Order $record): bool => $record->packages()->exists()
                ? $this->readyProductionPackages($record)->isNotEmpty()
                : $record->status === OrderStatus::Ready)
            ->requiresConfirmation()
            ->modalHeading('Konfirmasi Penyerahan Paket')
            ->modalDescription(fn (Order $record): string => $record->isDeliveredAwaitingConfirmation()
                ? 'Kurir sudah mengantar paket ini (diterima oleh '.($record->completedDeliveryTask()?->recipient_name ?? '—').'). Periksa bukti serah terima di detail order, lalu konfirmasi untuk menutup order. Pembayaran harus lunas.'
                : 'Paket hanya dapat diserahkan jika seluruh item di dalamnya sudah siap. Pembayaran order harus lunas dan tugas delivery harus selesai.')
            ->schema(fn (Order $record): array => $record->packages()->exists() ? [
                Select::make('package_id')
                    ->label('Paket Siap Diambil')
                    ->options($this->readyProductionPackages($record)->mapWithKeys(fn ($package): array => [
                        $package->getKey() => $package->code.' — '.$package->name.' ('.$package->items->count().' item)',
                    ])->all())
                    ->required()
                    ->native(false),
            ] : [])
            ->action(function (array $data, Order $record): void {
                try {
                    if ($record->packages()->exists()) {
                        $package = $record->packages()->findOrFail((int) ($data['package_id'] ?? 0));
                        $result = app(CompleteOrderPackageHandover::class)->handle($record, $package, Auth::user());
                        $title = $result['order_completed'] ? 'Seluruh pesanan berhasil diserahkan' : 'Paket berhasil diserahkan';
                        $body = $package->code.' diserahkan ('.$result['updated'].' item).';
                        if ($result['order_completed']) {
                            $body .= ' Order telah selesai.';
                        }
                    } else {
                        $result = app(CompleteOrderHandover::class)->handle($record, Auth::user());
                        $title = 'Pesanan berhasil diserahkan';
                        $body = $result['updated'].' item ditandai selesai.';
                    }

                    $this->record->refresh();
                    Notification::make()->success()->title($title)->body($body)->send();
                } catch (DomainException $exception) {
                    Notification::make()->danger()
                        ->title('Paket belum dapat diserahkan')
                        ->body($exception->getMessage())
                        ->send();
                }
            });
    }

    private function readyProductionPackages(Order $record): Collection
    {
        return $record->packages()
            ->with('items.progress')
            ->get()
            ->filter(fn ($package): bool => $package->handed_over_at === null
                && $package->items->isNotEmpty()
                && $package->items->every(fn ($item): bool => $item->progress?->status === OrderStatus::Ready))
            ->values();
    }

    private function changeStatusAction(): Action
    {
        return Action::make('changeStatus')
            ->label('Ubah Status')
            ->icon('heroicon-o-arrow-path')
            ->authorize('changeStatus')
            ->visible(fn (Order $record): bool => ! $record->status->isFinal())
            ->modalHeading('Ubah Status Order')
            ->schema(fn (Order $record): array => [
                Select::make('status')
                    ->label('Status Baru')
                    ->options(fn (): array => collect(OrderStatus::cases())
                        ->filter(fn (OrderStatus $status): bool => $record->status->canMoveTo($status)
                            && $status->canBeSetByRole(Auth::user()->role)
                            && $status !== OrderStatus::Cancelled)
                        ->mapWithKeys(fn (OrderStatus $status): array => [$status->value => $status->label()])
                        ->all())
                    ->native(false)
                    ->required(),
                Select::make('worker_id')
                    ->label('Petugas Produksi')
                    ->helperText('Opsional. Pilih jika petugas yang mengerjakan diketahui.')
                    ->options(fn (Order $record): array => User::query()
                        ->where('tenant_id', $record->tenant_id)
                        ->where('role', 'operator')
                        ->where('is_active', true)
                        ->whereHas('branches', fn ($query) => $query->whereKey($record->workshop_id ?? $record->branch_id))
                        ->orderBy('name')
                        ->pluck('name', 'id')
                        ->all())
                    ->searchable()
                    ->preload()
                    ->native(false),
                TextInput::make('machine_code')
                    ->label('Kode Mesin')
                    ->placeholder('Contoh: WASH-02')
                    ->maxLength(50),
                Textarea::make('note')->label('Catatan')->rows(2)->maxLength(500),
            ])
            ->action(function (array $data, Order $record): void {
                $targetStatus = OrderStatus::from($data['status']);

                if ($targetStatus === OrderStatus::Cancelled) {
                    abort_unless(Auth::user()->can('cancel', $record), 403);
                }

                $workerId = isset($data['worker_id']) ? (int) $data['worker_id'] : null;

                if (in_array($targetStatus, [
                    OrderStatus::Washing,
                    OrderStatus::Drying,
                    OrderStatus::Ironing,
                    OrderStatus::Packing,
                    OrderStatus::Ready,
                    OrderStatus::Completed,
                ], true)) {
                    try {
                        $result = app(ChangeOrderItemsStatus::class)->handle(
                            order: $record,
                            to: $targetStatus,
                            user: Auth::user(),
                            note: $data['note'] ?? null,
                            workerId: $workerId,
                            machineCode: $data['machine_code'] ?? null,
                        );

                        $this->record->refresh();

                        $skippedSummary = collect($result['skipped'])
                            ->map(fn (array $item): string => $item['service_name'].': '.$item['reason'])
                            ->implode(' ');

                        Notification::make()
                            ->title($result['updated'] > 0 ? 'Status diperbarui' : 'Tidak ada item yang berubah')
                            ->body(trim($result['updated'].' item diperbarui; '.count($result['skipped']).' item dilewati. Status order: '.$result['order_status']->label().'. '.$skippedSummary))
                            ->color($result['updated'] > 0 ? 'success' : 'warning')
                            ->send();
                    } catch (DomainException $exception) {
                        Notification::make()->danger()->title('Gagal')->body($exception->getMessage())->send();
                    }

                    return;
                }

                $this->runLedgerAction(fn () => app(ChangeOrderStatus::class)->handle(
                    order: $record,
                    to: $targetStatus,
                    user: Auth::user(),
                    note: $data['note'] ?? null,
                    workerId: $workerId,
                    machineCode: $data['machine_code'] ?? null,
                ), 'Status diperbarui');
            });
    }

    protected function runLedgerAction(callable $callback, string $successTitle): void
    {
        try {
            $callback();
        } catch (DomainException $exception) {
            Notification::make()->danger()->title('Gagal')->body($exception->getMessage())->send();

            return;
        }

        $this->record->refresh();

        Notification::make()->success()->title($successTitle)->send();
    }
}
