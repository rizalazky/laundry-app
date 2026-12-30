<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Filament\App\Resources\Orders\Pages\ViewOrder;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Permission;
use App\Models\RolePermission;
use App\Models\Tenant;
use App\Models\User;
use App\Support\OrderWhatsAppLink;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class OrderWhatsAppReadyPickupTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create(['name' => 'Laundry Berkah']);
        $this->branch = Branch::factory()->for($this->tenant)->create(['name' => 'Outlet Pusat']);
    }

    private function makeOrder(array $attributes = [], ?string $phone = '081200000010', bool $uniquePhone = false): Order
    {
        $customer = Customer::factory()->for($this->tenant)->create([
            'name' => 'Budi Santoso',
            'phone' => $uniquePhone ? '0812'.fake()->unique()->numerify('########') : $phone,
        ]);

        return Order::factory()->for($this->branch)->create([
            'customer_id' => $customer->id,
            'invoice_no' => 'MAIN-261230-0001',
            'status' => OrderStatus::Ready,
            'total' => 24500,
            'paid_amount' => 10000,
            ...$attributes,
        ]);
    }

    private function staff(string $role): User
    {
        $user = User::factory()->for($this->tenant)->withRole($role)->create();
        $user->branches()->attach($this->branch);

        $permission = Permission::query()->firstOrCreate(
            ['slug' => 'orders.view'],
            ['name' => 'orders.view', 'group' => 'Pesanan'],
        );
        RolePermission::query()->firstOrCreate([
            'tenant_id' => $this->tenant->id,
            'role' => $role,
            'permission_id' => $permission->id,
        ]);

        $this->actingAs($user);
        Filament::setCurrentPanel('app');
        Filament::setTenant($this->branch);

        return $user;
    }

    public function test_ready_pickup_whatsapp_url_contains_invoice_balance_and_tracking_link(): void
    {
        $order = $this->makeOrder();

        $url = OrderWhatsAppLink::readyForPickupUrl($order);

        $this->assertNotNull($url);
        $this->assertStringStartsWith('https://wa.me/6281200000010?text=', $url);

        $message = rawurldecode(parse_url($url, PHP_URL_QUERY) ? substr(strstr($url, '?text='), 6) : '');

        // Same template as the POS receipt message.
        $this->assertStringContainsString('FAKTUR ELEKTRONIK TRANSAKSI REGULER', $message);
        $this->assertStringContainsString('Laundry Berkah', $message);
        $this->assertStringContainsString('Outlet Pusat', $message);
        $this->assertStringContainsString("Nomor Nota :\nMAIN-261230-0001", $message);
        $this->assertStringContainsString("Pelanggan Yth :\nBudi Santoso", $message);
        $this->assertStringContainsString('Status pesanan: Siap Diambil', $message);
        $this->assertStringContainsString('Sisa tagihan : Rp 14.500', $message);
        $this->assertStringContainsString('/track/'.$order->tracking_token, $message);
    }

    public function test_ready_pickup_whatsapp_url_says_paid_when_settled(): void
    {
        $order = $this->makeOrder(['paid_amount' => 24500, 'payment_status' => PaymentStatus::Paid]);

        $message = rawurldecode(substr(strstr((string) OrderWhatsAppLink::readyForPickupUrl($order), '?text='), 6));

        $this->assertStringContainsString('Status: Lunas', $message);
        $this->assertStringContainsString('Sisa tagihan : Rp 0', $message);
    }

    public function test_whatsapp_message_says_paid_when_balance_is_zero_even_if_cached_status_is_stale(): void
    {
        // UAT-047: a settled order (balance Rp0) must never say "Belum lunas",
        // even when the cached payment_status column lags behind paid_amount.
        $order = $this->makeOrder(['paid_amount' => 24500, 'payment_status' => PaymentStatus::Partial]);

        $message = rawurldecode(substr(strstr((string) OrderWhatsAppLink::readyForPickupUrl($order), '?text='), 6));

        $this->assertStringContainsString('Sisa tagihan : Rp 0', $message);
        $this->assertStringContainsString('Status: Lunas', $message);
        $this->assertStringNotContainsString('Belum lunas', $message);
    }

    public function test_ready_pickup_whatsapp_url_hidden_for_other_statuses_and_invalid_phone(): void
    {
        $this->assertNull(OrderWhatsAppLink::readyForPickupUrl(
            $this->makeOrder(['status' => OrderStatus::Received, 'invoice_no' => 'MAIN-1'], uniquePhone: true)
        ));
        $this->assertNull(OrderWhatsAppLink::readyForPickupUrl(
            $this->makeOrder(['invoice_no' => 'MAIN-2'], phone: null)
        ));
        $this->assertNull(OrderWhatsAppLink::readyForPickupUrl(
            $this->makeOrder(['invoice_no' => 'MAIN-3'], phone: '123')
        ));
    }

    public function test_cashier_sees_whatsapp_ready_pickup_action_only_when_ready(): void
    {
        $this->staff('cashier');
        $ready = $this->makeOrder();
        $received = $this->makeOrder(['status' => OrderStatus::Received, 'invoice_no' => 'MAIN-9'], uniquePhone: true);

        Livewire::test(ViewOrder::class, ['record' => $ready->getRouteKey()])
            ->assertActionVisible('whatsappReadyForPickup');

        Livewire::test(ViewOrder::class, ['record' => $received->getRouteKey()])
            ->assertActionHidden('whatsappReadyForPickup');
    }

    public function test_operator_does_not_see_whatsapp_ready_pickup_action(): void
    {
        $this->staff('operator');
        $ready = $this->makeOrder();

        // Operators work from the workshop queue; the ready-for-pickup
        // WhatsApp action is a cashier action and must never surface for
        // them (the page itself may also be forbidden for the role).
        $page = Livewire::test(ViewOrder::class, ['record' => $ready->getRouteKey()]);

        if ($page->instance() === null) {
            $page->assertForbidden();
        } else {
            $page->assertActionHidden('whatsappReadyForPickup');
        }
    }
}
