<?php

namespace Tests\Feature;

use App\Actions\Orders\CreateOrder;
use App\Enums\OrderStatus;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CustomerOrderTrackingTest extends TestCase
{
    use RefreshDatabase;

    public function test_order_tracking_page_shows_only_customer_safe_order_information(): void
    {
        $tenant = Tenant::factory()->create(['name' => 'Laundry Bersih']);
        $branch = Branch::factory()->for($tenant)->create(['name' => 'Cabang Pusat']);
        $customer = Customer::factory()->for($tenant)->create([
            'name' => 'Nama Rahasia',
            'phone' => '081234567890',
        ]);
        $service = Service::factory()->for($tenant)->create(['name' => 'Cuci Kiloan']);
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $order = app(CreateOrder::class)->handle(
            branch: $branch,
            user: $owner,
            customerId: $customer->id,
            items: [['service_id' => $service->id, 'quantity' => 2]],
            notes: 'Catatan internal rahasia',
        );

        $this->get(route('customer.orders.track', ['token' => $order->tracking_token]))
            ->assertOk()
            ->assertSee('Laundry Bersih')
            ->assertSee('Cabang Pusat')
            ->assertSee($order->invoice_no)
            ->assertSee(OrderStatus::Received->label())
            ->assertDontSee('Nama Rahasia')
            ->assertDontSee('081234567890')
            ->assertDontSee('Catatan internal rahasia')
            ->assertDontSee('Rp ');

    }

    public function test_invalid_expired_and_revoked_tracking_tokens_return_not_found(): void
    {
        $order = Order::factory()->create();

        $this->get(route('customer.orders.track', ['token' => str_repeat('x', 64)]))
            ->assertNotFound();

        $expiredToken = $order->tracking_token;
        $order->forceFill(['tracking_expires_at' => now()->subMinute()])->save();

        $this->get(route('customer.orders.track', ['token' => $expiredToken]))
            ->assertNotFound();

        $order->forceFill(['tracking_expires_at' => null])->save();
        $order->revokeTracking();

        $this->get(route('customer.orders.track', ['token' => $expiredToken]))
            ->assertNotFound();
    }

    public function test_inactive_tenant_tracking_links_return_not_found(): void
    {
        $order = Order::factory()->create();
        $token = $order->tracking_token;
        $order->tenant()->update(['is_active' => false]);

        $this->get(route('customer.orders.track', ['token' => $token]))
            ->assertNotFound();
    }

    public function test_tracking_tokens_are_unique_and_receipt_contains_the_public_tracking_url(): void
    {
        $first = Order::factory()->create();
        $second = Order::factory()->create();

        $this->assertNotSame($first->tracking_token, $second->tracking_token);
        $this->assertSame(hash('sha256', $first->tracking_token), $first->tracking_token_hash);

        $owner = User::factory()->for($first->tenant)->withRole('tenant_owner')->create();
        $this->actingAs($owner)
            ->get(route('orders.receipt', $first))
            ->assertOk()
            ->assertSee(route('customer.orders.track', ['token' => $first->tracking_token]), false);
    }
}
