<?php

namespace App\Actions\Orders;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\User;
use DomainException;

class CompleteOrderHandover
{
    public function __construct(
        private OrderActionAuthorization $authorization,
    ) {}

    /**
     * @return array{
     *   updated: int,
     *   skipped: list<array{item_id: int, service_name: string, reason: string}>,
     *   order_status: OrderStatus,
     *   aggregate_changed: bool
     * }
     *
     * @throws DomainException
     */
    public function handle(Order $order, User $user): array
    {
        $authorizedOrder = $this->authorization->authorizeOrder(
            $user,
            $order,
            ['tenant_owner', 'branch_manager', 'cashier'],
        );

        $actor = User::query()->find($user->getKey());

        if ($actor === null || ! $actor->hasPermissionTo('orders.handover')) {
            throw new DomainException('Anda tidak memiliki izin untuk menyerahkan pesanan kepada pelanggan.');
        }

        return app(ChangeOrderItemsStatus::class)->handle(
            order: $authorizedOrder,
            to: OrderStatus::Completed,
            user: $actor,
            note: 'Pesanan diserahkan kepada pelanggan.',
        );
    }
}
