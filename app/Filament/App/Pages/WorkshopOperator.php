<?php

namespace App\Filament\App\Pages;

use App\Actions\Orders\AssignOrderItemStageWorker;
use App\Enums\OrderStatus;
use App\Models\Branch;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemStageAssignment;
use App\Models\ProductionLog;
use App\Models\User;
use DomainException;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use UnitEnum;
use BackedEnum;

class WorkshopOperator extends Page implements HasSchemas
{
    use InteractsWithSchemas;

    protected string $view = 'filament.app.pages.workshop-operator';

    protected static ?string $slug = 'workshop-operator';

    protected static ?string $title = 'Workshop Order';

    protected static ?string $navigationLabel = 'Workshop Order';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-qr-code';

    protected static string|UnitEnum|null $navigationGroup = 'Operasional';

    protected static ?int $navigationSort = 15;

    public string $barcode = '';

    public string $selectedStatus = 'all';

    public ?int $selectedOrderId = null;

    public ?int $workerId = null;

    public string $machineCode = '';

    public array $noteData = ['note' => ''];

    /** @var array<int, int|string|null> */
    public array $itemWorkerIds = [];

    protected function getForms(): array
    {
        return ['noteForm'];
    }

    public function noteForm(Schema $schema): Schema
    {
        return $schema
            ->components([
                Textarea::make('note')
                    ->label('Catatan (opsional)')
                    ->placeholder('Tambahkan catatan tahap produksi...')
                    ->rows(2)
                    ->maxLength(500),
            ])
            ->statePath('noteData');
    }

    public static function canAccess(): bool
    {
        $authenticatedUserId = Auth::id();
        $user = $authenticatedUserId === null
            ? null
            : User::query()->find($authenticatedUserId);

        return $user instanceof User
            && $user->is_active
            && $user->tenant_id !== null
            && in_array($user->role, ['operator', 'cashier', 'branch_manager'], true)
            && $user->hasPermissionTo('workshop.queue.view');

    }

    public static function canUpdateQueue(): bool
    {
        $user = Auth::id() === null ? null : User::query()->find(Auth::id());

        return $user instanceof User
            && $user->is_active
            && $user->tenant_id !== null
            && in_array($user->role, ['operator', 'cashier', 'branch_manager'], true)
            && $user->hasPermissionTo('workshop.queue.update');
    }

    public static function canAssignWorkers(): bool
    {
        $user = Auth::id() === null ? null : User::query()->find(Auth::id());

        return static::canUpdateQueue()
            && $user instanceof User
            && in_array($user->role, ['operator', 'branch_manager'], true);
    }

    private function assertCanUpdateQueue(): void
    {
        abort_unless(static::canUpdateQueue(), 403);
    }

    private function assertCanAssignWorkers(): void
    {
        abort_unless(static::canAssignWorkers(), 403);
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        if (Auth::user()->role === 'operator') {
            $this->workerId = (int) Auth::id();
        }

        $this->noteForm->fill();
    }

