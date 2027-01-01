<?php

namespace App\Policies;

use App\Models\Order;
use App\Models\User;

class OrderPolicy
{
    private const OPERATIONAL_ROLES = ['branch_manager', 'cashier', 'operator'];

    private const CASHIER_ROLES = ['branch_manager', 'cashier'];

    public function viewAny(User $user): bool
    {
        return $this->isActiveTenantOwner($user)
            || ($this->isOperationalUser($user, self::OPERATIONAL_ROLES)
                && $user->hasPermissionTo('orders.view'));
    }

    public function view(User $user, Order $order): bool
    {
        return $this->canAccessOrder($user, $order);
    }

    public function create(User $user): bool
    {
        return $this->isOperationalUser($user, self::CASHIER_ROLES)
            && $user->hasPermissionTo('orders.create');
    }

    public function update(User $user, Order $order): bool
    {
        return false;
    }

    public function delete(User $user, Order $order): bool
    {
        return false;
    }

    public function restore(User $user, Order $order): bool
    {
        return false;
    }

    public function forceDelete(User $user, Order $order): bool
    {
        return false;
    }

    /**
     * Correcting service/quantity before production starts (UAT-052).
     * The production-stage guard itself lives in UpdateOrderItems so a
     * stale page cannot bypass it.
     */
    public function editItems(User $user, Order $order): bool
    {
        return $this->canAccessOrder($user, $order)
            && in_array($user->role, ['tenant_owner', 'branch_manager', 'cashier'], true)
            && $user->hasPermissionTo('orders.update');
    }

    public function changeStatus(User $user, Order $order): bool
    {
        return $this->canAccessOrder($user, $order)
            && in_array($user->role, ['branch_manager', 'operator'], true)
            && $user->hasPermissionTo('orders.update');
    }

    public function completeHandover(User $user, Order $order): bool
    {
        return $this->canAccessOrder($user, $order)
            && in_array($user->role, self::CASHIER_ROLES, true)
            && $user->hasPermissionTo('orders.handover');
    }

    public function recordPayment(User $user, Order $order): bool
    {
        return $this->canAccessOrder($user, $order)
            && in_array($user->role, self::CASHIER_ROLES, true)
            && $user->hasPermissionTo('orders.payment');
    }

    public function refund(User $user, Order $order): bool
    {
        return $this->canAccessOrder($user, $order)
            && $user->role === 'branch_manager'
            && $user->hasPermissionTo('orders.refund');
    }

    public function cancel(User $user, Order $order): bool
    {
        return $this->canAccessOrder($user, $order)
            && $user->role === 'branch_manager'
            && $user->hasPermissionTo('orders.cancel');
    }

    private function isActiveTenantOwner(User $user): bool
    {
        return $user->is_active
            && $user->tenant_id !== null
            && $user->role === 'tenant_owner'
            && $user->hasPermissionTo('orders.view');
    }

    /**
     * @param  list<string>  $roles
     */
    private function isOperationalUser(User $user, array $roles): bool
    {
        return $user->is_active
            && $user->tenant_id !== null
            && in_array($user->role, $roles, true);
    }

    private function canAccessOrder(User $user, Order $order): bool
    {
        if ((int) $user->tenant_id !== (int) $order->tenant_id || ! $user->is_active) {
            return false;
        }

        if ($user->role === 'tenant_owner') {
            return $this->isActiveTenantOwner($user)
                && $order->branch !== null
                && (int) $order->branch->tenant_id === (int) $user->tenant_id;
        }

        return $this->isOperationalUser($user, self::OPERATIONAL_ROLES)
            && $user->canAccessTenant($order->branch)
            && $user->hasPermissionTo('orders.view');
    }
}
