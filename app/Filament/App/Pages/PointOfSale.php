<?php

namespace App\Filament\App\Pages;

use App\Actions\Orders\CreateOrder as CreateOrderAction;
use App\Actions\Orders\RecordPayment;
use App\Actions\Orders\SubmitTransferPayment;
use App\Models\OrderGatewayPaymentAttempt;
use App\Models\TenantPaymentGatewayConfiguration;
use App\Support\MoneyFormatter;
use App\Support\OrderWhatsAppLink;
use App\Services\PaymentGateways\TenantOrderMidtransPaymentService;
use App\Services\OrderItemPhotoService;
use Closure;
use App\Enums\ServiceUnit;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Models\BankAccount;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerMembership;
use App\Models\EdcMachine;
use App\Models\Order;
use App\Models\OrderPackage;
use App\Models\PointReward;
use App\Models\Service;
use App\Models\TenantPaymentMethod;
use App\Models\TransferPaymentSubmission;
use App\Models\User;
use App\Rules\IndonesianMobilePhone;
use App\Rules\UniqueCustomerPhone;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use DomainException;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Schemas\Schema;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\WithFileUploads;
use Throwable;
use UnitEnum;
use BackedEnum;

class PointOfSale extends Page implements HasForms
{
    use InteractsWithForms;
    use WithFileUploads;

    protected string $view = 'filament.app.pages.point-of-sale';

    protected static ?string $slug = 'pos';

    protected static ?string $title = 'Kasir POS';

    protected static ?string $navigationLabel = 'Kasir POS';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-calculator';

    protected static string|UnitEnum|null $navigationGroup = 'Operasional';

    protected static ?int $navigationSort = 9;

    public array $customerForm = [];

    public ?int $customerId = null;

    public string $customerSearch = '';

    public string $customerPhone = '';

    public array $cart = [];

    public bool $packageGroupingEnabled = false;

    /** @var array<string, string> */
    public array $packageAssignments = [];

    /** @var array<string, string> */
    public array $packageNames = ['1' => 'Paket 1'];

    public bool $serviceSearchOpen = false;
    public string $serviceSearch = '';
    public ?int $selectedServiceId = null;
    public ?string $editingCartLineKey = null;
    public string $serviceFormQuantity = '1.00';
    public string $serviceFormNotes = '';
    public array $serviceEditorData = ['notes' => ''];
    public array $serviceFormPhotos = [];
    public array $cartPhotos = [];

    public string $discount = '0';

    public string $voucherCode = '';

    public ?int $pointRewardId = null;

    public bool $paymentModalOpen = false;

    /** customer | cart | summary | payment | confirmation | result */
    public string $checkoutStep = 'customer';

    public array $paymentLines = [];

    /** pay_later | partial | full */
    public string $paymentMode = 'pay_later';

    /** manual | gateway */
    public string $paymentChannel = 'manual';

    public ?string $gatewayPaymentMethodId = null;

    public string $gatewayPaymentAmount = '0.00';

    public bool $paymentLineEditorOpen = false;
    public ?int $paymentLineEditorIndex = null;
    public array $paymentLineEditorData = ['amount' => '', 'method' => '', 'bank_account_id' => '', 'edc_machine_id' => '', 'reference' => '', 'notes' => ''];

    public $paymentLineProof = null;

    public array $paymentLineProofs = [];

    public ?int $lastCreatedOrderId = null;

    public ?int $lastCreatedGatewayAttemptId = null;

    public ?int $lastCreatedGatewayMethodId = null;

    public string $lastCreatedGatewayAmount = '0.00';