    /**
     * Re-check page access on every subsequent Livewire request.
     *
     * The initial Filament page check does not protect a component that
     * remains mounted after the user's role, active state, or permissions
     * have changed.
     */
    public function hydrate(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public function scanOrder(): void
    {
        $this->validate([
            'barcode' => ['required', 'string', 'max:100'],
        ]);

        $invoiceNumber = trim($this->barcode);

        $order = $this->ordersForCurrentLocation()
            ->where('invoice_no', $invoiceNumber)
            ->first();

        if ($order === null) {
            Notification::make()
                ->title('Nota tidak ditemukan')
                ->body('Pastikan order memang ditugaskan ke workshop ini.')
                ->danger()
                ->send();

            return;
        }

        $this->selectOrder((int) $order->getKey());
        $this->barcode = '';

        Notification::make()
            ->title('Order ditemukan')
            ->body($order->invoice_no)
            ->success()
            ->send();
    }

    public function selectOrder(int $orderId): void
    {
        $order = $this->ordersForCurrentLocation()->findOrFail($orderId);

        $this->selectedOrderId = (int) $order->getKey();

        if (Auth::user()->role === 'operator') {
            $this->workerId = (int) Auth::id();
        }
    }

    public function changeStage(string $status): void
    {
        $this->assertCanUpdateQueue();

        $order = $this->selectedOrder();

        abort_if($order === null, 404);

        $targetStatus = OrderStatus::tryFrom($status);

        if ($targetStatus === null || ! in_array($targetStatus, $this->availableTransitions($order), true)) {
            throw ValidationException::withMessages([
                'status' => 'Perubahan tahap produksi tidak valid.',
            ]);
        }

        $this->validate([
            'workerId' => ['nullable', 'integer'],
            'machineCode' => ['nullable', 'string', 'max:50'],
            'noteData.note' => ['nullable', 'string', 'max:500'],
        ]);

        $actor = Auth::user();
        $workerId = $actor->role === 'operator'
            ? (int) $actor->getKey()
            : (static::canAssignWorkers() ? $this->workerId : null);

        try {
            $result = app(\App\Actions\Orders\ChangeOrderItemsStatus::class)->handle(
                order: $order,
                to: $targetStatus,
                user: $actor,
                note: filled($this->noteData['note'] ?? null) ? $this->noteData['note'] : null,
                workerId: $workerId,
                machineCode: filled($this->machineCode) ? $this->machineCode : null,
            );
        } catch (DomainException $exception) {
            Notification::make()
                ->title('Tahap tidak dapat diperbarui')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        $this->noteForm->fill(['note' => '']);
        $this->machineCode = '';

        $skippedSummary = collect($result['skipped'])
            ->map(fn (array $item): string => $item['service_name'].': '.$item['reason'])
            ->implode(' ');

        Notification::make()
            ->title($result['updated'] > 0 ? 'Tahap produksi diperbarui' : 'Tidak ada item yang berubah')
            ->body(trim($result['updated'].' item diperbarui; '.count($result['skipped']).' item dilewati. Status order: '.$result['order_status']->label().'. '.$skippedSummary))
            ->color($result['updated'] > 0 ? 'success' : 'warning')
            ->send();
    }


    public function changeItemStage(int $itemId, string $status): void
    {
        $this->assertCanUpdateQueue();

        $order = $this->selectedOrder();

        abort_if($order === null, 404);

        $item = $order->items->firstWhere('id', $itemId);
        abort_if($item === null, 404);

        $targetStatus = OrderStatus::tryFrom($status);

        if ($targetStatus === null || ! in_array($targetStatus, $this->availableItemTransitions($item), true)) {
            throw ValidationException::withMessages([
                'status' => 'Perubahan tahap item tidak valid.',
            ]);
        }

        $this->validate([
            'workerId' => ['nullable', 'integer'],
            'machineCode' => ['nullable', 'string', 'max:50'],
            'noteData.note' => ['nullable', 'string', 'max:500'],
        ]);

        $actor = Auth::user();
        $workerId = $actor->role === 'operator'
            ? (int) $actor->getKey()
            : (static::canAssignWorkers() ? $this->workerId : null);

        try {
            $result = app(\App\Actions\Orders\ChangeOrderItemsStatus::class)->handle(
                order: $order,
                to: $targetStatus,
                user: $actor,
                itemId: $itemId,
                note: filled($this->noteData['note'] ?? null) ? $this->noteData['note'] : null,
                workerId: $workerId,
                machineCode: filled($this->machineCode) ? $this->machineCode : null,
            );
        } catch (DomainException $exception) {
            Notification::make()
                ->title('Tahap item tidak dapat diperbarui')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        $this->noteForm->fill(['note' => '']);
        $this->machineCode = '';

        Notification::make()
            ->title('Progres item diperbarui')
            ->body($result['updated'].' item diperbarui. Status order: '.$result['order_status']->label().'.')
            ->success()
            ->send();
    }

    /**
     * @return list<OrderStatus>
     */
    public function availableItemTransitions(OrderItem $item): array
    {
        if (! static::canUpdateQueue()) {
            return [];
        }

        $current = $item->progress?->status ?? OrderStatus::Received;
        $role = Auth::user()->role;

        $allItemsReady = OrderItem::query()->withoutGlobalScopes()
            ->where('order_id', $item->order_id)
            ->with('progress')
            ->get()
            ->every(fn (OrderItem $orderItem): bool => in_array(
                $orderItem->progress?->status ?? OrderStatus::Received,
                [OrderStatus::Ready, OrderStatus::Completed],
                true,
            ));

        return array_values(array_filter(
            OrderStatus::cases(),
            fn (OrderStatus $status): bool => $status !== OrderStatus::Cancelled
                && ($status !== OrderStatus::Completed || $allItemsReady)
                && $current->canMoveTo($status)
                && $status->canBeSetByRole($role),
        ));
    }


    public function assignItemWorker(int $itemId): void
    {
        $this->assertCanAssignWorkers();

        $order = $this->selectedOrder();

        abort_if($order === null, 404);

        $item = $order->items->firstWhere('id', $itemId);
        abort_if($item === null, 404);

        $stage = $item->progress?->status;

        if (! in_array($stage, [
            OrderStatus::Washing,
            OrderStatus::Drying,
            OrderStatus::Ironing,
            OrderStatus::Packing,
        ], true)) {
            throw ValidationException::withMessages([
                'itemWorkerIds.'.$itemId => 'Item belum berada pada tahap yang dapat diberi petugas.',
            ]);
        }

        $this->validate([
            'itemWorkerIds.'.$itemId => ['required', 'integer', 'min:1'],
            'noteData.note' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $assignment = app(AssignOrderItemStageWorker::class)->handle(
                order: $order,
                itemId: $itemId,
                stage: $stage,
                workerId: (int) $this->itemWorkerIds[$itemId],
                user: Auth::user(),
                note: filled($this->noteData['note'] ?? null) ? $this->noteData['note'] : null,
            );
        } catch (DomainException $exception) {
            Notification::make()
                ->title('Penugasan tidak dapat disimpan')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        $this->noteForm->fill(['note' => '']);

        Notification::make()
            ->title('Petugas item ditetapkan')
            ->body($assignment->worker_name_snapshot.' ditugaskan pada tahap '.$stage->label().'.')
            ->success()
            ->send();
    }


    public function stageLabel(string $stage): string
    {
        return OrderStatus::tryFrom($stage)?->label() ?? $stage;
    }

    public function activeStageAssignment(OrderItem $item): ?OrderItemStageAssignment
    {
        $stage = $item->progress?->status?->value;

        if ($stage === null) {
            return null;
        }

        return $item->stageAssignments
            ->first(fn (OrderItemStageAssignment $assignment): bool => $assignment->stage === $stage
                && $assignment->finished_at === null);
    }

    /**
     * @return array<string, string>
     */
    public function queueStatusOptions(): array
    {
        return [
            'all' => 'Semua',
            OrderStatus::Received->value => OrderStatus::Received->label(),
            OrderStatus::Washing->value => OrderStatus::Washing->label(),
            OrderStatus::Drying->value => OrderStatus::Drying->label(),
            OrderStatus::Ironing->value => OrderStatus::Ironing->label(),
            OrderStatus::Packing->value => OrderStatus::Packing->label(),
            OrderStatus::Ready->value => OrderStatus::Ready->label(),
        ];
    }

    /**
     * @return array<string, int>
     */
    public function queueCounts(): array
    {
        $counts = $this->ordersForCurrentLocation()
            ->whereIn('status', array_keys($this->queueStatusOptions()))
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $result = ['all' => (int) $counts->sum()];

        foreach (array_keys($this->queueStatusOptions()) as $status) {
            if ($status !== 'all') {
                $result[$status] = (int) ($counts[$status] ?? 0);
            }
        }

        return $result;
    }

    /**
     * @return \Illuminate\Support\Collection<int, Order>
     */
    public function queueOrders(): \Illuminate\Support\Collection
    {
        $query = $this->ordersForCurrentLocation()
            ->with([
                'customer',
                'items' => fn ($query) => $query->withoutGlobalScopes()->with('progress'),
                'productionLogs',
            ])
            ->whereIn('status', array_keys(array_filter(
                $this->queueStatusOptions(),
                fn (string $key): bool => $key !== 'all',
                ARRAY_FILTER_USE_KEY,
            )));

        if ($this->selectedStatus !== 'all' && array_key_exists($this->selectedStatus, $this->queueStatusOptions())) {
            $query->where('status', $this->selectedStatus);
        }

        return $query
            ->orderBy('due_at')
            ->orderBy('order_date')
            ->limit(100)
            ->get();
    }

    public function selectedOrder(): ?Order
    {
        if ($this->selectedOrderId === null) {
            return null;
        }

        return $this->ordersForCurrentLocation()
            ->with([
                'customer',
                'items' => fn ($query) => $query->withoutGlobalScopes()->with(['progress', 'stageAssignments']),
                'productionLogs.worker',
            ])
            ->find($this->selectedOrderId);
    }

    /**
     * @return array<int, User>
     */
    public function workerOptions(): array
    {
        if (! static::canAssignWorkers()) {
            return [];
        }

        $branch = $this->currentBranch();

        $query = User::query()
            ->where('tenant_id', $branch->tenant_id)
            ->where('role', 'operator')
            ->where('is_active', true)
            ->whereHas('branches', fn (Builder $query): Builder => $query->whereKey($branch->getKey()));

        if (Auth::user()->role === 'operator') {
            $query->whereKey(Auth::id());
        }

        return $query->orderBy('name')->get(['id', 'name'])->all();
    }

    /**
     * @return list<OrderStatus>
     */
    public function availableTransitions(Order $order): array
    {
        if (! static::canUpdateQueue()) {
            return [];
        }

        $role = Auth::user()->role;

        return array_values(array_filter(
            OrderStatus::cases(),
            fn (OrderStatus $status): bool => $status !== OrderStatus::Cancelled
                && $order->status->canMoveTo($status)
                && $status->canBeSetByRole($role),
        ));
    }

    public function activeProductionLog(Order $order): ?ProductionLog
    {
        return $order->productionLogs
            ->whereNull('order_item_id')
            ->whereNull('finished_at')
            ->sortByDesc('started_at')
            ->first();
    }

    public function formatElapsedTime(ProductionLog $log): string
    {
        $seconds = max(0, (int) $log->started_at->diffInSeconds(now()));
        $hours = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        $remainingSeconds = $seconds % 60;

        return sprintf('%02d:%02d:%02d', $hours, $minutes, $remainingSeconds);
    }

    public function currentBranchName(): string
    {
        return $this->currentBranch()->name;
    }

    private function currentBranch(): Branch
    {
        $branch = Filament::getTenant();

        abort_unless(
            $branch instanceof Branch
                && Auth::user()?->canAccessTenant($branch),
            404,
        );

        return $branch;
    }

    private function ordersForCurrentLocation(): Builder
    {
        $branch = $this->currentBranch();

        $query = Order::query()
            ->withoutGlobalScopes()
            ->where('tenant_id', $branch->tenant_id);

        if ($branch->is_workshop) {
            return $query->where('workshop_id', $branch->getKey());
        }

        return $query->where('branch_id', $branch->getKey())->whereNull('workshop_id');;
    }
}
