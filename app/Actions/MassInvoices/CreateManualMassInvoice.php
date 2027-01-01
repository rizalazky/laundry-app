<?php

namespace App\Actions\MassInvoices;

use App\Models\Customer;
use App\Models\MassInvoice;
use App\Models\MassInvoiceItem;
use App\Models\Order;
use App\Models\Tenant;
use App\Models\User;
use Brick\Math\BigDecimal;
use DomainException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class CreateManualMassInvoice
{
    /**
     * Outstanding orders of one customer that may still be invoiced manually.
     *
     * @return Collection<int, Order>
     */
    public function eligibleOrders(User $actor, int $customerId): Collection
    {
        return Order::query()
            ->withoutGlobalScope('tenant')
            ->where('tenant_id', $actor->tenant_id)
            ->where('customer_id', $customerId)
            ->where('status', '!=', 'cancelled')
            ->whereIn('payment_status', ['unpaid', 'partial'])
            ->whereColumn('paid_amount', '<', 'total')
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('mass_invoice_items')
                    ->whereColumn('mass_invoice_items.order_id', 'orders.id');
            })
            ->orderBy('order_date')
            ->orderBy('id')
            ->get();
    }

    /**
     * Create one manual invoice from owner-selected outstanding orders of a
     * single customer. Eligibility mirrors GenerateMassInvoices: not
     * cancelled, unpaid/partial with a positive balance, and not already in
     * another mass invoice (unique order_id is the final duplicate guard).
     *
     * @param  list<int>  $orderIds
     */
    public function handle(User $actor, int $customerId, array $orderIds): MassInvoice
    {
        if (! Auth::hasUser() || (int) Auth::id() !== (int) $actor->getKey()) {
            throw new DomainException('Hanya owner tenant yang dapat membuat faktur manual.');
        }

        $actor = User::query()->find($actor->getKey());

        if ($actor === null
            || ! $actor->is_active
            || $actor->role !== 'tenant_owner'
            || $actor->tenant_id === null) {
            throw new DomainException('Hanya owner tenant yang dapat membuat faktur manual.');
        }

        $orderIds = array_values(array_unique(array_map('intval', $orderIds)));

        if ($orderIds === []) {
            throw new DomainException('Pilih minimal satu order untuk difakturkan.');
        }

        return DB::transaction(function () use ($actor, $customerId, $orderIds): MassInvoice {
            $customer = Customer::query()
                ->where('tenant_id', $actor->tenant_id)
                ->whereKey($customerId)
                ->first();

            if ($customer === null) {
                throw new DomainException('Pelanggan tidak ditemukan pada tenant ini.');
            }

            $orders = Order::query()
                ->withoutGlobalScope('tenant')
                ->where('tenant_id', $actor->tenant_id)
                ->where('customer_id', $customer->id)
                ->whereIn('id', $orderIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($orders->count() !== count($orderIds)) {
                throw new DomainException('Sebagian order terpilih tidak ditemukan untuk pelanggan ini.');
            }

            $alreadyInvoiced = MassInvoiceItem::query()
                ->withoutGlobalScope('tenant')
                ->whereIn('order_id', $orderIds)
                ->exists();

            if ($alreadyInvoiced) {
                throw new DomainException('Sebagian order terpilih sudah masuk faktur massal lain.');
            }

            $total = BigDecimal::zero()->toScale(2);

            foreach ($orders as $order) {
                $paymentStatus = $order->payment_status?->value ?? (string) $order->payment_status;
                $status = $order->status?->value ?? (string) $order->status;

                if ($status === 'cancelled'
                    || ! in_array($paymentStatus, ['unpaid', 'partial'], true)
                    || BigDecimal::of($order->balanceDue())->isLessThanOrEqualTo(0)) {
                    throw new DomainException('Order '.$order->invoice_no.' tidak dapat difakturkan karena sudah lunas atau dibatalkan.');
                }

                $total = $total->plus(BigDecimal::of($order->balanceDue()));
            }

            $tenant = Tenant::query()->find($actor->tenant_id);
            $runAt = Carbon::now($tenant?->getTimezone() ?? 'Asia/Jakarta');
            $orderDates = $orders->map(fn (Order $order): Carbon => Carbon::parse($order->order_date ?? $order->created_at));

            $invoice = MassInvoice::query()->create([
                'tenant_id' => $actor->tenant_id,
                'mass_invoice_schedule_id' => null,
                'customer_id' => $customer->id,
                'invoice_no' => 'PENDING',
                'billing_period_start' => $orderDates->min()->toDateString(),
                'billing_period_end' => $orderDates->max()->toDateString(),
                'total_amount' => (string) $total,
                'status' => 'issued',
                'trigger_type' => 'manual',
                'generated_at' => $runAt,
                'triggered_by' => $actor->getKey(),
            ]);

            $invoice->forceFill([
                'invoice_no' => 'FMI-'.$runAt->format('Ymd').'-'.str_pad((string) $invoice->id, 6, '0', STR_PAD_LEFT),
            ])->save();

            foreach ($orders as $order) {
                MassInvoiceItem::query()->create([
                    'tenant_id' => $actor->tenant_id,
                    'mass_invoice_id' => $invoice->id,
                    'order_id' => $order->id,
                    'balance_snapshot' => $order->balanceDue(),
                ]);
            }

            return $invoice;
        });
    }
}