    public ?string $gatewayStartError = null;

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user instanceof User
            && $user->is_active
            && $user->tenant_id !== null
            && in_array($user->role, ['branch_manager', 'cashier'], true)
            && $user->hasPermissionTo('orders.create');
    }

    protected function getHeaderActions(): array
    {
        return [];
    }

    public function getHeading(): string
    {
        return $this->currentBranchName();
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->form->fill(['customerId' => null]);
    }

    /**
     * Re-check POS access on every subsequent Livewire request so an open
     * register cannot keep exposing tenant data after access is revoked.
     */
    public function hydrate(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('customerId')
                    ->hiddenLabel()
                    ->placeholder('Cari nama atau nomor HP pelanggan...')
                    ->searchable()
                    ->allowHtml()
                    ->required()
                    ->columnSpanFull()
                    ->live()
                    ->getSearchResultsUsing(function (string $search): array {
                        $branch = $this->currentBranch();

                        return Customer::query()
                            ->with(['memberships' => $this->activeMembershipsConstraint()])
                            ->where('tenant_id', $branch->tenant_id)
                            ->where(function ($query) use ($search): void {
                                $query->where('name', 'like', "%{$search}%")
                                    ->orWhere('phone', 'like', "%{$search}%");
                            })
                            ->orderBy('name')
                            ->limit(50)
                            ->get()
                            ->mapWithKeys(fn (Customer $customer): array => [
                                $customer->getKey() => $this->customerOptionLabel($customer),
                            ])
                            ->all();
                    })
                    ->getOptionLabelUsing(function ($value): ?string {
                        if (blank($value)) {
                            return null;
                        }

                        $customer = Customer::query()
                            ->with(['memberships' => $this->activeMembershipsConstraint()])
                            ->where('tenant_id', $this->currentBranch()->tenant_id)
                            ->find($value);

                        return $customer ? $this->customerOptionLabel($customer) : null;
                    })
                    ->createOptionForm([
                        TextInput::make('name')
                            ->label('Nama Pelanggan')
                            ->required()
                            ->maxLength(255),
                        TextInput::make('phone')
                            ->label('Nomor HP / WhatsApp')
                            ->tel()
                            ->required()
                            ->maxLength(25)
                            ->helperText('Wajib diisi untuk mengirim invoice via WhatsApp.')
                            ->rules([
                                new IndonesianMobilePhone,
                                new UniqueCustomerPhone((int) $this->currentBranch()->tenant_id),
                            ]),
                    ])
                    ->createOptionAction(fn ($action) => $action
                        ->label('Tambah pelanggan baru')
                        ->modalHeading('Pelanggan Baru')
                        ->modalSubmitActionLabel('Simpan Pelanggan'))
                    ->createOptionUsing(fn (array $data): int => $this->createCustomerOption($data))
                    ->afterStateUpdated(fn ($state) => $this->syncCustomerSelection($state)),
            ])
            ->statePath('customerForm');
    }

    protected function getForms(): array
    {
        return ['form', 'serviceEditorForm'];
    }

    public function serviceEditorForm(Schema $schema): Schema
    {
        return $schema
            ->components([
                Textarea::make('notes')
                    ->hiddenLabel()
                    ->placeholder('Contoh: pisahkan pakaian putih, noda di bagian kerah...')
                    ->rows(3)
                    ->maxLength(5000),
            ])
            ->statePath('serviceEditorData');
    }

    public function currentWorkshopName(): ?string
    {
        $branch = $this->currentBranch();

        return $branch->is_workshop ? null : $branch->defaultWorkshop?->name;
    }

    public function currentBranchName(): string
    {
        return $this->currentBranch()->name;
    }

    public function customerCatalog(): \Illuminate\Support\Collection
    {
        $branch = $this->currentBranch();

        return Customer::query()
            ->with(['memberships' => $this->activeMembershipsConstraint()])
            ->where('tenant_id', $branch->tenant_id)
            ->when(filled($this->customerSearch), function ($query): void {
                $search = trim($this->customerSearch);

                $query->where(function ($customerQuery) use ($search): void {
                    $customerQuery
                        ->where('name', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%");
                });
            })
            ->orderBy('name')
            ->limit(50)
            ->get();
    }

    public function serviceCatalog(): \Illuminate\Support\Collection
    {
        $branch = $this->currentBranch();
        $selectedServiceIds = collect($this->cartLines())
            ->pluck('id')
            ->unique()
            ->values()
            ->all();

        $query = Service::query()
            ->where('tenant_id', $branch->tenant_id)
            ->where('is_active', true)
            ->when(filled($this->serviceSearch), fn ($query) => $query->where('name', 'like', '%'.trim($this->serviceSearch).'%'))
            ->with(['branchPrices' => fn ($query) => $query->where('branch_id', $branch->getKey())]);

        if ($selectedServiceIds !== []) {
            $placeholders = implode(', ', array_fill(0, count($selectedServiceIds), '?'));

            $query->orderByRaw("CASE WHEN id IN ({$placeholders}) THEN 0 ELSE 1 END", $selectedServiceIds);
        }

        return $query
            ->orderBy('name')
            ->limit(30)
            ->get();
    }

    public function adjustServiceQuantity(int $serviceId, int $direction): void
    {
        $this->ensureCustomerSelected();

        if (! in_array($direction, [-1, 1], true)) {
            return;
        }

        $service = $this->availableService($serviceId);
        $line = collect($this->cartLines())->firstWhere('id', $service->getKey());

        if ($line === null) {
            return;
        }

        $lineKey = (string) $line['line_key'];

        if ($direction === 1) {
            $this->adjustCartQuantity($lineKey, 1);

            return;
        }

        $current = (float) $line['quantity'];

        // In the catalog, one unit is the removal threshold. Above that,
        // decrement using the service's normal quantity step.
        if ($current <= 1.0) {
            $this->removeFromCart($lineKey);

            return;
        }

        $this->adjustCartQuantity($lineKey, -1);
    }

    public function serviceForEditor(): ?Service
    {
        if ($this->selectedServiceId === null) {
            return null;
        }

        return Service::query()
            ->where('tenant_id', $this->currentBranch()->tenant_id)
            ->where('is_active', true)
            ->find($this->selectedServiceId);
    }

    public function selectedCustomer(): ?Customer
    {
        if ($this->customerId === null) {
            return null;
        }

        return Customer::query()
            ->with(['memberships' => $this->activeMembershipsConstraint()])
            ->where('tenant_id', $this->currentBranch()->tenant_id)
            ->find($this->customerId);
    }

    private function activeMembershipsConstraint(): Closure
    {
        return fn ($query) => $query
            ->where('status', CustomerMembership::STATUS_ACTIVE)
            ->where('started_at', '<=', now())
            ->where('expired_at', '>', now())
            ->with('memberTier')
            ->orderByDesc('started_at');
    }

    private function customerOptionLabel(Customer $customer): string
    {
        $membership = $customer->memberships->first();
        $memberTierName = $membership?->memberTier?->name;
        $membershipBadge = filled($memberTierName)
            ? '<span class="inline-flex w-fit rounded-full bg-primary-50 px-2 py-0.5 text-xs font-semibold text-primary-700 dark:bg-primary-400/10 dark:text-primary-300">'.e($memberTierName).' Member</span>'
            : '';

        $name = e($customer->name);
        $phone = e($customer->phone ?: 'Nomor HP belum diisi');

        return <<<HTML
            <div class="flex flex-col gap-1">
                <span class="font-medium">{$name}</span>
                <span class="text-xs text-gray-500">{$phone}</span>
                {$membershipBadge}
            </div>
            HTML;
    }

    public function selectCustomer(int $customerId): void
    {
        $customer = Customer::query()
            ->where('tenant_id', $this->currentBranch()->tenant_id)
            ->findOrFail($customerId);

        $this->customerId = (int) $customer->getKey();
        $this->pointRewardId = null;
        $this->customerForm['customerId'] = $this->customerId;
        $this->checkoutStep = 'cart';
        $this->lastCreatedOrderId = null;
    }

    public function syncCustomerSelection(mixed $value): void
    {
        $this->customerId = filled($value) ? (int) $value : null;
        $this->pointRewardId = null;
        $this->checkoutStep = $this->customerId === null ? 'customer' : 'cart';

        if ($this->customerId !== null) {
            $this->lastCreatedOrderId = null;
        }
    }

    public function createCustomerOption(array $data): int
    {
        abort_unless(static::canAccess(), 403);

        $data = validator($data, [
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', 'max:25', new IndonesianMobilePhone, new UniqueCustomerPhone((int) $this->currentBranch()->tenant_id)],
        ])->validate();

        $customer = Customer::query()->create([
            'tenant_id' => $this->currentBranch()->tenant_id,
            'name' => $data['name'],
            'phone' => $data['phone'] ?? null,
        ]);

        $this->customerId = (int) $customer->getKey();
        $this->pointRewardId = null;
        $this->customerForm['customerId'] = $this->customerId;
        $this->checkoutStep = 'cart';
        $this->lastCreatedOrderId = null;

        return (int) $customer->getKey();
    }

    /**
     * Legacy customers may not have a phone number yet. The cashier
     * completes it here so the invoice can be sent over WhatsApp;
     * creating an order is blocked until the number is valid.
     */
    public function saveCustomerPhone(): void
    {
        abort_unless(static::canAccess(), 403);

        $selectedCustomer = $this->selectedCustomer();

        if ($selectedCustomer === null) {
            throw ValidationException::withMessages(['customerId' => 'Pilih pelanggan terlebih dahulu.']);
        }

        DB::transaction(function () use ($selectedCustomer): void {
            $customer = Customer::query()
                ->where('tenant_id', $this->currentBranch()->tenant_id)
                ->lockForUpdate()
                ->find($selectedCustomer->getKey());

            if ($customer === null) {
                throw ValidationException::withMessages(['customerId' => 'Pilih pelanggan terlebih dahulu.']);
            }

            // This panel only completes a missing/invalid legacy number.
            // Changing an already valid number goes through customer
            // management (customers.manage), not the POS.
            if ($customer->hasValidPhone()) {
                throw ValidationException::withMessages([
                    'customerPhone' => 'Nomor HP pelanggan sudah valid. Ubah nomor melalui menu Pelanggan.',
                ]);
            }

            $data = validator(
                ['customerPhone' => $this->customerPhone],
                ['customerPhone' => [
                    'required', 'string', 'max:25',
                    new IndonesianMobilePhone,
                    new UniqueCustomerPhone((int) $this->currentBranch()->tenant_id, (int) $customer->getKey()),
                ]],
            )->validate();

            $customer->update(['phone' => $data['customerPhone']]);
        });

        $this->customerPhone = '';
        $this->resetErrorBag('customerPhone');
    }

    private function ensureCustomerSelected(): void
    {
        abort_if($this->selectedCustomer() === null, 403, 'Pilih pelanggan terlebih dahulu.');
    }

    public function clearCustomer(): void
    {
        $this->customerId = null;
        $this->customerForm['customerId'] = null;
        $this->checkoutStep = 'customer';
    }

    public function backToCustomer(): void
    {
        $this->ensureCustomerSelected();
        $this->checkoutStep = 'customer';
    }

    public function backToCart(): void
    {
        $this->ensureCustomerSelected();
        $this->checkoutStep = 'cart';
    }

    public function backToSummary(): void
    {
        $this->ensureCustomerSelected();
        $this->checkoutStep = 'summary';
    }

    public function backToPayment(): void
    {
        $this->ensureCustomerSelected();
        $this->checkoutStep = 'payment';
        $this->paymentModalOpen = true;
    }

    public function continueToSummary(): void
    {
        $this->ensureCustomerSelected();
        if ($this->cartLines() === []) {
            Notification::make()->title('Keranjang masih kosong')->warning()->send();
            return;
        }
        $this->checkoutStep = 'summary';
    }

    public function continueToPayment(): void
    {
        $this->openPaymentModal();
    }

    public function continueToConfirmation(): void
    {
        $this->ensureCustomerSelected();

        if ($this->paymentChannel === 'gateway' && $this->paymentMode !== 'pay_later') {
            $this->gatewayPaymentAmount = $this->normalizeIdrIntegerInput($this->gatewayPaymentAmount, 'gatewayPaymentAmount');
        }

        if ($this->cartLines() === []) {
            throw ValidationException::withMessages(['cart' => 'Tambahkan minimal satu layanan aktif ke keranjang.']);
        }

        if ($this->paymentMode === 'pay_later') {
            $this->paymentChannel = 'manual';
            $this->paymentLines = [];
            $this->gatewayPaymentAmount = '0.00';
        } else {
            $this->validate([
                'paymentMode' => ['required', 'in:partial,full'],
                'paymentChannel' => ['required', 'in:manual,gateway'],
                'paymentLines' => ['array'],
                'paymentLines.*.amount' => ['required_if:paymentChannel,manual', 'numeric', 'gt:0', 'decimal:0,2'],
                'paymentLines.*.method' => ['required_if:paymentChannel,manual', 'integer', 'min:1'],
                'paymentLines.*.bank_account_id' => ['nullable', 'integer', 'min:1'],
                'paymentLines.*.edc_machine_id' => ['nullable', 'integer', 'min:1'],
                'paymentLines.*.reference' => ['nullable', 'string', 'max:255'],
                'paymentLines.*.notes' => ['nullable', 'string', 'max:500'],
                'gatewayPaymentMethodId' => $this->paymentChannel === 'gateway'
                    ? ['required', 'integer', 'min:1']
                    : ['nullable'],
                'gatewayPaymentAmount' => $this->paymentChannel === 'gateway'
                    ? ['required', 'numeric', 'gt:0', 'decimal:0,2']
                    : ['nullable'],
            ], [
                'paymentLines.*.amount.required_if' => 'Nominal pembayaran wajib diisi.',
                'paymentLines.*.amount.numeric' => 'Nominal pembayaran harus berupa angka.',
                'paymentLines.*.amount.gt' => 'Nominal pembayaran harus lebih dari Rp 0.',
                'paymentLines.*.method.required_if' => 'Metode pembayaran wajib dipilih.',
            ]);

            if ($this->paymentChannel === 'gateway' && $this->paymentLines !== []) {
                throw ValidationException::withMessages([
                    'paymentLines' => 'Pembayaran QRIS diproses sebagai satu transaksi gateway, bukan split manual.',
                ]);
            }

            try {
                if ($this->paymentChannel === 'gateway') {
                    $this->resolveGatewayPaymentMethod($this->gatewayPaymentMethodId);
                } else {
                    foreach ($this->paymentLines as $line) {
                        $method = $this->resolvePaymentMethod($line['method'] ?? null);

                        if ($method->category === PaymentMethod::Transfer) {
                            $bankAccount = $this->availableBankAccounts()->first(
                                fn (BankAccount $account): bool => (int) $account->getKey() === (int) ($line['bank_account_id'] ?? 0),
                            );

                            if ($bankAccount === null) {
                                throw new DomainException('Pilih rekening tujuan untuk pembayaran Transfer Bank.');
                            }
                        }

                        if (in_array($method->category, [PaymentMethod::EdcDebit, PaymentMethod::EdcCredit], true)) {
                            $this->resolveEdcMachineForLine($line['edc_machine_id'] ?? null);
                        }
                    }
                }
            } catch (DomainException $exception) {
                throw ValidationException::withMessages(['paymentLines' => $exception->getMessage()]);
            }

            if ($this->paymentChannel === 'gateway') {
                try {
                    BigDecimal::of($this->gatewayPaymentAmount)->toScale(0, RoundingMode::Unnecessary);
                } catch (\Throwable) {
                    throw ValidationException::withMessages([
                        'gatewayPaymentAmount' => 'Nominal pembayaran QRIS harus berupa bilangan bulat IDR.',
                    ]);
                }
            }

            $paymentTotal = BigDecimal::of($this->paymentTotal());
            $grandTotal = BigDecimal::of($this->grandTotal());

            if ($this->paymentMode === 'full' && ! $paymentTotal->isEqualTo($grandTotal)) {
                throw ValidationException::withMessages([
                    'paymentLines' => 'Full Settlement harus membayar seluruh total tagihan.',
                ]);
            }

            if ($this->paymentMode === 'partial') {
                if (! $this->currentBranch()->tenant->allowsPartialPayment()) {
                    throw ValidationException::withMessages(['paymentMode' => 'Pembayaran sebagian dinonaktifkan.']);
                }

                if ($paymentTotal->isLessThanOrEqualTo(0) || $paymentTotal->isGreaterThan($grandTotal)) {
                    throw ValidationException::withMessages([
                        'paymentLines' => 'Nominal DP harus lebih dari Rp 0 dan tidak boleh melebihi total tagihan.',
                    ]);
                }
            }

            if ($paymentTotal->isGreaterThan($grandTotal)) {
                throw ValidationException::withMessages(['paymentLines' => 'Total pembayaran melebihi total tagihan.']);
            }
        }

        $this->paymentModalOpen = false;
        $this->checkoutStep = 'confirmation';
    }

    public function startNewOrder(): void
    {
        $this->lastCreatedOrderId = null;
        $this->lastCreatedGatewayAttemptId = null;
        $this->lastCreatedGatewayMethodId = null;
        $this->lastCreatedGatewayAmount = '0.00';
        $this->gatewayStartError = null;
        $this->customerId = null;
        $this->customerSearch = '';
        $this->customerForm = ['customerId' => null];
        $this->cart = [];
        $this->cartPhotos = [];
        $this->packageGroupingEnabled = false;
        $this->packageAssignments = [];
        $this->packageNames = ['1' => 'Paket 1'];
        $this->serviceSearchOpen = false;
        $this->serviceSearch = '';
        $this->resetServiceEditor();
        $this->discount = '0';
        $this->voucherCode = '';
        $this->pointRewardId = null;
        $this->paymentLines = [];
        $this->paymentLineProof = null;
        $this->paymentLineProofs = [];
        $this->paymentMode = 'pay_later';
        $this->paymentChannel = 'manual';
        $this->gatewayPaymentMethodId = null;
        $this->gatewayPaymentAmount = '0.00';
        $this->paymentModalOpen = false;
        $this->checkoutStep = 'customer';
    }

    public function openServiceSearch(): void
    {
        $this->ensureCustomerSelected();
        $this->serviceSearchOpen = true;
        $this->serviceSearch = '';
        $this->resetServiceEditor();
    }

    public function closeServiceSearch(): void
    {
        $this->serviceSearchOpen = false;
        $this->serviceSearch = '';
        $this->resetServiceEditor();
    }

    public function beginAddService(int $serviceId): void
    {
        $service = $this->availableService($serviceId);
        $this->editingCartLineKey = null;
        $this->serviceSearchOpen = false;
        $this->selectedServiceId = (int) $service->getKey();
        $this->serviceFormQuantity = '1.00';
        $this->serviceFormNotes = '';
        $this->serviceEditorData = ['notes' => ''];
        $this->serviceFormPhotos = [];
    }

    public function editCartLine(string $lineKey): void
    {
        $this->ensureCustomerSelected();
        $lineKey = $this->resolveCartLineKey($lineKey);

        if ($lineKey === null) {
            throw ValidationException::withMessages(['cart' => 'Item keranjang tidak ditemukan.']);
        }

        $line = $this->cart[$lineKey];
        $service = $this->availableService((int) $line['service_id']);

        $this->editingCartLineKey = $lineKey;
        $this->selectedServiceId = (int) $service->getKey();
        $this->serviceFormQuantity = (string) ($line['quantity'] ?? '1.00');
        $this->serviceFormNotes = (string) ($line['notes'] ?? '');
        $this->serviceEditorData = ['notes' => $this->serviceFormNotes];
        $this->serviceFormPhotos = $this->cartPhotos[$lineKey] ?? [];
        $this->serviceSearchOpen = false;
    }

    public function saveServiceToCart(): void
    {
        $this->ensureCustomerSelected();
        $service = $this->availableService((int) $this->selectedServiceId);
        $this->serviceFormNotes = (string) ($this->serviceEditorData['notes'] ?? '');

        $this->validate([
            'serviceFormQuantity' => ['required', 'numeric', 'gt:0', 'decimal:0,2'],
            'serviceFormNotes' => ['nullable', 'string', 'max:5000'],
            'serviceFormPhotos' => ['array', 'max:5'],
            'serviceFormPhotos.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ]);

        if ($service->unit === ServiceUnit::Piece
            && (float) $this->serviceFormQuantity !== (float) (int) $this->serviceFormQuantity) {
            throw ValidationException::withMessages([
                'serviceFormQuantity' => 'Layanan PCS harus menggunakan jumlah bulat.',
            ]);
        }

        $isEditing = $this->editingCartLineKey !== null;
        $lineKey = $this->editingCartLineKey ?? (string) Str::uuid();
        $this->cart[$lineKey] = [
            'service_id' => (int) $service->getKey(),
            'quantity' => $this->serviceFormQuantity,
            'notes' => trim($this->serviceFormNotes),
        ];
        $this->cartPhotos[$lineKey] = $this->serviceFormPhotos;

        $this->resetServiceEditor();
        $this->serviceSearchOpen = false;
        $this->serviceSearch = '';

        Notification::make()
            ->title($isEditing ? 'Spesifikasi layanan diperbarui' : 'Layanan ditambahkan ke keranjang')
            ->success()
            ->send();
    }

    public function clearServicePhotos(): void
    {
        $this->serviceFormPhotos = [];
    }

    private function resetServiceEditor(): void
    {
        $this->selectedServiceId = null;
        $this->editingCartLineKey = null;
        $this->serviceFormQuantity = '1.00';
        $this->serviceFormNotes = '';
        $this->serviceEditorData = ['notes' => ''];
        $this->serviceFormPhotos = [];
    }

    public function addToCart(int $serviceId): void
    {
        $this->ensureCustomerSelected();

        $service = $this->availableService($serviceId);
        $lineKey = (string) Str::uuid();

        $this->cart[$lineKey] = [
            'service_id' => (int) $service->getKey(),
            'quantity' => '1.00',
            'notes' => '',
        ];
    }

    public function adjustCartQuantity(string $lineKey, int $direction): void
    {
        $this->ensureCustomerSelected();
        $lineKey = $this->resolveCartLineKey($lineKey);

        if ($lineKey === null || ! in_array($direction, [-1, 1], true)) {
            return;
        }

        $service = $this->availableService((int) $this->cart[$lineKey]['service_id']);
        $current = (float) ($this->cart[$lineKey]['quantity'] ?? 1);
        $step = $service->unit === ServiceUnit::Piece ? 1.0 : 0.5;
        $minimum = $service->unit === ServiceUnit::Piece ? 1.0 : 0.01;
        $next = max($minimum, round($current + ($step * $direction), 2));

        $this->updateQuantity($lineKey, number_format($next, 2, '.', ''));
    }

    public function updateQuantity(string|int $lineKey, mixed $quantity): void
    {
        $this->ensureCustomerSelected();

        $lineKey = $this->resolveCartLineKey($lineKey);

        if ($lineKey === null) {
            return;
        }

        $service = $this->availableService((int) $this->cart[$lineKey]['service_id']);
        $value = is_scalar($quantity) ? trim((string) $quantity) : '';

        if ($value === '' || ! is_numeric($value) || (float) $value <= 0) {
            unset($this->cart[$lineKey], $this->cartPhotos[$lineKey]);

            return;
        }

        if ($service->unit === ServiceUnit::Piece && (float) $value !== (float) (int) $value) {
            throw ValidationException::withMessages([
                'cart.'.$lineKey.'.quantity' => 'Layanan PCS harus menggunakan jumlah bulat.',
            ]);
        }

        $this->cart[$lineKey]['quantity'] = $value;
    }

    public function updateItemNotes(string $lineKey, mixed $notes): void
    {
        $this->ensureCustomerSelected();

        if (! isset($this->cart[$lineKey])) {
            throw ValidationException::withMessages(['cart' => 'Item keranjang tidak ditemukan.']);
        }

        $value = is_scalar($notes) ? trim((string) $notes) : '';

        if (mb_strlen($value) > 5000) {
            throw ValidationException::withMessages([
                'cart.'.$lineKey.'.notes' => 'Instruksi item maksimal 5.000 karakter.',
            ]);
        }

        $this->cart[$lineKey]['notes'] = $value;
    }

    public function removeFromCart(string|int $lineKey): void
    {
        $this->ensureCustomerSelected();

        $lineKey = $this->resolveCartLineKey($lineKey);

        if ($lineKey !== null) {
            unset($this->cart[$lineKey], $this->cartPhotos[$lineKey]);

            if ($this->editingCartLineKey === $lineKey) {
                $this->resetServiceEditor();
            }
        }
    }

    private function resolveCartLineKey(string|int $lineKey): ?string
    {
        $key = (string) $lineKey;

        if (isset($this->cart[$key])) {
            return $key;
        }

        // Keep compatibility with callers that still pass a service ID.
        foreach ($this->cart as $candidateKey => $line) {
            if ((int) ($line['service_id'] ?? 0) === (int) $lineKey) {
                return (string) $candidateKey;
            }
        }

        return null;
    }

    private function normalizeLegacyCartState(): void
    {
        $normalized = [];

        foreach ($this->cart as $key => $value) {
            if (is_array($value)) {
                $normalized[(string) $key] = $value;

                continue;
            }

            // Older Livewire sessions and callers stored cart as service ID => quantity.
            $normalized[(string) Str::uuid()] = [
                'service_id' => (int) $key,
                'quantity' => is_scalar($value) ? (string) $value : '0',
                'notes' => '',
            ];
        }

        $this->cart = $normalized;
    }

    public function cartLines(): array
    {
        $branch = $this->currentBranch();
        $cartItems = collect($this->cart)->map(
            fn ($value, $key): array => is_array($value) ? $value : [
                'service_id' => (int) $key,
                'quantity' => is_scalar($value) ? (string) $value : '0',
                'notes' => '',
            ],
        );

        if ($cartItems->isEmpty()) {
            return [];
        }

        $services = Service::query()
            ->where('tenant_id', $branch->tenant_id)
            ->where('is_active', true)
            ->whereIn('id', $cartItems->pluck('service_id')->map(fn ($id): int => (int) $id)->unique())
            ->with(['branchPrices' => fn ($query) => $query->where('branch_id', $branch->getKey())])
            ->get()
            ->keyBy('id');

        return $cartItems
            ->map(function (array $cartItem, string $lineKey) use ($services): ?array {
                $service = $services->get((int) $cartItem['service_id']);

                if ($service === null) {
                    return null;
                }

                $quantity = BigDecimal::of((string) ($cartItem['quantity'] ?? '0'))
                    ->toScale(2, RoundingMode::HalfUp);
                $price = BigDecimal::of($service->priceForBranch($this->currentBranch()))->toScale(2);
                $subtotal = $price->multipliedBy($quantity)->toScale(2);

                return [
                    'line_key' => $lineKey,
                    'id' => (int) $service->getKey(),
                    'name' => $service->name,
                    'unit' => $service->unit->value,
                    'unit_label' => $service->unit->label(),
                    'quantity' => (string) $quantity,
                    'price' => (string) $price,
                    'subtotal' => (string) $subtotal,
                    'notes' => (string) ($cartItem['notes'] ?? ''),
                    'photo_count' => count($this->cartPhotos[$lineKey] ?? []),
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    public function subtotal(): string
    {
        return (string) collect($this->cartLines())
            ->reduce(fn (BigDecimal $total, array $line): BigDecimal => $total->plus($line['subtotal']), BigDecimal::zero())
            ->toScale(2);
    }

    /**
     * Format IDR values without hiding supported fractional amounts.
     */
    public function formatMoney(mixed $amount): string
    {
        return MoneyFormatter::format($amount);
    }

    public function discountAmount(): string
    {
        $discount = $this->normalizeLocalizedIdrInput($this->discount);

        if (! is_numeric($discount)) {
            return '0.00';
        }

        return (string) BigDecimal::of($discount)->toScale(2, RoundingMode::HalfUp);
    }

    public function membershipDiscountDetails(): ?array
    {
        $customer = $this->selectedCustomer();
        if ($customer === null) {
            return null;
        }

        $membership = $customer->memberships->first();
        $tier = $membership?->memberTier;

        if ($membership === null || $tier === null) {
            return null;
        }

        return [
            'membership_id' => (int) $membership->getKey(),
            'tier_id' => (int) $tier->getKey(),
            'tier_name' => $tier->name,
            'discount_percent' => (string) $tier->discount_percent,
        ];
    }

    public function membershipDiscountAmount(): string
    {
        $details = $this->membershipDiscountDetails();
        if ($details === null) {
            return '0.00';
        }

        $percent = BigDecimal::of($details['discount_percent']);
        return (string) BigDecimal::of($this->subtotal())
            ->multipliedBy($percent)
            ->dividedBy(100, 2, RoundingMode::HalfUp);
    }

    public function voucherPreview(): ?array
    {
        if (blank($this->voucherCode) || BigDecimal::of($this->subtotal())->isZero()) {
            return null;
        }

        try {
            $promotion = app(\App\Actions\Orders\ResolveOrderPromotion::class)->handle(
                tenantId: (int) $this->currentBranch()->tenant_id,
                voucherCode: $this->voucherCode,
                subtotal: BigDecimal::of($this->subtotal()),
            );

            return [
                'promo_name' => $promotion['promo']->name,
                'voucher_code' => $promotion['voucher']->code,
                'discount' => (string) $promotion['discount'],
            ];
        } catch (DomainException) {
            return null;
        }
    }

    public function voucherPreviewError(): ?string
    {
        if (blank($this->voucherCode) || BigDecimal::of($this->subtotal())->isZero()) {
            return null;
        }

        try {
            app(\App\Actions\Orders\ResolveOrderPromotion::class)->handle(
                tenantId: (int) $this->currentBranch()->tenant_id,
                voucherCode: $this->voucherCode,
                subtotal: BigDecimal::of($this->subtotal()),
            );

            return null;
        } catch (DomainException $exception) {
            return $exception->getMessage();
        }
    }

    /**
     * Automatic promo preview (UAT-026): shown only while no voucher code
     * is entered, because a voucher code replaces the automatic promo at
     * checkout. Read-only; CreateOrder resolves and locks it for real.
     */
    public function autoPromoPreview(): ?array
    {
        if (filled($this->voucherCode) || BigDecimal::of($this->subtotal())->isZero()) {
            return null;
        }

        $promotion = app(\App\Actions\Orders\ResolveOrderPromotion::class)->resolveAuto(
            tenantId: (int) $this->currentBranch()->tenant_id,
            subtotal: BigDecimal::of($this->subtotal()),
        );

        if ($promotion === null) {
            return null;
        }

        // Same cap as checkout (Serasi, 2027-01-02): the membership
        // benefit is kept in full and the automatic promo only fills the
        // headroom left after the manual, membership, and point
        // discounts, so the preview matches the order that will be saved.
        $headroom = BigDecimal::of($this->subtotal())
            ->minus($this->discountAmount())
            ->minus($this->membershipDiscountAmount())
            ->minus($this->pointDiscountAmount());

        if ($headroom->isLessThanOrEqualTo(0)) {
            return null;
        }

        $discount = $promotion['discount']->isGreaterThan($headroom)
            ? $headroom->toScale(2, RoundingMode::HalfUp)
            : $promotion['discount'];

        return [
            'promo_name' => $promotion['promo']->name,
            'discount' => (string) $discount,
        ];
    }

    public function promoDiscountAmount(): string
    {
        return $this->voucherPreview()['discount']
            ?? $this->autoPromoPreview()['discount']
            ?? '0.00';
    }

    public function customerPointsBalance(): int
    {
        return (int) ($this->selectedCustomer()?->loyalty_points ?? 0);
    }

    /**
     * Rewards redeemable as a POS discount for the selected customer.
     *
     * @return list<array{id: int, label: string, points_required: int, discount_amount: string, affordable: bool}>
     */
    public function pointRewardOptions(): array
    {
        if ($this->customerId === null) {
            return [];
        }

        $balance = $this->customerPointsBalance();

        return PointReward::query()
            ->where('tenant_id', $this->currentBranch()->tenant_id)
            ->where('is_active', true)
            ->where('discount_amount', '>', 0)
            ->where(fn ($query) => $query->whereNull('stock')->orWhere('stock', '>=', 1))
            ->orderBy('points_required')
            ->get()
            ->map(fn (PointReward $reward): array => [
                'id' => (int) $reward->getKey(),
                'label' => $reward->reward_name.' · '.number_format((int) $reward->points_required, 0, ',', '.').' poin = Rp '.$this->formatMoney((float) $reward->discount_amount),
                'points_required' => (int) $reward->points_required,
                'discount_amount' => (string) $reward->discount_amount,
                'affordable' => $balance >= (int) $reward->points_required,
            ])
            ->all();
    }

    public function selectedPointReward(): ?array
    {
        if ($this->pointRewardId === null) {
            return null;
        }

        foreach ($this->pointRewardOptions() as $option) {
            if ($option['id'] === $this->pointRewardId) {
                return $option;
            }
        }

        return null;
    }

    public function pointDiscountAmount(): string
    {
        $reward = $this->selectedPointReward();

        if ($reward === null || ! $reward['affordable']) {
            return '0.00';
        }

        return (string) BigDecimal::of($reward['discount_amount'])->toScale(2, RoundingMode::HalfUp);
    }

    public function pointRedeemError(): ?string
    {
        if ($this->pointRewardId === null) {
            return null;
        }

        $reward = $this->selectedPointReward();

        if ($reward === null) {
            return 'Hadiah poin tidak tersedia atau tidak aktif.';
        }

        if (! $reward['affordable']) {
            return 'Poin pelanggan tidak mencukupi untuk menukarkan hadiah ini.';
        }

        return null;
    }

    public function totalDiscountAmount(): string
    {
        return (string) BigDecimal::of($this->discountAmount())
            ->plus($this->membershipDiscountAmount())
            ->plus($this->promoDiscountAmount())
            ->plus($this->pointDiscountAmount())
            ->toScale(2, RoundingMode::HalfUp);
    }

    public function grandTotal(): string
    {
        $subtotal = BigDecimal::of($this->subtotal());
        $discount = BigDecimal::of($this->totalDiscountAmount());

        return (string) ($discount->isGreaterThan($subtotal) || $discount->isLessThan(0)
            ? BigDecimal::zero()
            : $subtotal->minus($discount))->toScale(2);
    }

    public function paymentTotal(): string
    {
        if ($this->paymentChannel === 'gateway') {
            return is_numeric($this->gatewayPaymentAmount)
                ? (string) BigDecimal::of($this->gatewayPaymentAmount)->toScale(2, RoundingMode::HalfUp)
                : '0.00';
        }

        return (string) collect($this->paymentLines)
            ->reduce(function (BigDecimal $total, array $line): BigDecimal {
                $amount = $line['amount'] ?? 0;

                return is_numeric($amount) ? $total->plus((string) $amount) : $total;
            }, BigDecimal::zero())
            ->toScale(2, RoundingMode::HalfUp);
    }

    public function paymentRemaining(): string
    {
        return (string) BigDecimal::of($this->grandTotal())
            ->minus($this->paymentTotal())
            ->toScale(2);
    }

    public function openPaymentModal(?string $cartModalId = null): void
    {
        $this->ensureCustomerSelected();

        if ($this->cart === []) {
            Notification::make()->title('Keranjang masih kosong')->warning()->send();

            return;
        }

        $defaultMethodId = $this->defaultPaymentMethodId();
        $defaultGatewayMethodId = $this->defaultGatewayPaymentMethodId();
        $hasPaymentMethod = $defaultMethodId !== null || $defaultGatewayMethodId !== null;

        $this->paymentMode = ! $hasPaymentMethod && BigDecimal::of($this->grandTotal())->isGreaterThan(0)
            ? 'pay_later'
            : 'full';
        $this->paymentChannel = $defaultMethodId !== null || $defaultGatewayMethodId === null ? 'manual' : 'gateway';
        $this->gatewayPaymentMethodId = $defaultGatewayMethodId;
        $this->gatewayPaymentAmount = $this->paymentChannel === 'gateway' && $this->paymentMode === 'full'
            ? $this->grandTotal()
            : '0.00';

        $this->paymentLines = $this->paymentChannel === 'manual'
            && $this->paymentMode === 'full'
            && $defaultMethodId !== null
            && BigDecimal::of($this->grandTotal())->isGreaterThan(0)
            ? [[
                'amount' => $this->grandTotal(),
                'method' => $defaultMethodId,
                'bank_account_id' => '', 'edc_machine_id' => '',
                'reference' => '',
                'notes' => '',
            ]]
            : [];

        $this->paymentModalOpen = true;
        $this->checkoutStep = 'payment';

        if (filled($cartModalId)) {
            $this->dispatch('close-modal', id: $cartModalId);
        }
    }

    public function canUsePartialPayment(): bool
    {
        return $this->currentBranch()->tenant->allowsPartialPayment()
            && ($this->paymentMethods() !== [] || $this->gatewayPaymentMethods() !== []);
    }

    public function setPaymentMode(string $mode): void
    {
        if (! in_array($mode, ['pay_later', 'partial', 'full'], true)) {
            throw ValidationException::withMessages(['paymentMode' => 'Skema pembayaran tidak valid.']);
        }

        if ($mode === 'pay_later') {
            $this->paymentMode = $mode;
            $this->paymentChannel = 'manual';
            $this->paymentLines = [];
            $this->gatewayPaymentAmount = '0.00';

            return;
        }

        $hasSelectedChannelMethod = $this->paymentChannel === 'gateway'
            ? $this->defaultGatewayPaymentMethodId() !== null
            : $this->defaultPaymentMethodId() !== null;

        if (BigDecimal::of($this->grandTotal())->isGreaterThan(0) && ! $hasSelectedChannelMethod) {
            $this->paymentChannel = $this->defaultPaymentMethodId() !== null ? 'manual' : 'gateway';
            $hasSelectedChannelMethod = $this->paymentChannel === 'gateway'
                ? $this->defaultGatewayPaymentMethodId() !== null
                : $this->defaultPaymentMethodId() !== null;
        }

        if (BigDecimal::of($this->grandTotal())->isGreaterThan(0) && ! $hasSelectedChannelMethod) {
            Notification::make()
                ->title('Belum ada metode pembayaran yang tersedia di outlet ini')
                ->body('Pilih Pay Later atau atur metode pembayaran pada pengaturan tenant.')
                ->warning()
                ->send();

            return;
        }

        if ($mode === 'partial' && ! $this->canUsePartialPayment()) {
            Notification::make()
                ->title('Pembayaran DP tidak tersedia')
                ->body('Pembayaran sebagian sedang dinonaktifkan untuk perusahaan ini.')
                ->warning()
                ->send();

            return;
        }

        $this->paymentMode = $mode;

        if ($this->paymentChannel === 'gateway') {
            $this->paymentLines = [];
            $this->gatewayPaymentAmount = $mode === 'partial' ? '' : $this->grandTotal();
            $this->gatewayPaymentMethodId ??= $this->defaultGatewayPaymentMethodId();

            return;
        }

        $defaultMethodId = $this->defaultPaymentMethodId();
        $this->gatewayPaymentAmount = '0.00';
        $this->paymentLines = match ($mode) {
            'partial' => [[
                'amount' => '',
                'method' => $defaultMethodId,
                'bank_account_id' => '', 'edc_machine_id' => '',
                'reference' => '',
                'notes' => '',
            ]],
            'full' => BigDecimal::of($this->grandTotal())->isZero() ? [] : [[
                'amount' => $this->grandTotal(),
                'method' => $defaultMethodId,
                'bank_account_id' => '', 'edc_machine_id' => '',
                'reference' => '',
                'notes' => '',
            ]],
        };
    }

    public function selectManualPaymentMethod(string $methodId): void
    {
        $method = $this->resolvePaymentMethod($methodId);

        if ($this->paymentChannel === 'gateway') {
            $this->gatewayPaymentMethodId = null;
            $this->gatewayPaymentAmount = '0.00';
            $this->paymentLines = [];
        }

        $this->paymentChannel = 'manual';
        $existingIndex = collect($this->paymentLines)->search(
            fn (array $line): bool => (string) ($line['method'] ?? '') === (string) $method->getKey(),
        );

        if ($existingIndex !== false) {
            $this->openPaymentLineEditor((int) $existingIndex);

            return;
        }

        $this->paymentLines[] = [
            'amount' => max(0, (float) $this->paymentRemaining()),
            'method' => (string) $method->getKey(),
            'bank_account_id' => '', 'edc_machine_id' => '',
            'reference' => '',
            'notes' => '',
        ];
        $this->openPaymentLineEditor(array_key_last($this->paymentLines));
    }

    public function openPaymentLineEditor(int $index): void
    {
        if ($this->paymentChannel === 'gateway') {
            $this->paymentLineEditorIndex = null;
            $this->paymentLineEditorData = [
                'amount' => $this->gatewayPaymentAmount,
                'method' => (string) ($this->gatewayPaymentMethodId ?? ''),
                'bank_account_id' => '', 'edc_machine_id' => '',
                'reference' => '',
                'notes' => '',
            ];
            $this->paymentLineProof = null;
            $this->paymentLineEditorOpen = true;

            return;
        }

        if (! array_key_exists($index, $this->paymentLines)) {
            return;
        }

        $this->paymentLineEditorIndex = $index;
        $this->paymentLineEditorData = array_merge([
            'amount' => '', 'method' => '', 'bank_account_id' => '', 'edc_machine_id' => '', 'reference' => '', 'notes' => '',
        ], $this->paymentLines[$index]);
        $this->paymentLineEditorData['amount'] = $this->formatLocalizedIdrInput($this->paymentLineEditorData['amount'] ?? '');
        $this->paymentLineProof = $this->paymentLineProofs[$index] ?? null;
        $this->paymentLineEditorOpen = true;
    }

    public function savePaymentLineEditor(): void
    {
        if ($this->paymentChannel === 'gateway') {
            $this->paymentLineEditorData['amount'] = $this->normalizeIdrIntegerInput($this->paymentLineEditorData['amount'] ?? '');

            $this->validate([
                'paymentLineEditorData.amount' => ['required', 'numeric', 'gt:0', 'decimal:0,0'],
            ], [
                'paymentLineEditorData.amount.required' => 'Nominal pembayaran wajib diisi.',
                'paymentLineEditorData.amount.gt' => 'Nominal pembayaran harus lebih dari Rp 0.',
            ]);
            $this->gatewayPaymentAmount = (string) $this->paymentLineEditorData['amount'];
            $this->paymentLineEditorOpen = false;

            return;
        }

        $this->paymentLineEditorData['amount'] = $this->normalizeLocalizedIdrInput($this->paymentLineEditorData['amount'] ?? '');

        $this->validate([
            'paymentLineEditorData.amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2'],
            'paymentLineEditorData.method' => ['required', 'integer', 'min:1'],
            'paymentLineEditorData.bank_account_id' => ['nullable', 'integer', 'min:1'],
            'paymentLineEditorData.edc_machine_id' => ['nullable', 'integer', 'min:1'],
            'paymentLineEditorData.reference' => ['nullable', 'string', 'max:255'],
            'paymentLineEditorData.notes' => ['nullable', 'string', 'max:500'],
            'paymentLineProof' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ], [
            'paymentLineEditorData.amount.required' => 'Nominal pembayaran wajib diisi.',
            'paymentLineEditorData.amount.gt' => 'Nominal pembayaran harus lebih dari Rp 0.',
            'paymentLineEditorData.method.required' => 'Metode pembayaran wajib dipilih.',
        ]);

        $method = $this->resolvePaymentMethod($this->paymentLineEditorData['method']);
        $index = $this->paymentLineEditorIndex;

        if ($index === null || ! array_key_exists($index, $this->paymentLines)) {
            throw ValidationException::withMessages(['paymentLineEditorData' => 'Item pembayaran tidak ditemukan.']);
        }

        $bankAccountId = null;

        if ($method->category === PaymentMethod::Transfer) {
            $bankAccount = $this->availableBankAccounts()
                ->first(fn (BankAccount $account): bool => (int) $account->getKey() === (int) ($this->paymentLineEditorData['bank_account_id'] ?? 0));

            if ($bankAccount === null) {
                throw ValidationException::withMessages([
                    'paymentLineEditorData.bank_account_id' => 'Pilih rekening tujuan yang aktif.',
                ]);
            }

            $bankAccountId = (string) $bankAccount->getKey();
        }

        $edcMachineId = null;

        if (in_array($method->category, [PaymentMethod::EdcDebit, PaymentMethod::EdcCredit], true)) {
            try {
                $edcMachineId = $this->resolveEdcMachineForLine($this->paymentLineEditorData['edc_machine_id'] ?? null);
            } catch (DomainException $exception) {
                throw ValidationException::withMessages([
                    'paymentLineEditorData.edc_machine_id' => $exception->getMessage(),
                ]);
            }
        }

        $this->paymentLines[$index] = [
            'amount' => (string) $this->paymentLineEditorData['amount'],
            'method' => (string) $method->getKey(),
            'bank_account_id' => $bankAccountId,
            'edc_machine_id' => $edcMachineId,
            'reference' => (string) ($this->paymentLineEditorData['reference'] ?? ''),
            'notes' => (string) ($this->paymentLineEditorData['notes'] ?? ''),
        ];

        if ($this->paymentLineProof !== null) {
            $this->paymentLineProofs[$index] = $this->paymentLineProof;
        }

        $this->paymentLineProof = null;
        $this->paymentLineEditorOpen = false;
    }

    private function normalizeLocalizedIdrInput(mixed $value): string
    {
        $value = trim((string) $value);

        if (str_contains($value, ',')) {
            return str_replace(',', '.', str_replace('.', '', $value));
        }

        if (preg_match('/^\\d{1,3}(?:\\.\\d{3})+$/', $value) === 1) {
            return str_replace('.', '', $value);
        }

        return $value;
    }

    private function formatLocalizedIdrInput(mixed $value): string
    {
        $normalized = $this->normalizeLocalizedIdrInput($value);

        if (! is_numeric($normalized)) {
            return (string) $value;
        }

        return number_format((float) $normalized, 2, ',', '.');
    }

    private function normalizeIdrIntegerInput(mixed $value, string $errorKey = 'paymentLineEditorData.amount'): string
    {
        $value = trim((string) $value);
        $isPlainInteger = preg_match('/^\\d+$/', $value) === 1;
        $isGroupedInteger = preg_match('/^\\d{1,3}(?:\\.\\d{3})+$/', $value) === 1;
        $isLegacyIntegerDecimal = preg_match('/^\\d+\\.00$/', $value) === 1;

        if (! $isPlainInteger && ! $isGroupedInteger && ! $isLegacyIntegerDecimal) {
            throw ValidationException::withMessages([
                $errorKey => 'Masukkan nominal Rupiah berupa bilangan bulat yang valid.',
            ]);
        }

        if ($isLegacyIntegerDecimal) {
            return substr($value, 0, -3);
        }

        return $isGroupedInteger ? str_replace('.', '', $value) : $value;
    }

    public function closePaymentLineEditor(): void
    {
        $this->paymentLineEditorOpen = false;
        $this->paymentLineEditorIndex = null;
        $this->paymentLineProof = null;
    }

    public function addPaymentLine(): void
    {
        $defaultMethodId = $this->defaultPaymentMethodId();

        if ($this->paymentMode === 'pay_later' || $defaultMethodId === null) {
            return;
        }

        $this->selectManualPaymentMethod($defaultMethodId);
    }

    public function setPaymentChannel(string $channel): void
    {
        if (! in_array($channel, ['manual', 'gateway'], true)) {
            throw ValidationException::withMessages(['paymentChannel' => 'Jenis pemrosesan pembayaran tidak valid.']);
        }

        if ($channel === 'manual' && $this->defaultPaymentMethodId() === null) {
            Notification::make()->title('Metode pembayaran manual tidak tersedia di outlet ini')->warning()->send();

            return;
        }

        if ($channel === 'gateway' && $this->defaultGatewayPaymentMethodId() === null) {
            Notification::make()->title('QRIS Midtrans belum aktif atau belum tersedia di outlet ini')->warning()->send();

            return;
        }

        $this->paymentChannel = $channel;

        if ($channel === 'gateway') {
            $this->paymentLines = [];
            $this->gatewayPaymentMethodId = $this->defaultGatewayPaymentMethodId();
            $this->gatewayPaymentAmount = $this->paymentMode === 'partial' ? '' : $this->grandTotal();

            return;
        }

        $this->gatewayPaymentAmount = '0.00';
        $defaultMethodId = $this->defaultPaymentMethodId();
        $this->paymentLines = match ($this->paymentMode) {
            'pay_later' => [],
            'partial' => [[
                'amount' => '',
                'method' => $defaultMethodId,
                'bank_account_id' => '', 'edc_machine_id' => '',
                'reference' => '',
                'notes' => '',
            ]],
            'full' => BigDecimal::of($this->grandTotal())->isZero() ? [] : [[
                'amount' => $this->grandTotal(),
                'method' => $defaultMethodId,
                'bank_account_id' => '', 'edc_machine_id' => '',
                'reference' => '',
                'notes' => '',
            ]],
        };
    }

    public function removePaymentLine(int $index): void
    {
        unset($this->paymentLines[$index], $this->paymentLineProofs[$index]);
        $this->paymentLines = array_values($this->paymentLines);
        $this->paymentLineProofs = array_values($this->paymentLineProofs);
    }

    public function closePaymentModal(): void
    {
        $this->paymentModalOpen = false;
        $this->checkoutStep = 'summary';
    }

    public function canGroupPackagesInPos(): bool
    {
        $branch = $this->currentBranch();

        return ! $branch->is_workshop
            && ($branch->package_grouping_mode ?? 'operator') === 'cashier';
    }

    public function enablePackageGrouping(): void
    {
        abort_unless($this->canGroupPackagesInPos(), 403);

        $this->packageGroupingEnabled = true;
        $this->packageNames = ['1' => 'Paket 1'];

        foreach ($this->cartLines() as $line) {
            $this->packageAssignments[$line['line_key']] = '1';
        }
    }

    public function disablePackageGrouping(): void
    {
        $this->packageGroupingEnabled = false;
        $this->packageAssignments = [];
        $this->packageNames = ['1' => 'Paket Utama'];
    }

    public function addPackageGroup(): void
    {
        abort_unless($this->canGroupPackagesInPos() && $this->packageGroupingEnabled, 403);

        if (count($this->packageNames) >= 50) {
            throw ValidationException::withMessages([
                'packageNames' => 'Maksimal 50 paket dalam satu order.',
            ]);
        }

        $nextId = (string) (max(array_map('intval', array_keys($this->packageNames) ?: [0])) + 1);
        $this->packageNames[$nextId] = 'Paket '.$nextId;
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return list<array{name: string, item_indexes: list<int>}>|null
     */
    private function packageGroupsForOrder(array $lines): ?array
    {
        if (! $this->packageGroupingEnabled) {
            return null;
        }

        if (! $this->canGroupPackagesInPos()) {
            throw ValidationException::withMessages([
                'packageGroupingEnabled' => 'Pengelompokan paket di POS tidak aktif untuk outlet ini.',
            ]);
        }

        $groups = [];

        foreach ($lines as $index => $line) {
            $lineKey = (string) $line['line_key'];
            $groupId = (string) ($this->packageAssignments[$lineKey] ?? '1');

            if (! array_key_exists($groupId, $this->packageNames)) {
                throw ValidationException::withMessages([
                    'packageAssignments.'.$lineKey => 'Pilih paket produksi yang tersedia.',
                ]);
            }

            $groups[$groupId]['item_indexes'][] = $index;
        }

        $packages = [];

        foreach ($this->packageNames as $groupId => $name) {
            if (! isset($groups[(string) $groupId])) {
                continue;
            }

            $packages[] = [
                'name' => trim((string) $name),
                'item_indexes' => $groups[(string) $groupId]['item_indexes'],
            ];
        }

        return $packages;
    }

    public function createOrder(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->normalizeLegacyCartState();
        $this->discount = $this->normalizeLocalizedIdrInput($this->discount);

        if ($this->paymentMode === 'pay_later') {
            // Pay Later is intentionally represented by no ledger rows at all.
            $this->paymentLines = [];
            $this->paymentChannel = 'manual';
            $this->gatewayPaymentAmount = '0.00';
        }

        $this->validate([
            'customerId' => ['required', 'integer'],
            'cart' => ['required', 'array', 'min:1'],
            'cart.*.service_id' => ['required', 'integer'],
            'cart.*.quantity' => ['required', 'numeric', 'gt:0'],
            'cart.*.notes' => ['nullable', 'string', 'max:5000'],
            'discount' => ['required', 'numeric', 'min:0', 'decimal:0,2'],
            'voucherCode' => ['nullable', 'string', 'max:100'],
            'pointRewardId' => ['nullable', 'integer'],
            'paymentMode' => ['required', 'in:pay_later,partial,full'],
            'paymentChannel' => ['required', 'in:manual,gateway'],
            'paymentLines' => ['array'],
            'paymentLines.*.amount' => ['required_if:paymentMode,partial,full', 'numeric', 'gt:0', 'decimal:0,2'],
            'paymentLines.*.method' => ['required_if:paymentMode,partial,full', 'integer', 'min:1'],
            'paymentLines.*.bank_account_id' => ['nullable', 'integer', 'min:1'],
            'paymentLines.*.edc_machine_id' => ['nullable', 'integer', 'min:1'],
            'paymentLines.*.reference' => ['nullable', 'string', 'max:255'],
            'paymentLines.*.notes' => ['nullable', 'string', 'max:500'],
            'gatewayPaymentMethodId' => $this->paymentChannel === 'gateway'
                ? ['required', 'integer', 'min:1']
                : ['nullable'],
            'gatewayPaymentAmount' => $this->paymentChannel === 'gateway'
                ? ['required', 'numeric', 'gt:0', 'decimal:0,2']
                : ['nullable'],
        ], [
            'paymentLines.*.amount.required_if' => 'Nominal pembayaran wajib diisi.',
            'paymentLines.*.amount.numeric' => 'Nominal pembayaran harus berupa angka.',
            'paymentLines.*.amount.gt' => 'Nominal pembayaran harus lebih dari Rp 0.',
            'paymentLines.*.method.required_if' => 'Metode pembayaran wajib dipilih.',
        ]);

        $branch = $this->currentBranch();
        $customer = $this->selectedCustomer();

        if ($customer === null) {
            throw ValidationException::withMessages(['customerId' => 'Pilih pelanggan terlebih dahulu.']);
        }

        if (! $customer->hasValidPhone()) {
            throw ValidationException::withMessages([
                'customerPhone' => 'Nomor HP pelanggan wajib dilengkapi sebelum membuat pesanan, agar invoice dapat dikirim via WhatsApp.',
            ]);
        }

        $lines = $this->cartLines();
        $packageGroups = $this->packageGroupsForOrder($lines);

        if ($lines === []) {
            throw ValidationException::withMessages(['cart' => 'Tambahkan minimal satu layanan aktif ke keranjang.']);
        }

        foreach ($lines as $line) {
            if ($line['unit'] === ServiceUnit::Piece->value && (float) $line['quantity'] !== (float) (int) $line['quantity']) {
                throw ValidationException::withMessages([
                    'cart.'.$line['id'] => 'Layanan PCS harus menggunakan jumlah bulat.',
                ]);
            }
        }

        $subtotal = BigDecimal::of($this->subtotal());
        $discount = BigDecimal::of($this->discountAmount());
        $total = BigDecimal::of($this->grandTotal());
        $paymentTotal = BigDecimal::of($this->paymentTotal());
        $paymentMode = $this->paymentMode;
        $paymentChannel = $this->paymentChannel;

        if ($discount->isGreaterThan($subtotal)) {
            throw ValidationException::withMessages(['discount' => 'Diskon tidak boleh melebihi subtotal.']);
        }

        if ($paymentChannel === 'gateway' && $this->paymentLines !== []) {
            throw ValidationException::withMessages([
                'paymentLines' => 'Pembayaran QRIS diproses sebagai satu transaksi gateway, bukan split manual.',
            ]);
        }

        if ($paymentMode === 'full' && ! $paymentTotal->isEqualTo($total)) {
            throw ValidationException::withMessages([
                'paymentLines' => 'Full Settlement harus membayar seluruh total tagihan.',
            ]);
        }

        if ($paymentMode === 'partial') {
            if (! $branch->tenant->allowsPartialPayment()) {
                throw ValidationException::withMessages(['paymentMode' => 'Pembayaran sebagian dinonaktifkan.']);
            }

            if ($paymentTotal->isLessThanOrEqualTo(0) || $paymentTotal->isGreaterThan($total)) {
                throw ValidationException::withMessages([
                    'paymentLines' => 'Nominal DP harus lebih dari Rp 0 dan tidak boleh melebihi total tagihan.',
                ]);
            }
        }

        if ($paymentMode === 'pay_later' && $paymentTotal->isGreaterThan(0)) {
            throw ValidationException::withMessages(['paymentLines' => 'Pay Later tidak boleh mencatat pembayaran saat ini.']);
        }

        if ($paymentTotal->isGreaterThan($total)) {
            throw ValidationException::withMessages(['paymentLines' => 'Total pembayaran melebihi total tagihan.']);
        }

        try {
            $gatewayMethod = $paymentChannel === 'gateway'
                ? $this->resolveGatewayPaymentMethod($this->gatewayPaymentMethodId)
                : null;

            $gatewayAmount = (string) BigDecimal::of($this->gatewayPaymentAmount)->toScale(2);

            if ($gatewayMethod !== null) {
                try {
                    BigDecimal::of($gatewayAmount)->toScale(0, RoundingMode::Unnecessary);
                } catch (\Throwable) {
                    throw ValidationException::withMessages([
                        'gatewayPaymentAmount' => 'Nominal pembayaran QRIS harus berupa bilangan bulat IDR.',
                    ]);
                }
            }

            $storedPhotoPaths = [];
            $storedProofPaths = [];

            $order = DB::transaction(function () use ($branch, $customer, $lines, $discount, $paymentMode, $paymentChannel, $paymentTotal, $packageGroups, &$storedPhotoPaths, &$storedProofPaths): Order {
                $order = app(CreateOrderAction::class)->handle(
                    branch: $branch,
                    user: Auth::user(),
                    customerId: (int) $customer->getKey(),
                    items: array_map(
                        fn (array $line): array => [
                            'service_id' => $line['id'],
                            'quantity' => $line['quantity'],
                            'notes' => $line['notes'],
                        ],
                        $lines,
                    ),
                    discount: (string) $discount,
                    voucherCode: filled($this->voucherCode) ? $this->voucherCode : null,
                    packages: $packageGroups,
                    pointRewardId: $this->pointRewardId,
                );

                if ($paymentMode === 'full' && ! BigDecimal::of((string) $order->total)->isEqualTo($paymentTotal)) {
                    throw new DomainException('Total order berubah saat checkout. Periksa kembali ringkasan sebelum memproses pembayaran.');
                }

                $orderItems = $order->items()->orderBy('id')->get();

                foreach ($orderItems as $index => $orderItem) {
                    $uploads = $this->cartPhotos[$lines[$index]['line_key']] ?? [];

                    if ($uploads !== []) {
                        $storedPhotoPaths = array_merge(
                            $storedPhotoPaths,
                            app(OrderItemPhotoService::class)->storeForItem($orderItem, Auth::user(), $uploads),
                        );
                    }
                }

                if ($paymentChannel === 'manual') {
                    $paymentLines = collect($this->paymentLines)
                        ->sortBy(fn (array $line): int => $this->resolvePaymentMethod($line['method'])->category === PaymentMethod::Transfer ? 1 : 0);

                    foreach ($paymentLines as $lineIndex => $line) {
                        if (! BigDecimal::of((string) $line['amount'])->isGreaterThan(0)) {
                            continue;
                        }

                        $method = $this->resolvePaymentMethod($line['method']);

                        if ($method->category === PaymentMethod::Transfer) {
                            $proofUpload = $this->paymentLineProofs[$lineIndex] ?? null;
                            $proofPath = $proofUpload?->store('transfer-payment-proofs', 'local');

                            if ($proofPath !== null) {
                                $storedProofPaths[] = $proofPath;
                            }

                            app(SubmitTransferPayment::class)->handle(
                                order: $order,
                                amount: $line['amount'],
                                method: $method,
                                bankAccountId: (int) ($line['bank_account_id'] ?? 0),
                                user: Auth::user(),
                                proofPath: $proofPath,
                                reference: filled($line['reference'] ?? null) ? $line['reference'] : null,
                                notes: filled($line['notes'] ?? null) ? $line['notes'] : 'Pembayaran melalui Kasir POS',
                                idempotencyKey: (string) Str::uuid(),
                                partOfFullSettlement: $paymentMode === 'full',
                            );

                            continue;
                        }

                        $edcMachineId = in_array($method->category, [PaymentMethod::EdcDebit, PaymentMethod::EdcCredit], true)
                            ? $this->resolveEdcMachineForLine($line['edc_machine_id'] ?? null)
                            : null;

                        app(RecordPayment::class)->handle(
                            order: $order,
                            amount: $line['amount'],
                            method: $method,
                            user: Auth::user(),
                            edcMachineId: $edcMachineId !== null ? (int) $edcMachineId : null,
                            reference: filled($line['reference'] ?? null) ? $line['reference'] : null,
                            notes: filled($line['notes'] ?? null) ? $line['notes'] : 'Pembayaran melalui Kasir POS',
                            idempotencyKey: (string) Str::uuid(),
                            partOfFullSettlement: $paymentMode === 'full',
                        );
                    }
                }

                return $order->fresh();
            });
        } catch (DomainException $exception) {
            if (($storedPhotoPaths ?? []) !== []) {
                Storage::disk('local')->delete($storedPhotoPaths);
            }
            if (($storedProofPaths ?? []) !== []) {
                Storage::disk('local')->delete($storedProofPaths);
            }

            Notification::make()
                ->title('Order gagal dibuat')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        } catch (\Throwable $exception) {
            if (($storedPhotoPaths ?? []) !== []) {
                Storage::disk('local')->delete($storedPhotoPaths);
            }
            if (($storedProofPaths ?? []) !== []) {
                Storage::disk('local')->delete($storedProofPaths);
            }

            throw $exception;
        }

        $this->lastCreatedOrderId = (int) $order->getKey();
        $this->lastCreatedGatewayMethodId = $gatewayMethod !== null ? (int) $gatewayMethod->getKey() : null;
        $this->lastCreatedGatewayAmount = $gatewayMethod !== null ? $gatewayAmount : '0.00';
        $this->lastCreatedGatewayAttemptId = null;
        $this->gatewayStartError = null;
        $this->cart = [];
        $this->cartPhotos = [];
        $this->serviceSearchOpen = false;
        $this->serviceSearch = '';
        $this->resetServiceEditor();
        $this->discount = '0';
        $this->voucherCode = '';
        $this->pointRewardId = null;
        $this->customerId = null;
        $this->customerForm = ['customerId' => null];
        $this->paymentLines = [];
        $this->paymentLineProof = null;
        $this->paymentLineProofs = [];
        $this->paymentMode = 'pay_later';
        $this->paymentChannel = 'manual';
        $this->gatewayPaymentMethodId = null;
        $this->gatewayPaymentAmount = '0.00';
        $this->paymentModalOpen = false;
        $this->checkoutStep = 'result';

        if ($this->lastCreatedGatewayMethodId !== null) {
            $this->startGatewayPayment();
        }

        Notification::make()
            ->title('Order berhasil dibuat')
            ->body($order->invoice_no.' · Total Rp '.number_format((float) $order->total, 2, ',', '.'))
            ->success()
            ->send();
    }

    public function lastCreatedOrder(): ?Order
    {
        if ($this->lastCreatedOrderId === null) {
            return null;
        }

        $branch = $this->currentBranch();

        return Order::query()
            ->where('tenant_id', $branch->tenant_id)
            ->where('branch_id', $branch->getKey())
            ->find($this->lastCreatedOrderId);
    }

    public function receiptUrl(Order $order): string
    {
        abort_unless(
            (int) $order->tenant_id === (int) $this->currentBranch()->tenant_id
            && (int) $order->branch_id === (int) $this->currentBranch()->getKey(),
            404,
        );

        return route('orders.receipt', $order);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Collection<int, OrderPackage>
     */
    public function productionPackages(Order $order): \Illuminate\Database\Eloquent\Collection
    {
        $this->receiptUrl($order);

        return $order->packages()
            ->whereHas('items')
            ->withCount('items')
            ->get();
    }

    public function whatsappUrl(Order $order): ?string
    {
        $this->receiptUrl($order);

        return OrderWhatsAppLink::messageUrl($order);
    }

    /**
     * Only active manual methods configured for this tenant and available at
     * the current outlet may be selected in the cashier's manual payment rows.
     *
     * @return array<int, string>
     */
    public function paymentMethods(): array
    {
        return $this->availablePaymentMethods()
            ->mapWithKeys(fn (TenantPaymentMethod $method): array => [
                (string) $method->getKey() => $method->name,
            ])
            ->all();
    }

    private function defaultPaymentMethodId(): ?string
    {
        $method = $this->availablePaymentMethods()->first();

        return $method ? (string) $method->getKey() : null;
    }

    /**
     * @return \Illuminate\Support\Collection<int, TenantPaymentMethod>
     */
    private function availablePaymentMethods(): \Illuminate\Support\Collection
    {
        $branch = $this->currentBranch();

        return TenantPaymentMethod::query()
            ->where('tenant_id', $branch->tenant_id)
            ->where('is_active', true)
            ->where('processing_type', 'manual')
            ->orderByRaw("CASE WHEN code = 'cash' THEN 0 ELSE 1 END")
            ->orderBy('name')
            ->get()
            ->filter(fn (TenantPaymentMethod $method): bool => $method->isAvailableAt($branch))
            ->values();
    }

    /** @return array<int, string> */
    /** @return \Illuminate\Support\Collection<int, BankAccount> */
    public function availableBankAccounts(): \Illuminate\Support\Collection
    {
        return BankAccount::query()
            ->where('tenant_id', $this->currentBranch()->tenant_id)
            ->where('is_active', true)
            ->with('account')
            ->orderBy('bank_name')
            ->get()
            ->filter(fn (BankAccount $bank): bool => $bank->account !== null
                && $bank->account->is_active
                && $bank->account->account_type === 'asset'
                && ! $bank->account->is_group
                && $bank->account->branch_id === null)
            ->values();
    }

    /**
     * Only active EDC machines configured for this tenant and outlet may be
     * selected for an EDC payment at this cashier.
     *
     * @return \Illuminate\Support\Collection<int, EdcMachine>
     */
    public function availableEdcMachines(): \Illuminate\Support\Collection
    {
        $branch = $this->currentBranch();

        return EdcMachine::query()
            ->where('tenant_id', $branch->tenant_id)
            ->where('branch_id', $branch->getKey())
            ->where('is_active', true)
            ->with('bankAccount')
            ->orderBy('terminal_name')
            ->get();
    }

    /**
     * Resolve the EDC machine chosen for a payment line. When the outlet has
     * an active machine the cashier must pick one of them, so the payment is
     * always recorded against the terminal that took the card; outlets with
     * no machine configured keep recording EDC payments without one.
     */
    private function resolveEdcMachineForLine(mixed $edcMachineId): ?string
    {
        $machines = $this->availableEdcMachines();

        if ($machines->isEmpty()) {
            return null;
        }

        $machine = $machines->first(
            fn (EdcMachine $machine): bool => (int) $machine->getKey() === (int) ($edcMachineId ?? 0),
        );

        if ($machine === null) {
            throw new DomainException('Pilih mesin EDC yang aktif di outlet ini.');
        }

        return (string) $machine->getKey();
    }

    public function pendingTransferSubmissions(Order $order): \Illuminate\Database\Eloquent\Collection
    {
        $this->receiptUrl($order);

        return TransferPaymentSubmission::query()
            ->where('tenant_id', $order->tenant_id)
            ->where('order_id', $order->getKey())
            ->whereIn('status', [
                TransferPaymentSubmission::STATUS_PENDING,
                TransferPaymentSubmission::STATUS_VERIFIED,
                TransferPaymentSubmission::STATUS_REJECTED,
            ])
            ->with('bankAccount')
            ->orderBy('submitted_at')
            ->get();
    }

    public function gatewayPaymentMethods(): array
    {
        return $this->availableGatewayPaymentMethods()
            ->mapWithKeys(fn (TenantPaymentMethod $method): array => [
                (string) $method->getKey() => $method->name,
            ])
            ->all();
    }

    private function defaultGatewayPaymentMethodId(): ?string
    {
        $method = $this->availableGatewayPaymentMethods()->first();

        return $method ? (string) $method->getKey() : null;
    }

    /** @return \Illuminate\Support\Collection<int, TenantPaymentMethod> */
    private function availableGatewayPaymentMethods(): \Illuminate\Support\Collection
    {
        $branch = $this->currentBranch();
        $configuration = TenantPaymentGatewayConfiguration::query()
            ->where('tenant_id', $branch->tenant_id)
            ->where('provider', TenantPaymentGatewayConfiguration::PROVIDER_MIDTRANS)
            ->where('is_active', true)
            ->first();

        if ($configuration === null || ! $configuration->isConfigured()) {
            return collect();
        }

        return TenantPaymentMethod::query()
            ->where('tenant_id', $branch->tenant_id)
            ->where('is_active', true)
            ->where('processing_type', 'gateway')
            ->where(function ($query): void {
                // Keep the built-in Midtrans method discoverable even if an
                // older tenant record has a stale category value.
                $query->where('category', 'gateway')->orWhere('code', 'midtrans');
            })
            ->orderBy('name')
            ->get()
            ->filter(fn (TenantPaymentMethod $method): bool => $method->isAvailableAt($branch))
            ->values();
    }

    public function gatewayPaymentAvailabilityMessage(): ?string
    {
        $branch = $this->currentBranch();
        $configuration = TenantPaymentGatewayConfiguration::query()
            ->where('tenant_id', $branch->tenant_id)
            ->where('provider', TenantPaymentGatewayConfiguration::PROVIDER_MIDTRANS)
            ->where('is_active', true)
            ->first();

        if ($configuration === null) {
            return 'Aktifkan environment Sandbox atau Production di Pengaturan Payment Gateway.';
        }

        if (! $configuration->isConfigured()) {
            return 'Credential Midtrans belum lengkap. Periksa Server Key, Client Key, dan Signature Secret Key.';
        }

        $method = TenantPaymentMethod::query()
            ->where('tenant_id', $branch->tenant_id)
            ->where('code', 'midtrans')
            ->first();

        if ($method === null) {
            return 'Metode QRIS (Midtrans) belum tersedia untuk tenant ini.';
        }

        if (! $method->is_active) {
            return 'Aktifkan QRIS (Midtrans) pada Pengaturan Metode Pembayaran.';
        }

        if ($method->processing_type !== 'gateway') {
            return 'Ubah Jenis Pemrosesan QRIS (Midtrans) menjadi Payment Gateway.';
        }

        if (! $method->isAvailableAt($branch)) {
            return 'QRIS (Midtrans) belum tersedia untuk outlet ini. Periksa pengaturan Ketersediaan Outlet.';
        }

        return null;
    }

    public function manualPaymentMethodForConfirmation(mixed $methodId): ?TenantPaymentMethod
    {
        if (! is_scalar($methodId) || ! is_numeric((string) $methodId)) {
            return null;
        }

        return $this->availablePaymentMethods()
            ->first(fn (TenantPaymentMethod $method): bool => (int) $method->getKey() === (int) $methodId);
    }

    public function selectedGatewayPaymentMethod(): ?TenantPaymentMethod
    {
        if ($this->gatewayPaymentMethodId === null) {
            return null;
        }

        return $this->availableGatewayPaymentMethods()
            ->first(fn (TenantPaymentMethod $method): bool => (int) $method->getKey() === (int) $this->gatewayPaymentMethodId);
    }

    private function resolvePaymentMethod(mixed $methodId): TenantPaymentMethod
    {
        if (! is_scalar($methodId) || ! is_numeric((string) $methodId)) {
            throw new DomainException('Pilih metode pembayaran yang tersedia.');
        }

        $method = $this->availablePaymentMethods()
            ->first(fn (TenantPaymentMethod $candidate): bool => (int) $candidate->getKey() === (int) $methodId);

        if ($method === null) {
            throw new DomainException('Metode pembayaran tidak tersedia di outlet ini.');
        }

        return $method;
    }

    private function resolveGatewayPaymentMethod(mixed $methodId): TenantPaymentMethod
    {
        if (! is_scalar($methodId) || ! is_numeric((string) $methodId)) {
            throw new DomainException('Pilih metode gateway yang tersedia.');
        }

        $method = $this->availableGatewayPaymentMethods()
            ->first(fn (TenantPaymentMethod $candidate): bool => (int) $candidate->getKey() === (int) $methodId);

        if ($method === null) {
            throw new DomainException('QRIS Midtrans tidak aktif, belum dikonfigurasi, atau tidak tersedia di outlet ini.');
        }

        return $method;
    }

    public function lastCreatedGatewayAttempt(): ?OrderGatewayPaymentAttempt
    {
        if ($this->lastCreatedOrderId === null) {
            return null;
        }

        $branch = $this->currentBranch();
        $query = OrderGatewayPaymentAttempt::query()
            ->where('tenant_id', $branch->tenant_id)
            ->where('branch_id', $branch->getKey())
            ->where('order_id', $this->lastCreatedOrderId);

        return $this->lastCreatedGatewayAttemptId !== null
            ? $query->find($this->lastCreatedGatewayAttemptId)
            : $query->latest('id')->first();
    }

    public function hasLegacyAmbiguousGatewayAttempts(): bool
    {
        $order = $this->lastCreatedOrder();

        if ($order === null) {
            return false;
        }

        $branch = $this->currentBranch();

        return OrderGatewayPaymentAttempt::query()
            ->where('tenant_id', $branch->tenant_id)
            ->where('branch_id', $branch->getKey())
            ->where('order_id', $order->getKey())
            ->where('status', OrderGatewayPaymentAttempt::STATUS_FAILED)
            ->where('failure_reason', 'QRIS transaction creation failed.')
            ->exists();
    }

    public function startGatewayPayment(): void
    {
        abort_unless(static::canAccess(), 403);

        $order = $this->lastCreatedOrder();
        abort_unless($order !== null && $this->lastCreatedGatewayMethodId !== null, 404);

        try {
            $method = $this->resolveGatewayPaymentMethod($this->lastCreatedGatewayMethodId);
            $result = app(TenantOrderMidtransPaymentService::class)->start(
                $order,
                $method,
                Auth::user(),
                $this->lastCreatedGatewayAmount,
            );

            $this->lastCreatedGatewayAttemptId = (int) $result['attempt']->getKey();
            $this->gatewayStartError = null;

            Notification::make()
                ->title('QRIS Midtrans berhasil dibuat')
                ->body('Tampilkan QR Code kepada pelanggan untuk dipindai.')
                ->success()
                ->send();
        } catch (\Throwable $exception) {
            report($exception);
            $this->gatewayStartError = 'QRIS belum berhasil dibuat. Order tetap tersimpan dan belum dianggap lunas. Silakan coba lagi atau gunakan metode pembayaran lain.';

            Notification::make()
                ->title('QRIS belum berhasil dibuat')
                ->body($this->gatewayStartError)
                ->danger()
                ->send();
        }
    }

    public function refreshOrderResult(): void
    {
        $order = $this->lastCreatedOrder();
        abort_unless($order !== null, 404);

        $branch = $this->currentBranch();
        $attempts = OrderGatewayPaymentAttempt::query()
            ->where('tenant_id', $branch->tenant_id)
            ->where('branch_id', $branch->getKey())
            ->where('order_id', $order->getKey())
            ->where(function ($query): void {
                $query->whereIn('status', [
                    OrderGatewayPaymentAttempt::STATUS_CREATING,
                    OrderGatewayPaymentAttempt::STATUS_PENDING,
                ])->orWhere(function ($legacyQuery): void {
                    $legacyQuery->where('status', OrderGatewayPaymentAttempt::STATUS_FAILED)
                        ->where('failure_reason', 'QRIS transaction creation failed.');
                });
            })
            ->orderBy('id')
            ->get();

        $hasRefreshFailure = false;

        foreach ($attempts as $attempt) {
            try {
                app(TenantOrderMidtransPaymentService::class)->refreshStatus($attempt, Auth::user());
            } catch (\Throwable $exception) {
                report($exception);
                $hasRefreshFailure = true;
            }
        }

        if ($hasRefreshFailure) {
            Notification::make()
                ->title('Sebagian status Midtrans belum dapat diperbarui')
                ->body('Periksa koneksi atau coba beberapa saat lagi. Status order hanya diubah berdasarkan verifikasi server Midtrans.')
                ->warning()
                ->send();
        }

        $order->refresh();
        $this->lastCreatedGatewayAttempt()?->refresh();
    }


    private function availableService(int $serviceId): Service
    {
        return Service::query()
            ->where('tenant_id', $this->currentBranch()->tenant_id)
            ->where('is_active', true)
            ->findOrFail($serviceId);
    }

    private function currentBranch(): Branch
    {
        $branch = Filament::getTenant();

        abort_unless($branch instanceof Branch, 404);

        return $branch;
    }
}
