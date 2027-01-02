<?php

namespace Tests\Feature;

use App\Enums\PaymentMethod;
use App\Enums\ServiceUnit;
use App\Filament\App\Pages\PointOfSale;
use App\Models\BankAccount;
use App\Models\Branch;
use App\Models\ChartOfAccount;
use App\Models\BranchServicePrice;
use App\Models\Customer;
use App\Models\CustomerMembership;
use App\Models\MemberTier;
use App\Models\Order;
use App\Models\OrderItemPhoto;
use App\Models\OrderGatewayPaymentAttempt;
use App\Models\Payment;
use App\Models\Permission;
use App\Models\Promo;
use App\Models\RolePermission;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\TenantPaymentMethod;
use App\Models\TenantPaymentGatewayConfiguration;
use App\Models\User;
use App\Models\Voucher;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\UploadedFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use App\Actions\Orders\RecordPayment;
use App\Actions\Orders\ManageOrderPackages;
use DomainException;
use Tests\TestCase;

class PointOfSaleTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Branch $branch;

    private Customer $customer;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create(['max_branches' => 3]);
        $this->branch = Branch::factory()->for($this->tenant)->create(['code' => 'POS-01']);
        $this->customer = Customer::factory()->for($this->tenant)->create(['name' => 'Budi Santoso', 'phone' => '081234567890']);
        $this->service = Service::factory()->for($this->tenant)->create([
            'name' => 'Cuci Kiloan',
            'unit' => ServiceUnit::Kilogram,
            'price' => 7000,
        ]);
    }

    private function cashier(?Branch $branch = null): User
    {
        $user = User::factory()->for($this->tenant)->withRole('cashier')->create();
        $user->branches()->attach($branch ?? $this->branch);

        foreach (['orders.view', 'orders.create', 'orders.payment'] as $slug) {
            $permission = Permission::query()->firstOrCreate(
                ['slug' => $slug],
                ['name' => $slug, 'group' => 'Pesanan'],
            );

            RolePermission::query()->firstOrCreate([
                'tenant_id' => $this->tenant->id,
                'role' => 'cashier',
                'permission_id' => $permission->id,
            ]);
        }

        return $user;
    }

    private function actAsCashier(?Branch $branch = null): User
    {
        $user = $this->cashier($branch);
        $this->actingAs($user);
        Filament::setCurrentPanel('app');
        Filament::setTenant($branch ?? $this->branch);

        return $user;
    }

    private function createBankAccount(
        string $bankName = 'BCA',
        string $accountNumber = '1234567890',
        string $holderName = 'Laundry Owner',
    ): BankAccount {
        $coa = ChartOfAccount::query()->create([
            'tenant_id' => $this->tenant->getKey(),
            'code' => '1050',
            'name' => 'Bank '.$bankName,
            'account_type' => 'asset',
            'is_group' => false,
            'is_system' => false,
            'is_active' => true,
        ]);

        return BankAccount::query()->create([
            'tenant_id' => $this->tenant->getKey(),
            'coa_id' => $coa->getKey(),
            'bank_name' => $bankName,
            'account_number' => $accountNumber,
            'holder_name' => $holderName,
            'is_active' => true,
        ]);
    }

    private function paymentMethod(string $code): TenantPaymentMethod
    {
        return TenantPaymentMethod::query()
            ->where('tenant_id', $this->tenant->getKey())
            ->where('code', $code)
            ->firstOrFail();
    }

    public function test_clearing_customer_resets_customer_selection(): void
    {
        $this->actAsCashier();

        // Direct POS point redemption was removed in favour of the
        // Tukar Poin menu, so clearing the customer only resets the
        // customer selection and returns to the customer stage.
        Livewire::test(PointOfSale::class)
            ->set('customerId', $this->customer->id)
            ->call('clearCustomer')
            ->assertSet('customerId', null)
            ->assertSet('checkoutStep', 'customer');
    }

    public function test_pos_empty_checkout_names_what_is_missing_instead_of_silently_disabling(): void
    {
        $this->actAsCashier();

        // UAT-043 / SC-138: the cashier must be told what is missing
        // (customer first, then a service), not left with a silently
        // disabled checkout button, and no empty order may be created.
        Livewire::test(PointOfSale::class)
            ->assertSet('checkoutStep', 'customer')
            ->assertDontSee('Cuci Kiloan')
            ->call('selectCustomer', $this->customer->id)
            ->assertSet('checkoutStep', 'cart')
            ->assertSee('Tambahkan minimal satu layanan untuk melanjutkan checkout.')
            ->call('continueToSummary')
            ->assertSet('checkoutStep', 'cart')
            ->assertNotified('Keranjang masih kosong')
            ->call('addToCart', $this->service->id)
            ->call('adjustServiceQuantity', $this->service->id, -1)
            ->assertSet('cart', [])
            ->assertSee('Tambahkan minimal satu layanan untuk melanjutkan checkout.')
            ->call('continueToSummary')
            ->assertSet('checkoutStep', 'cart')
            ->assertNotified('Keranjang masih kosong');

        $this->assertSame(0, Order::query()->count());
    }

    public function test_pos_checkout_uses_dedicated_stages_and_preserves_order_state_between_them(): void
    {
        $this->actAsCashier();

        $page = Livewire::test(PointOfSale::class)
            ->assertSet('checkoutStep', 'customer')
            ->call('selectCustomer', $this->customer->id)
            ->assertSet('checkoutStep', 'cart')
            ->call('addToCart', $this->service->id)
            ->call('continueToSummary')
            ->assertSet('checkoutStep', 'summary')
            ->assertSee('Ringkasan order')
            ->call('continueToPayment')
            ->assertSet('checkoutStep', 'payment')
            ->assertSet('paymentModalOpen', true)
            ->assertSee('Pilihan pembayaran')
            ->call('continueToConfirmation')
            ->assertSet('checkoutStep', 'confirmation')
            ->assertSee('Konfirmasi order')
            ->assertSet('customerId', $this->customer->id)
            ->assertSet('cart', fn (array $cart): bool => count($cart) === 1)
            ->call('createOrder')
            ->assertHasNoErrors()
            ->assertSet('checkoutStep', 'result')
            ->assertSee('Order berhasil dibuat');

        $this->assertSame(1, Order::query()->count());
        $this->assertNotNull($page->get('lastCreatedOrderId'));
    }

    public function test_pos_unifies_available_and_selected_services_in_one_catalog_with_quantity_controls(): void
    {
        $this->actAsCashier();

        $page = Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->id)
            ->assertSee('Cuci Kiloan')
            ->assertSee('Rp 7.000')
            ->assertDontSee('Pilih')
            ->call('addToCart', $this->service->id)
            ->assertSee('Kurangi Cuci Kiloan')
            ->assertSee('Tambah Cuci Kiloan')
            ->assertSet('cart', fn (array $cart): bool => count($cart) === 1)
            ->call('adjustServiceQuantity', $this->service->id, 1)
            ->assertSet('cart', fn (array $cart): bool => (float) array_values($cart)[0]['quantity'] === 1.5)
            ->call('adjustServiceQuantity', $this->service->id, -1)
            ->assertSet('cart', fn (array $cart): bool => (float) array_values($cart)[0]['quantity'] === 1.0)
            ->call('adjustServiceQuantity', $this->service->id, -1)
            ->assertSet('cart', []);

        $page->assertSee('Rp 7.000');
        $page->assertDontSee('Pilih');
        $page->assertSee('Keranjang masih kosong');
    }

    public function test_pos_preserves_fractional_rupiah_in_catalog_and_cart_totals(): void
    {
        $this->service->update(['price' => '7000.50']);
        $this->actAsCashier();

        Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->id)
            ->assertSee('Rp 7.000,50')
            ->call('addToCart', $this->service->id)
            ->assertSee('Rp 7.000,50');
    }

    public function test_selected_services_appear_before_unselected_services_in_pos_catalog(): void
    {
        $this->actAsCashier();

        $alphabeticallyEarlierService = Service::factory()->for($this->tenant)->create([
            'name' => 'Aardvark Express',
        ]);

        $page = Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->id)
            ->call('addToCart', $this->service->id);

        $this->assertSame(
            [$this->service->id, $alphabeticallyEarlierService->id],
            $page->instance()->serviceCatalog()->pluck('id')->all(),
        );
    }

    public function test_pos_requires_a_customer_and_shows_service_catalog_immediately_after_customer_selection(): void
    {
        $this->actAsCashier();

        Livewire::test(PointOfSale::class)
            ->assertSee('Cari nama atau nomor HP pelanggan...')
            ->assertDontSee('Customer ID')
            ->assertDontSee('Pilih pelanggan terlebih dahulu')
            ->assertDontSee('Cari pelanggan berdasarkan nama atau nomor HP')
            ->assertDontSee('Pelanggan</label>')
            ->assertDontSee('Tahapan checkout')
            ->assertDontSee('Cuci Kiloan')
            ->call('selectCustomer', $this->customer->id)
            ->assertSee('Filter nama layanan...')
            ->assertSee('Cuci Kiloan')
            ->set('serviceSearch', 'Cuci')
            ->assertSee('Cuci Kiloan')
            ->call('beginAddService', $this->service->id)
            ->assertSet('selectedServiceId', $this->service->id)
            ->assertSee('Cuci Kiloan')
            ->assertSee('Contoh: pisahkan pakaian putih, noda di bagian kerah...')
            ->assertSee('aria-modal="true"', false)
            ->set('serviceFormQuantity', '2.5')
            ->set('serviceEditorData.notes', 'Pisahkan pakaian putih')
            ->call('saveServiceToCart')
            ->assertHasNoErrors()
            ->assertSet('selectedServiceId', null)
            ->assertSee('Spesifikasi/foto tersimpan')
            ->assertNotified('Layanan ditambahkan ke keranjang');
    }

    public function test_pos_cart_quantity_controls_adjust_piece_and_weight_services(): void
    {
        $piece = Service::factory()->for($this->tenant)->create([
            'name' => 'Laundry Sepatu',
            'unit' => ServiceUnit::Piece,
            'price' => 25000,
        ]);

        $this->actAsCashier();

        $page = Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->id)
            ->assertSee('data-pos-cart-summary', false)
            ->assertSee('fixed inset-x-0 bottom-0', false)
            ->assertDontSee('sticky bottom-3 z-20', false)
            ->assertDontSee('aria-label="Hapus ', false)
            ->call('addToCart', $this->service->id);

        $lineKey = array_key_first($page->get('cart'));

        $page->call('adjustCartQuantity', $lineKey, 1)
            ->assertSet("cart.{$lineKey}.quantity", '1.50')
            ->call('adjustCartQuantity', $lineKey, -1)
            ->assertSet("cart.{$lineKey}.quantity", '1.00');

        $page->call('addToCart', $piece->id);
        $pieceLineKey = array_key_last($page->get('cart'));

        $page->call('adjustCartQuantity', $pieceLineKey, 1)
            ->assertSet("cart.{$pieceLineKey}.quantity", '2.00')
            ->call('adjustCartQuantity', $pieceLineKey, -1)
            ->assertSet("cart.{$pieceLineKey}.quantity", '1.00')
            ->assertHasNoErrors();
    }

    public function test_pos_cart_line_can_be_opened_and_edited_after_it_has_been_added(): void
    {
        $this->actAsCashier();

        $page = Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->id)
            ->call('addToCart', $this->service->id);

        $lineKey = array_key_first($page->get('cart'));

        $page->call('editCartLine', $lineKey)
            ->assertSet('editingCartLineKey', $lineKey)
            ->assertSee('aria-modal="true"', false)
            ->assertSee('Hapus layanan')
            ->assertSet('serviceFormQuantity', '1.00')
            ->set('serviceFormQuantity', '3.5')
            ->set('serviceEditorData.notes', 'Noda membandel di kerah')
            ->call('saveServiceToCart')
            ->assertHasNoErrors();

        $this->assertSame('3.5', $page->get('cart')[$lineKey]['quantity']);
        $this->assertSame('Noda membandel di kerah', $page->get('cart')[$lineKey]['notes']);
    }

    public function test_pos_stores_cart_item_intake_photos_when_order_is_created(): void
    {
        Storage::fake('local');
        $this->actAsCashier();

        Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->id)
            ->call('beginAddService', $this->service->id)
            ->set('serviceFormQuantity', '1.5')
            ->set('serviceEditorData.notes', 'Ada noda pada bagian lengan')
            ->set('serviceFormPhotos', [UploadedFile::fake()->image('sleeve.png', 80, 60)])
            ->call('saveServiceToCart')
            ->assertHasNoErrors()
            ->call('createOrder')
            ->assertHasNoErrors()
            ->assertSet('checkoutStep', 'result');

        $photo = OrderItemPhoto::query()->sole();
        $this->assertSame('image/png', $photo->mime_type);
        Storage::disk('local')->assertExists($photo->path);
        Storage::disk('local')->assertExists($photo->thumbnail_path);
        $this->assertSame('Ada noda pada bagian lengan', Order::query()->sole()->items()->sole()->notes);
    }

    public function test_pos_uses_the_outlet_default_workshop_without_asking_the_cashier(): void
    {
        $firstWorkshop = Branch::factory()->for($this->tenant)->create([
            'code' => 'WSH-01',
            'is_workshop' => true,
        ]);
        $secondWorkshop = Branch::factory()->for($this->tenant)->create([
            'code' => 'WSH-02',
            'is_workshop' => true,
        ]);
        $this->branch->syncWorkshops([$firstWorkshop->id, $secondWorkshop->id]);
        $this->branch->forceFill(['default_workshop_id' => $secondWorkshop->id])->save();

        $this->actAsCashier();

        Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->id)
            ->call('addToCart', $this->service->id)
            ->call('createOrder')
            ->assertHasNoErrors()
            ->assertNotified('Order berhasil dibuat');

        $this->assertSame($secondWorkshop->id, Order::query()->sole()->workshop_id);
    }

    public function test_customer_option_displays_the_active_tenant_wide_membership_tier(): void
    {
        $tier = MemberTier::query()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Gold',
            'price' => 100000,
            'duration_days' => 30,
            'discount_percent' => 15,
            'is_active' => true,
        ]);

        CustomerMembership::query()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $this->customer->id,
            'member_tier_id' => $tier->id,
            'started_at' => now()->subDay(),
            'expired_at' => now()->addDays(29),
            'status' => CustomerMembership::STATUS_ACTIVE,
        ]);

        $this->actAsCashier();

        Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->id)
            ->assertSee($this->customer->name)
            ->assertSee($this->customer->phone)
            ->assertDontSee('Gold Member');
    }

    public function test_customer_option_does_not_display_an_expired_membership(): void
    {
        $tier = MemberTier::query()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Silver',
            'price' => 50000,
            'duration_days' => 30,
            'discount_percent' => 10,
            'is_active' => true,
        ]);

        CustomerMembership::query()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $this->customer->id,
            'member_tier_id' => $tier->id,
            'started_at' => now()->subDays(31),
            'expired_at' => now()->subDay(),
            'status' => CustomerMembership::STATUS_ACTIVE,
        ]);

        $this->actAsCashier();

        Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->id)
            ->assertDontSee('Silver Member');
    }


    public function test_pos_displays_membership_and_applied_voucher_discount_breakdown(): void
    {
        $tier = MemberTier::query()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Gold',
            'price' => 100000,
            'duration_days' => 30,
            'discount_percent' => 10,
            'is_active' => true,
        ]);

        CustomerMembership::query()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $this->customer->id,
            'member_tier_id' => $tier->id,
            'started_at' => now()->subDay(),
            'expired_at' => now()->addDays(29),
            'status' => CustomerMembership::STATUS_ACTIVE,
        ]);

        $promo = Promo::query()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Promo Hemat',
            'category' => Promo::CATEGORY_GENERAL,
            'reward_type' => Promo::REWARD_PERCENT,
            'reward_value' => 10,
            'is_active' => true,
            'rules' => [],
        ]);

        Voucher::query()->create([
            'tenant_id' => $this->tenant->id,
            'promo_id' => $promo->id,
            'code' => 'HEMAT10',
            'voucher_type' => Voucher::TYPE_GENERAL,
            'quota' => 5,
            'used_count' => 0,
            'is_active' => true,
        ]);

        $this->actAsCashier();

        Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->id)
            ->call('addToCart', $this->service->id)
            ->call('continueToSummary')
            ->set('voucherCode', 'HEMAT10')
            ->assertSee('Diskon Membership')
            ->assertSee('Gold')
            ->assertSee('Voucher diterapkan')
            ->assertSee('Promo Hemat')
            ->assertSee('HEMAT10')
            ->assertSee('Total diskon')
            ->assertSee('Rp 1.400');
    }

    public function test_cart_action_is_available_after_selecting_a_customer(): void
    {
        $this->actAsCashier();

        Livewire::test(PointOfSale::class)
            ->assertDontSee('Checkout')
            ->call('selectCustomer', $this->customer->id)
            ->assertSee('Checkout');
    }

    public function test_quick_add_customer_callback_creates_and_selects_a_customer_for_the_current_tenant(): void
    {
        $this->actAsCashier();

        $page = Livewire::test(PointOfSale::class)
            ->call('createCustomerOption', [
                'name' => 'Pelanggan Walk In',
                'phone' => '081299988877',
            ])
            ->assertHasNoErrors()
            ->assertSet('customerId', Customer::query()->where('name', 'Pelanggan Walk In')->value('id'))
            ->assertSee('Filter nama layanan...')
            ->assertSee($this->service->name);

        $this->assertDatabaseHas('customers', [
            'tenant_id' => $this->tenant->id,
            'name' => 'Pelanggan Walk In',
            'phone' => '6281299988877',
        ]);
    }

    public function test_quick_add_customer_detects_existing_noncanonical_phone_using_generated_unique_key(): void
    {
        $this->actAsCashier();

        // Simulate legacy/direct database data that bypassed the Customer mutator.
        $existingCustomerId = \Illuminate\Support\Facades\DB::table('customers')->insertGetId([
            'tenant_id' => $this->tenant->id,
            'name' => 'Pelanggan Legacy',
            'phone' => '62812 9998 8877',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertDatabaseHas('customers', [
            'id' => $existingCustomerId,
            'phone_unique' => '6281299988877',
        ]);

        $component = Livewire::test(PointOfSale::class)
            ->call('createCustomerOption', [
                'name' => 'Pelanggan Duplikat Legacy',
                'phone' => '0812-9998-8877',
            ])
            ->assertHasErrors(['phone']);

        $this->assertSame(
            'Nomor telepon / WhatsApp sudah digunakan oleh pelanggan lain.',
            $component->instance()->getErrorBag()->first('phone'),
        );

        $this->assertDatabaseMissing('customers', [
            'tenant_id' => $this->tenant->id,
            'name' => 'Pelanggan Duplikat Legacy',
        ]);
    }

    public function test_quick_add_customer_shows_a_field_error_when_phone_is_already_used(): void
    {
        $this->actAsCashier();

        Customer::factory()->for($this->tenant)->create([
            'name' => 'Pelanggan Existing',
            'phone' => '6281299988877',
        ]);

        $component = Livewire::test(PointOfSale::class)
            ->call('createCustomerOption', [
                'name' => 'Pelanggan Duplikat',
                'phone' => '0812-9998-8877',
            ])
            ->assertHasErrors(['phone']);

        $this->assertSame(
            'Nomor telepon / WhatsApp sudah digunakan oleh pelanggan lain.',
            $component->instance()->getErrorBag()->first('phone'),
        );

        $this->assertDatabaseMissing('customers', [
            'tenant_id' => $this->tenant->id,
            'name' => 'Pelanggan Duplikat',
        ]);
    }

    public function test_pos_rechecks_order_create_permission_before_quick_add_customer_mutation(): void
    {
        $this->actAsCashier();

        $page = Livewire::test(PointOfSale::class);

        RolePermission::query()
            ->where('tenant_id', $this->tenant->id)
            ->where('role', 'cashier')
            ->whereHas('permission', fn ($query) => $query->where('slug', 'orders.create'))
            ->delete();

        $page->call('createCustomerOption', [
            'name' => 'Unauthorized Walk In',
            'phone' => '081299988877',
        ])->assertForbidden();

        $this->assertDatabaseMissing('customers', [
            'tenant_id' => $this->tenant->id,
            'name' => 'Unauthorized Walk In',
        ]);
    }

    public function test_pos_rechecks_order_create_permission_before_creating_an_order(): void
    {
        $this->actAsCashier();

        $page = Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->id)
            ->call('addToCart', $this->service->id);

        RolePermission::query()
            ->where('tenant_id', $this->tenant->id)
            ->where('role', 'cashier')
            ->whereHas('permission', fn ($query) => $query->where('slug', 'orders.create'))
            ->delete();

        $page->call('createOrder')->assertForbidden();

        $this->assertDatabaseCount('orders', 0);
    }


    public function test_pos_rechecks_page_access_after_order_create_permission_is_revoked(): void
    {
        $this->actAsCashier();

        $page = Livewire::test(PointOfSale::class);

        RolePermission::query()
            ->where('tenant_id', $this->tenant->id)
            ->where('role', 'cashier')
            ->whereHas('permission', fn ($query) => $query->where('slug', 'orders.create'))
            ->delete();

        $page->call('selectCustomer', $this->customer->id)->assertForbidden();
    }

    public function test_pos_rechecks_page_access_after_cashier_is_deactivated(): void
    {
        $cashier = $this->actAsCashier();

        $page = Livewire::test(PointOfSale::class);

        $cashier->update(['is_active' => false]);

        $page->call('selectCustomer', $this->customer->id)->assertForbidden();
    }

    public function test_cashier_cannot_add_services_before_selecting_a_customer(): void
    {
        $this->actAsCashier();

        Livewire::test(PointOfSale::class)
            ->call('addToCart', $this->service->id)
            ->assertForbidden();

        $this->assertSame(0, Order::query()->count());
    }

    public function test_touchscreen_pos_shows_only_active_services_from_the_current_tenant(): void
    {
        $inactive = Service::factory()->for($this->tenant)->inactive()->create(['name' => 'Layanan Nonaktif']);
        $foreign = Service::factory()->create(['name' => 'Layanan Tenant Lain']);

        $this->actAsCashier();

        Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->id)
            ->assertSee($this->service->name)
            ->assertDontSee($inactive->name)
            ->assertDontSee($foreign->name);
    }

    public function test_cashier_can_optionally_group_cart_items_into_production_packages_when_outlet_mode_is_cashier(): void
    {
        $this->branch->forceFill(['package_grouping_mode' => 'cashier'])->save();
        $this->actAsCashier();

        $page = Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->id)
            ->call('addToCart', $this->service->id)
            ->call('addToCart', $this->service->id)
            ->call('continueToSummary')
            ->assertSee('Paket produksi')
            ->call('enablePackageGrouping')
            ->call('addPackageGroup');

        $lineKeys = array_keys($page->get('cart'));

        $page->set('packageNames.1', 'Pakaian')
            ->set('packageNames.2', 'Sepatu')
            ->set('packageAssignments.'.$lineKeys[1], '2')
            ->call('continueToPayment')
            ->call('setPaymentMode', 'pay_later')
            ->call('continueToConfirmation')
            ->call('createOrder')
            ->assertHasNoErrors()
            ->assertSet('checkoutStep', 'result');

        $order = Order::query()->sole();
        $packages = $order->packages()->with('items')->orderBy('id')->get();

        $this->assertSame('cashier', $order->package_grouping_mode_snapshot);
        $this->assertSame(['Pakaian', 'Sepatu'], $packages->pluck('name')->all());
        $this->assertSame([1, 1], $packages->map(fn ($package): int => $package->items->count())->all());
    }

    public function test_cashier_pos_does_not_show_package_grouping_when_outlet_mode_is_operator(): void
    {
        $this->actAsCashier();

        Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->id)
            ->call('addToCart', $this->service->id)
            ->call('continueToSummary')
            ->assertDontSee('Paket produksi');
    }

    public function test_cashier_can_create_an_order_with_two_payment_methods_and_open_its_receipt(): void
    {
        $cashier = $this->actAsCashier();

        $page = Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->id)
            ->call('addToCart', $this->service->id)
            ->call('updateQuantity', $this->service->id, '5')
            ->set('discount', '5000')
            ->call('openPaymentModal')
            ->set('paymentLines', [
                ['amount' => '10000', 'method' => (string) $this->paymentMethod('cash')->getKey(), 'reference' => ''],
                ['amount' => '20000', 'method' => (string) $this->paymentMethod('qris')->getKey(), 'reference' => 'QR-123'],
            ])
            ->call('createOrder')
            ->assertHasNoErrors()
            ->assertNotified('Order berhasil dibuat');

        $order = Order::query()->sole();

        $this->assertSame('30000.00', $order->total);
        $this->assertSame('30000.00', $order->paid_amount);
        $this->assertSame(2, $order->payments()->count());
        $this->assertDatabaseHas('payments', [
            'order_id' => $order->id,
            'method' => PaymentMethod::Cash->value,
            'amount' => '10000.00',
        ]);
        $this->assertDatabaseHas('payments', [
            'order_id' => $order->id,
            'method' => PaymentMethod::Qris->value,
            'amount' => '20000.00',
            'reference' => 'QR-123',
        ]);

        $page
            ->assertSee($order->invoice_no)
            ->assertSee(route('orders.receipt', $order), false);

        $this->actingAs($cashier)
            ->get(route('orders.receipt', $order))
            ->assertOk()
            ->assertSee($order->invoice_no);
    }

    public function test_cart_stage_advances_to_summary_and_payment_stage_is_dedicated(): void
    {
        $this->actAsCashier();

        Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->id)
            ->call('addToCart', $this->service->id)
            ->assertSee('Checkout')
            ->call('continueToSummary')
            ->assertSet('checkoutStep', 'summary')
            ->assertSee('Ringkasan order')
            ->call('continueToPayment')
            ->assertSet('checkoutStep', 'payment')
            ->assertSet('paymentModalOpen', true)
            ->assertSee('Pilihan pembayaran')
            ->assertSee('Total tagihan')
            ->assertSee('Total dibayar')
            ->assertSee('Sisa tagihan');
    }

    public function test_payment_selector_uses_active_manual_methods_available_at_the_current_outlet(): void
    {
        $transfer = $this->paymentMethod('transfer');
        $otherOutlet = Branch::factory()->for($this->tenant)->create(['code' => 'POS-02']);
        $transfer->forceFill(['available_to_all_branches' => false])->save();
        $transfer->syncAvailableBranches([$otherOutlet->getKey()]);

        $this->paymentMethod('qris')->forceFill(['is_active' => false])->save();
        $this->paymentMethod('midtrans')->forceFill(['is_active' => true])->save();

        $this->actAsCashier();

        Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->getKey())
            ->call('addToCart', $this->service->getKey())
            ->call('openPaymentModal')
            ->assertSee('Metode pembayaran')
            ->assertDontSee('Cara pemrosesan')
            ->assertSee('Tunai')
            ->assertDontSee('Transfer Bank')
            ->assertDontSee('QRIS Statis')
            ->assertDontSee('QRIS (Midtrans)')
            ->assertSet('paymentLines.0.method', (string) $this->paymentMethod('cash')->getKey());
    }

    public function test_payment_line_editor_keeps_the_checkout_list_compact_and_updates_amount(): void
    {
        $this->actAsCashier();
        $method = $this->paymentMethod('cash');

        Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->getKey())
            ->call('addToCart', $this->service->getKey())
            ->call('openPaymentModal')
            ->assertDontSee('+ Tambah metode pembayaran')
            ->call('openPaymentLineEditor', 0)
            ->assertSee('Detail pembayaran')
            ->assertSee('type="text" inputmode="decimal"', false)
            ->set('paymentLineEditorData.amount', '5.000,50')
            ->call('savePaymentLineEditor')
            ->assertSet('paymentLineEditorOpen', false)
            ->assertSet('paymentLines.0.amount', '5000.50')
            ->assertSee('Rp 5.000,50');
    }

    public function test_pos_full_settlement_rolls_back_when_order_total_changes_before_payment_recording(): void
    {
        $this->actAsCashier();
        $cash = $this->paymentMethod('cash');

        Order::creating(function (Order $order): void {
            $order->total = '8000.00';
        });

        Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->getKey())
            ->call('addToCart', $this->service->getKey())
            ->call('openPaymentModal')
            ->set('paymentLines', [[
                'amount' => '7000',
                'method' => (string) $cash->getKey(),
                'reference' => '',
            ]])
            ->call('createOrder');

        $this->assertSame(0, Order::query()->count());
        $this->assertSame(0, Payment::query()->count());
    }

    public function test_manual_discount_accepts_localized_rupiah_input(): void
    {
        $this->actAsCashier();

        $page = Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->getKey())
            ->call('addToCart', $this->service->getKey())
            ->set('discount', '1.000,50')
            ->call('continueToSummary')
            ->assertSee('id="pos-discount" type="text" inputmode="decimal"', false)
            ->assertSee('− Rp 1.000,50')
            ->assertSet('discount', '1.000,50')
            ->call('createOrder')
            ->assertHasNoErrors();

        $this->assertSame('5999.50', Order::query()->sole()->total);
    }

    public function test_gateway_availability_message_explains_inactive_midtrans_method(): void
    {
        $this->actAsCashier();
        TenantPaymentGatewayConfiguration::query()->create([
            'tenant_id' => $this->tenant->getKey(),
            'provider' => 'midtrans',
            'environment' => 'sandbox',
            'server_key' => 'tenant-sandbox-server-key',
            'client_key' => 'tenant-sandbox-client-key',
            'signature_secret_key' => 'tenant-sandbox-signature-secret',
            'is_active' => true,
        ]);

        Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->getKey())
            ->call('addToCart', $this->service->getKey())
            ->call('openPaymentModal')
            ->assertSee('Aktifkan QRIS (Midtrans) pada Pengaturan Metode Pembayaran.');
    }

    public function test_payment_selector_shows_manual_and_midtrans_methods_together(): void
    {
        $gatewayMethod = $this->enableMidtrans();

        $this->actAsCashier();

        Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->getKey())
            ->call('addToCart', $this->service->getKey())
            ->call('openPaymentModal')
            ->assertSee('Metode pembayaran')
            ->assertSee('Tunai')
            ->assertSee('QRIS (Midtrans)')
            ->assertDontSee('Cara pemrosesan')
            ->assertDontSee('Midtrans Snap')
            ->call('setPaymentChannel', 'gateway')
            ->assertSet('paymentChannel', 'gateway')
            ->assertSet('gatewayPaymentMethodId', (string) $gatewayMethod->getKey());
    }

    public function test_pos_rejects_a_payment_method_from_another_tenant(): void
    {
        $foreignTenant = Tenant::factory()->create();
        $foreignMethod = TenantPaymentMethod::query()
            ->withoutGlobalScope('tenant')
            ->where('tenant_id', $foreignTenant->getKey())
            ->where('code', 'cash')
            ->firstOrFail();

        $this->actAsCashier();

        Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->getKey())
            ->call('addToCart', $this->service->getKey())
            ->set('paymentMode', 'full')
            ->set('paymentLines', [[
                'amount' => '7000',
                'method' => (string) $foreignMethod->getKey(),
                'reference' => '',
            ]])
            ->call('createOrder')
            ->assertNotified('Order gagal dibuat');

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_payment_amount_field_uses_live_binding_and_remaining_balance_updates(): void
    {
        $this->actAsCashier();

        Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->id)
            ->call('addToCart', $this->service->id)
            ->call('openPaymentModal')
            ->call('openPaymentLineEditor', 0)
            ->assertSee('wire:model="paymentLineEditorData.amount"', false)
            ->set('paymentLineEditorData.amount', '3000')
            ->call('savePaymentLineEditor')
            ->assertSet('paymentLines.0.amount', '3000')
            ->assertSee('Rp 4.000');
    }

    public function test_cashier_can_submit_a_partial_transfer_payment_for_owner_verification(): void
    {
        $this->tenant->updateGeneralSettings(['require_transfer_payment_verification' => true]);
        $this->actAsCashier();
        $bankAccount = $this->createBankAccount();

        Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->id)
            ->call('addToCart', $this->service->id)
            ->set('paymentMode', 'partial')
            ->set('paymentLines', [
                [
                    'amount' => '3000',
                    'method' => (string) $this->paymentMethod('transfer')->getKey(),
                    'bank_account_id' => (string) $bankAccount->getKey(),
                    'reference' => 'BANK-1',
                    'notes' => 'DP pelanggan',
                ],
            ])
            ->call('createOrder')
            ->assertHasNoErrors();

        $order = Order::query()->sole();

        $this->assertSame('7000.00', $order->total);
        $this->assertSame('0.00', $order->paid_amount);
        $this->assertSame(0, $order->payments()->count());
        $this->assertDatabaseHas('transfer_payment_submissions', [
            'order_id' => $order->getKey(),
            'bank_account_id' => $bankAccount->getKey(),
            'amount' => '3000.00',
            'reference' => 'BANK-1',
            'status' => 'pending',
        ]);
    }

    public function test_pay_later_creates_an_unpaid_order_without_any_payment_ledger_row(): void
    {
        $this->actAsCashier();

        Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->id)
            ->call('addToCart', $this->service->id)
            ->call('openPaymentModal')
            ->call('setPaymentMode', 'pay_later')
            ->assertSet('paymentLines', [])
            ->call('createOrder')
            ->assertHasNoErrors();

        $order = Order::query()->sole();

        $this->assertSame('7000.00', $order->total);
        $this->assertSame('0.00', $order->paid_amount);
        $this->assertSame('unpaid', $order->payment_status->value);
        $this->assertSame('7000.00', $order->balanceDue());
        $this->assertSame(0, $order->payments()->count());
    }

    public function test_full_settlement_requires_the_exact_order_total(): void
    {
        $this->actAsCashier();

        Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->id)
            ->call('addToCart', $this->service->id)
            ->set('paymentMode', 'full')
            ->set('paymentLines', [
                ['amount' => '3000', 'method' => (string) $this->paymentMethod('cash')->getKey(), 'reference' => ''],
            ])
            ->call('createOrder')
            ->assertHasErrors(['paymentLines']);

        $this->assertSame(0, Order::query()->count());
        $this->assertSame(0, Payment::query()->count());
    }

    public function test_partial_payment_equal_to_total_counts_as_paid_in_full(): void
    {
        $this->actAsCashier();

        Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->id)
            ->call('addToCart', $this->service->id)
            ->set('paymentMode', 'partial')
            ->set('paymentLines', [
                ['amount' => '7000', 'method' => (string) $this->paymentMethod('cash')->getKey(), 'reference' => ''],
            ])
            ->call('createOrder')
            ->assertHasNoErrors();

        $order = Order::query()->sole();
        $this->assertSame('7000.00', $order->paid_amount);
        $this->assertSame('paid', $order->payment_status->value);
        $this->assertSame('0.00', $order->balanceDue());
    }

    public function test_partial_payment_below_total_stays_partial(): void
    {
        $this->actAsCashier();

        Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->id)
            ->call('addToCart', $this->service->id)
            ->set('paymentMode', 'partial')
            ->set('paymentLines', [
                ['amount' => '3000', 'method' => (string) $this->paymentMethod('cash')->getKey(), 'reference' => ''],
            ])
            ->call('createOrder')
            ->assertHasNoErrors();

        $order = Order::query()->sole();
        $this->assertSame('3000.00', $order->paid_amount);
        $this->assertSame('partial', $order->payment_status->value);
        $this->assertSame('4000.00', $order->balanceDue());
    }

    public function test_partial_payment_above_total_is_rejected(): void
    {
        $this->actAsCashier();

        Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->id)
            ->call('addToCart', $this->service->id)
            ->set('paymentMode', 'partial')
            ->set('paymentLines', [
                ['amount' => '8000', 'method' => (string) $this->paymentMethod('cash')->getKey(), 'reference' => ''],
            ])
            ->call('createOrder')
            ->assertHasErrors(['paymentLines' => 'Nominal DP harus lebih dari Rp 0 dan tidak boleh melebihi total tagihan.']);

        $this->assertSame(0, Order::query()->count());
    }

    public function test_zero_partial_payment_line_shows_indonesian_message(): void
    {
        $this->actAsCashier();

        Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->id)
            ->call('addToCart', $this->service->id)
            ->set('paymentMode', 'partial')
            ->set('paymentLines', [
                ['amount' => '0', 'method' => (string) $this->paymentMethod('cash')->getKey(), 'reference' => ''],
            ])
            ->call('createOrder')
            ->assertHasErrors(['paymentLines.0.amount' => 'Nominal pembayaran harus lebih dari Rp 0.']);

        $this->assertSame(0, Order::query()->count());
    }

    public function test_empty_partial_payment_amount_shows_indonesian_message(): void
    {
        // UAT-048: an empty DP amount must not leak the raw English
        // "paymentLines.0.amount field is required_if" validation message.
        $this->actAsCashier();

        Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->id)
            ->call('addToCart', $this->service->id)
            ->set('paymentMode', 'partial')
            ->set('paymentLines', [
                ['amount' => '', 'method' => (string) $this->paymentMethod('cash')->getKey(), 'reference' => ''],
            ])
            ->call('continueToConfirmation')
            ->assertHasErrors(['paymentLines.0.amount' => 'Nominal pembayaran wajib diisi.']);

        Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->id)
            ->call('addToCart', $this->service->id)
            ->set('paymentMode', 'partial')
            ->set('paymentLines', [
                ['amount' => '', 'method' => (string) $this->paymentMethod('cash')->getKey(), 'reference' => ''],
            ])
            ->call('createOrder')
            ->assertHasErrors(['paymentLines.0.amount' => 'Nominal pembayaran wajib diisi.']);

        $this->assertSame(0, Order::query()->count());
    }

    public function test_zero_payment_line_editor_amount_shows_indonesian_message(): void
    {
        $this->actAsCashier();

        Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->id)
            ->call('addToCart', $this->service->id)
            ->call('openPaymentModal')
            ->call('openPaymentLineEditor', 0)
            ->set('paymentLineEditorData.amount', '0')
            ->call('savePaymentLineEditor')
            ->assertHasErrors(['paymentLineEditorData.amount' => 'Nominal pembayaran harus lebih dari Rp 0.']);
    }

    public function test_empty_payment_line_editor_amount_shows_indonesian_message(): void
    {
        // UAT-048: saving the payment line editor with an empty amount must
        // show the Indonesian message, not the raw English required text.
        $this->actAsCashier();

        Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->id)
            ->call('addToCart', $this->service->id)
            ->call('openPaymentModal')
            ->call('openPaymentLineEditor', 0)
            ->set('paymentLineEditorData.amount', '')
            ->call('savePaymentLineEditor')
            ->assertHasErrors(['paymentLineEditorData.amount' => 'Nominal pembayaran wajib diisi.']);
    }

    public function test_partial_payment_choice_is_not_rendered_when_disabled_for_the_tenant(): void
    {
        $this->tenant->updateGeneralSettings(['allow_partial_payment' => false]);
        $this->actAsCashier();

        Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->id)
            ->call('addToCart', $this->service->id)
            ->call('openPaymentModal')
            ->assertSee('Pay Later')
            ->assertSee('Full Settlement')
            ->assertDontSee('Partial / DP');
    }

    public function test_full_settlement_can_split_methods_when_partial_payments_are_disabled(): void
    {
        $this->tenant->updateGeneralSettings(['allow_partial_payment' => false]);
        $this->actAsCashier();

        Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->id)
            ->call('addToCart', $this->service->id)
            ->call('openPaymentModal')
            ->set('paymentLines', [
                ['amount' => '3000', 'method' => (string) $this->paymentMethod('cash')->getKey(), 'reference' => ''],
                ['amount' => '4000', 'method' => (string) $this->paymentMethod('qris')->getKey(), 'reference' => 'QR-2'],
            ])
            ->call('createOrder')
            ->assertHasNoErrors();

        $order = Order::query()->sole();

        $this->assertSame('7000.00', $order->paid_amount);
        $this->assertSame('paid', $order->payment_status->value);
        $this->assertSame(2, $order->payments()->count());
    }

    public function test_zero_total_order_can_be_saved_without_a_payment_line(): void
    {
        $this->actAsCashier();

        Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->id)
            ->call('addToCart', $this->service->id)
            ->set('discount', '7000')
            ->call('openPaymentModal')
            ->assertSet('paymentLines', [])
            ->call('createOrder')
            ->assertHasNoErrors();

        $order = Order::query()->sole();

        $this->assertSame('0.00', $order->total);
        $this->assertSame('0.00', $order->paid_amount);
        $this->assertSame('paid', $order->payment_status->value);
        $this->assertSame(0, $order->payments()->count());
    }

    public function test_partial_payment_is_rejected_when_the_tenant_disables_it(): void
    {
        $this->tenant->updateGeneralSettings(['allow_partial_payment' => false]);
        $this->actAsCashier();

        Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->id)
            ->call('addToCart', $this->service->id)
            ->set('paymentMode', 'partial')
            ->set('paymentLines', [
                ['amount' => '3000', 'method' => (string) $this->paymentMethod('cash')->getKey(), 'reference' => ''],
            ])
            ->call('createOrder')
            ->assertHasErrors();

        $this->assertSame(0, Order::query()->count());
    }

    public function test_payment_above_order_total_is_rejected_without_creating_an_order(): void
    {
        $this->actAsCashier();

        Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->id)
            ->call('addToCart', $this->service->id)
            ->set('paymentMode', 'full')
            ->set('paymentLines', [
                ['amount' => '9000', 'method' => (string) $this->paymentMethod('cash')->getKey(), 'reference' => ''],
            ])
            ->call('createOrder')
            ->assertHasErrors();

        $this->assertSame(0, Order::query()->count());
    }

    public function test_fractional_quantity_is_rejected_for_piece_services(): void
    {
        $piece = Service::factory()->for($this->tenant)->create([
            'name' => 'Laundry Sepatu',
            'unit' => ServiceUnit::Piece,
            'price' => 25000,
        ]);
        $this->actAsCashier();

        Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->id)
            ->call('addToCart', $piece->id)
            ->call('updateQuantity', $piece->id, '1.5')
            ->assertHasErrors();

        $this->assertSame(0, Order::query()->count());
    }

    public function test_customer_from_another_tenant_cannot_be_selected(): void
    {
        $foreignTenant = Tenant::factory()->create();
        $foreignCustomer = Customer::factory()->for($foreignTenant)->create();

        $this->actAsCashier();

        Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $foreignCustomer->id)
            ->assertNotFound();

        $this->assertSame(0, Order::query()->count());
    }

    public function test_branch_specific_service_price_is_used_in_the_cart_and_saved_order(): void
    {
        $cashier = $this->actAsCashier();
        BranchServicePrice::query()->create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->branch->id,
            'service_id' => $this->service->id,
            'price' => '9000.00',
        ]);

        Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->id)
            ->call('addToCart', $this->service->id)
            ->assertSee('Rp 9.000')
            ->call('createOrder')
            ->assertHasNoErrors();

        $order = Order::query()->sole();
        $this->assertSame('9000.00', $order->total);
        $this->assertSame('9000.00', $order->items()->sole()->unit_price);
    }

    public function test_same_service_can_be_added_as_independent_items_with_separate_instructions(): void
    {
        $this->actAsCashier();

        $page = Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->id)
            ->call('addToCart', $this->service->id)
            ->call('addToCart', $this->service->id);

        $cart = $page->get('cart');
        $this->assertCount(2, $cart);

        $lineKeys = array_keys($cart);

        $page->call('updateItemNotes', $lineKeys[0], 'Pisahkan pakaian putih')
            ->call('updateItemNotes', $lineKeys[1], 'Jangan dilipat')
            ->call('createOrder')
            ->assertHasNoErrors();

        $order = Order::query()->sole();

        $this->assertCount(2, $order->items);
        $this->assertSame(
            ['Pisahkan pakaian putih', 'Jangan dilipat'],
            $order->items()->orderBy('id')->pluck('notes')->all(),
        );
    }

    private function enableMidtrans(): TenantPaymentMethod
    {
        $method = $this->paymentMethod('midtrans');
        $method->forceFill([
            'category' => PaymentMethod::Gateway,
            'processing_type' => 'gateway',
            'is_active' => true,
            'available_to_all_branches' => true,
        ])->save();

        TenantPaymentGatewayConfiguration::query()->create([
            'tenant_id' => $this->tenant->getKey(),
            'provider' => 'midtrans',
            'environment' => 'sandbox',
            'server_key' => 'tenant-sandbox-server-key',
            'client_key' => 'tenant-sandbox-client-key',
            'signature_secret_key' => 'tenant-sandbox-signature-secret',
            'is_active' => true,
        ]);

        return $method;
    }

    public function test_pos_creates_qris_charge_and_refreshes_payment_from_midtrans_status_api(): void
    {
        $this->actAsCashier();
        $gatewayMethod = $this->enableMidtrans();

        Http::preventStrayRequests();
        Http::fake([
            'https://api.sandbox.midtrans.com/v2/charge' => fn (Request $request) => Http::response([
                'status_code' => '201', 'transaction_id' => 'pos-qris-transaction',
                'order_id' => $request['transaction_details']['order_id'], 'gross_amount' => '7000.00',
                'currency' => 'IDR', 'payment_type' => 'qris', 'transaction_status' => 'pending',
                'actions' => [['name' => 'generate-qr-code', 'method' => 'GET', 'url' => 'https://api.sandbox.midtrans.com/v2/qris/pos-qris-transaction/qr-code']],
                'qr_string' => '000201010212POSQRIS', 'acquirer' => 'gopay',
            ], 201),
        ]);

        $page = Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->id)
            ->call('addToCart', $this->service->id)
            ->call('continueToSummary')
            ->call('continueToPayment')
            ->call('setPaymentChannel', 'gateway')
            ->assertSet('paymentChannel', 'gateway')
            ->assertSet('gatewayPaymentMethodId', (string) $gatewayMethod->getKey())
            ->assertSet('gatewayPaymentAmount', '7000.00')
            ->call('continueToConfirmation')
            ->assertSee('QRIS Midtrans')
            ->assertSee('Order belum dianggap lunas sampai backend menerima dan memverifikasi notifikasi pembayaran dari Midtrans')
            ->call('createOrder')
            ->assertHasNoErrors()
            ->assertSet('checkoutStep', 'result')
            ->assertSee('Scan QRIS untuk membayar Rp 7.000');

        $order = Order::query()->sole();
        $attempt = OrderGatewayPaymentAttempt::query()->sole();

        $this->assertSame('0.00', $order->paid_amount);
        $this->assertSame('unpaid', $order->payment_status->value);
        $this->assertSame('7000.00', $attempt->amount);
        $this->assertSame(OrderGatewayPaymentAttempt::STATUS_PENDING, $attempt->status);
        $this->assertSame('qris', $attempt->payment_type);
        $this->assertSame('https://api.sandbox.midtrans.com/v2/qris/pos-qris-transaction/qr-code', $attempt->provider_metadata['qr_code_url']);
        $this->assertSame(0, $order->payments()->count());

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.sandbox.midtrans.com/v2/charge'
            && $request->hasHeader('Authorization', 'Basic '.base64_encode('tenant-sandbox-server-key:'))
            && $request->hasHeader('X-Override-Notification', route('webhooks.midtrans'))
            && $request['payment_type'] === 'qris'
            && $request['qris']['acquirer'] === 'gopay'
            && $request['transaction_details']['order_id'] === $attempt->provider_reference
            && $request['transaction_details']['gross_amount'] === 7000);

        Http::fake([
            'https://api.sandbox.midtrans.com/v2/'.$attempt->provider_reference.'/status' => Http::response([
                'order_id' => $attempt->provider_reference,
                'transaction_status' => 'settlement',
                'payment_type' => 'bank_transfer',
                'gross_amount' => '7000.00',
                'currency' => 'IDR',
                'settlement_time' => now()->toDateTimeString(),
            ]),
        ]);

        $page->call('refreshOrderResult')
            ->assertSee('Pembayaran gateway telah terkonfirmasi');

        $this->assertSame(OrderGatewayPaymentAttempt::STATUS_SETTLED, $attempt->fresh()->status);
        $this->assertSame('7000.00', $order->fresh()->paid_amount);
        $this->assertSame('paid', $order->fresh()->payment_status->value);
        $this->assertSame(1, $order->payments()->count());
    }

    public function test_gateway_dp_is_ledgered_only_after_verified_webhook_and_can_be_settled_manually_later(): void
    {
        $this->tenant->updateGeneralSettings(['allow_partial_payment' => true]);
        $cashier = $this->actAsCashier();
        $gatewayMethod = $this->enableMidtrans();

        Http::preventStrayRequests();
        Http::fake([
            'https://api.sandbox.midtrans.com/v2/charge' => fn (Request $request) => Http::response([
                'status_code' => '201', 'transaction_id' => 'pos-dp-qris-transaction', 'order_id' => $request['transaction_details']['order_id'],
                'gross_amount' => '3000.00', 'currency' => 'IDR', 'payment_type' => 'qris', 'transaction_status' => 'pending',
                'actions' => [['name' => 'generate-qr-code', 'method' => 'GET', 'url' => 'https://api.sandbox.midtrans.com/v2/qris/pos-dp-qris-transaction/qr-code']],
                'qr_string' => '000201010212POSDPQRIS', 'acquirer' => 'gopay',
            ], 201),
        ]);

        Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->id)
            ->call('addToCart', $this->service->id)
            ->call('continueToSummary')
            ->call('continueToPayment')
            ->call('setPaymentMode', 'partial')
            ->call('setPaymentChannel', 'gateway')
            ->set('gatewayPaymentMethodId', (string) $gatewayMethod->getKey())
            ->set('gatewayPaymentAmount', '3000')
            ->call('continueToConfirmation')
            ->call('createOrder')
            ->assertHasNoErrors();

        $order = Order::query()->sole();
        $attempt = OrderGatewayPaymentAttempt::query()->sole();

        $this->assertSame('3000.00', $attempt->amount);
        $this->assertSame('0.00', $order->paid_amount);
        $this->assertSame(0, $order->payments()->count());

        try {
            app(RecordPayment::class)->handle(
                order: $order,
                amount: '7000',
                method: $this->paymentMethod('cash'),
                user: $cashier,
            );
            $this->fail('Manual payment must not race an active QRIS session.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('pembayaran gateway yang menunggu', $exception->getMessage());
        }

        $payload = [
            'order_id' => $attempt->provider_reference,
            'status_code' => '200',
            'gross_amount' => '3000.00',
            'transaction_status' => 'settlement',
        ];
        $payload['signature_key'] = hash(
            'sha512',
            $payload['order_id'].$payload['status_code'].$payload['gross_amount'].'tenant-sandbox-signature-secret',
        );

        Http::fake([
            'https://api.sandbox.midtrans.com/v2/'.$attempt->provider_reference.'/status' => Http::response([
                'order_id' => $attempt->provider_reference,
                'transaction_status' => 'settlement',
                'payment_type' => 'qris',
                'gross_amount' => '3000.00',
                'currency' => 'IDR',
                'settlement_time' => now()->toDateTimeString(),
            ]),
        ]);

        $this->postJson(route('webhooks.midtrans'), $payload)
            ->assertOk()
            ->assertJsonPath('result', 'paid');

        $this->assertSame(OrderGatewayPaymentAttempt::STATUS_SETTLED, $attempt->fresh()->status);
        $this->assertSame('3000.00', $order->fresh()->paid_amount);
        $this->assertSame('4000.00', $order->fresh()->balanceDue());
        $this->assertSame(1, $order->payments()->count());

        app(RecordPayment::class)->handle(
            order: $order->fresh(),
            amount: '4000',
            method: $this->paymentMethod('cash'),
            user: $cashier,
        );

        $this->assertSame('7000.00', $order->fresh()->paid_amount);
        $this->assertSame('paid', $order->fresh()->payment_status->value);
        $this->assertSame(2, $order->payments()->count());
    }


    public function test_manual_confirmation_displays_selected_transfer_instructions_and_account_details(): void
    {
        $transfer = $this->paymentMethod('transfer');
        $transfer->forceFill([
            'name' => 'Transfer BCA',
            'bank_name' => 'BCA',
            'account_number' => '1234567890',
            'account_holder' => 'Laundry Owner',
            'instructions' => 'Cantumkan nomor invoice pada berita transfer.',
        ])->save();

        $this->actAsCashier();
        $bankAccount = $this->createBankAccount('BCA', '1234567890', 'Laundry Owner');

        Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->id)
            ->call('addToCart', $this->service->id)
            ->call('continueToSummary')
            ->call('continueToPayment')
            ->set('paymentLines', [[
                'amount' => '7000',
                'method' => (string) $transfer->getKey(),
                'bank_account_id' => (string) $bankAccount->getKey(),
                'reference' => '',
            ]])
            ->call('continueToConfirmation')
            ->assertSet('checkoutStep', 'confirmation')
            ->assertSee('Transfer BCA')
            ->assertSee('BCA')
            ->assertSee('1234567890')
            ->assertSee('Laundry Owner')
            ->assertSee('Cantumkan nomor invoice pada berita transfer.')
            ->assertSee('Pembayaran akan langsung dicatat ke rekening tujuan');
    }

    public function test_qris_status_404_keeps_gateway_attempt_pending(): void
    {
        $this->actAsCashier();
        $this->enableMidtrans();

        Http::preventStrayRequests();
        Http::fake([
            'https://api.sandbox.midtrans.com/v2/charge' => fn (Request $request) => Http::response([
                'status_code' => '201', 'transaction_id' => 'pos-pending-qris-transaction', 'order_id' => $request['transaction_details']['order_id'],
                'gross_amount' => '7000.00', 'currency' => 'IDR', 'payment_type' => 'qris', 'transaction_status' => 'pending',
                'actions' => [['name' => 'generate-qr-code', 'method' => 'GET', 'url' => 'https://api.sandbox.midtrans.com/v2/qris/pos-pending-qris-transaction/qr-code']],
                'qr_string' => '000201010212POSPENDINGQRIS', 'acquirer' => 'gopay',
            ], 201),
        ]);

        $page = Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->id)
            ->call('addToCart', $this->service->id)
            ->call('continueToSummary')
            ->call('continueToPayment')
            ->call('setPaymentChannel', 'gateway')
            ->call('continueToConfirmation')
            ->call('createOrder')
            ->assertHasNoErrors();

        $order = Order::query()->sole();
        $attempt = OrderGatewayPaymentAttempt::query()->sole();

        Http::fake([
            'https://api.sandbox.midtrans.com/v2/'.$attempt->provider_reference.'/status' => Http::response([
                'status_code' => '404',
                'status_message' => 'Payment not found',
            ], 404),
        ]);

        $page->call('refreshOrderResult')
            ->assertSee('Status pembayaran: Pending');

        $this->assertSame(OrderGatewayPaymentAttempt::STATUS_PENDING, $attempt->fresh()->status);
        $this->assertSame('0.00', $order->fresh()->paid_amount);
        $this->assertSame(0, $order->payments()->count());
    }



    public function test_pos_result_shows_receipt_preview_package_labels_and_prefilled_whatsapp_message(): void
    {
        $cashier = $this->actAsCashier();

        $page = Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->id)
            ->call('addToCart', $this->service->id)
            ->call('createOrder')
            ->assertHasNoErrors()
            ->assertSet('checkoutStep', 'result');

        $order = Order::query()->sole();
        $item = $order->items()->sole();
        $owner = User::factory()->for($this->tenant)->withRole('tenant_owner')->create();

        auth()->logout();

        app(ManageOrderPackages::class)->handle(
            order: $order,
            packages: [[
                'name' => 'Paket Harian',
                'item_ids' => [(int) $item->getKey()],
            ]],
            user: $owner,
        );

        $this->actingAs($cashier);
        Filament::setCurrentPanel('app');
        Filament::setTenant($this->branch);

        $package = $order->packages()->sole();

        $page->call('refreshOrderResult')
            ->assertSee('Pratinjau nota')
            ->assertSee(route('orders.receipt', $order), false)
            ->assertSee('Paket Harian')
            ->assertSee(route('orders.packages.label', ['order' => $order, 'package' => $package]), false)
            ->assertSee('Kirim via WhatsApp')
            ->assertSee('https://wa.me/6281234567890?text=', false);

        $whatsappUrl = $page->instance()->whatsappUrl($order);
        $this->assertNotNull($whatsappUrl);
        parse_str((string) parse_url($whatsappUrl, PHP_URL_QUERY), $query);
        $this->assertStringContainsString('FAKTUR ELEKTRONIK TRANSAKSI REGULER', $query['text']);
        $this->assertStringContainsString($order->invoice_no, $query['text']);
        $this->assertStringContainsString('Detail pesanan:', $query['text']);
        $this->assertStringContainsString('Detail biaya :', $query['text']);
        $this->assertStringContainsString('Sisa tagihan :', $query['text']);
        $this->assertStringContainsString('Status: Belum lunas', $query['text']);
        $this->assertStringContainsString(
            route('customer.orders.track', ['token' => $order->tracking_token]),
            $query['text'],
        );
    }

    public function test_pos_result_shows_default_production_package_after_completing_missing_customer_whatsapp_number(): void
    {
        $this->customer->update(['phone' => null]);
        $this->actAsCashier();

        Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->id)
            ->call('addToCart', $this->service->id)
            ->call('createOrder')
            ->assertHasErrors(['customerPhone'])
            ->set('customerPhone', '081234567890')
            ->call('saveCustomerPhone')
            ->assertHasNoErrors()
            ->call('createOrder')
            ->assertHasNoErrors()
            ->assertSee('PKG-01')
            ->assertSee('Paket Utama')
            ->assertDontSee('Belum ada paket produksi untuk order ini.')
            ->assertSee('wa.me');
    }



    public function test_cart_item_instructions_are_edited_through_the_filament_service_schema(): void
    {
        $this->actAsCashier();

        $component = Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->id)
            ->call('addToCart', $this->service->id);

        $lineKey = array_key_first($component->instance()->cart);

        $component
            ->assertSee('Tambah instruksi')
            ->call('editCartLine', $lineKey)
            ->set('serviceEditorData.notes', 'Pisahkan pakaian putih')
            ->call('saveServiceToCart')
            ->assertHasNoErrors()
            ->assertSee('Pisahkan pakaian putih')
            ->assertSee('Ubah instruksi');
    }


    public function test_pos_is_available_to_cashiers_with_order_create_permission_but_not_to_production_operators(): void
    {
        $cashier = $this->cashier();
        $this->actingAs($cashier);
        Filament::setCurrentPanel('app');
        Filament::setTenant($this->branch);

        $this->assertTrue(PointOfSale::canAccess());

        $operator = User::factory()->for($this->tenant)->withRole('operator')->create();
        $operator->branches()->attach($this->branch);
        $this->actingAs($operator);

        $this->assertFalse(PointOfSale::canAccess());
    }


}
