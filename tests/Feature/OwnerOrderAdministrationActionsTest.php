<?php

namespace Tests\Feature;

use App\Actions\Orders\ManageOrderAdjustment;
use App\Filament\App\Resources\Orders\Pages\ViewOrder as AppViewOrder;
use App\Filament\Owner\Resources\Orders\Pages\ViewOrder as OwnerViewOrder;
use App\Models\Branch;
use App\Models\ChartOfAccount;
use App\Models\Order;
use App\Models\OrderAdjustment;
use App\Models\OrderCancellationRequest;
use App\Models\Permission;
use App\Models\RolePermission;
use App\Models\Tenant;
use App\Models\User;
use DomainException;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class OwnerOrderAdministrationActionsTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Branch $branch;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        $this->branch = Branch::factory()->for($this->tenant)->create(['code' => 'PUSAT']);
        $this->owner = User::factory()->for($this->tenant)->withRole('tenant_owner')->create();

        $this->grant($this->owner, 'orders.view');

        $this->actingAs($this->owner);
        Filament::setCurrentPanel('owner');
        Filament::setTenant($this->tenant);
        Filament::bootCurrentPanel();
    }

    private function grant(User $user, string $slug): void
    {
        $permission = Permission::query()->firstOrCreate(
            ['slug' => $slug],
            ['name' => $slug, 'group' => 'Pesanan'],
        );

        RolePermission::query()->firstOrCreate([
            'tenant_id' => $this->tenant->id,
            'role' => $user->role,
            'permission_id' => $permission->id,
        ]);
    }

    public function test_owner_can_reject_a_pending_cancellation_from_the_order_detail_page(): void
    {
        $this->grant($this->owner, 'orders.cancel');

        $order = Order::factory()->for($this->branch)->create();
        $cashier = User::factory()->for($this->tenant)->withRole('cashier')->create();

        $request = $order->cancellationRequests()->create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->branch->id,
            'requested_by' => $cashier->id,
            'status' => OrderCancellationRequest::STATUS_PENDING,
            'reason' => 'Pelanggan berubah pikiran.',
            'requested_at' => now(),
        ]);

        Livewire::test(OwnerViewOrder::class, ['record' => $order->getKey()])
            ->assertOk()
            ->assertActionVisible('approveCancellation')
            ->assertActionVisible('rejectCancellation')
            ->callAction('rejectCancellation', data: [
                'reason' => 'Order tetap harus diproses.',
            ])
            ->assertNotified();

        $this->assertDatabaseHas('order_cancellation_requests', [
            'id' => $request->id,
            'status' => OrderCancellationRequest::STATUS_REJECTED,
            'reviewed_by' => $this->owner->id,
            'review_reason' => 'Order tetap harus diproses.',
        ]);
        $this->assertSame('received', $order->fresh()->status->value);
    }

    public function test_owner_can_cancel_an_unpaid_order_directly_without_a_pending_request(): void
    {
        $order = Order::factory()->for($this->branch)->create();

        Livewire::test(OwnerViewOrder::class, ['record' => $order->getKey()])
            ->assertOk()
            ->assertActionVisible('cancelOrder')
            ->callAction('cancelOrder', data: [
                'reason' => 'Pelanggan membatalkan lewat telepon.',
            ])
            ->assertNotified();

        $this->assertSame('cancelled', $order->fresh()->status->value);
        $this->assertSame('Pelanggan membatalkan lewat telepon.', $order->fresh()->cancel_reason);
    }

    public function test_owner_direct_cancel_closes_a_pending_cancellation_request(): void
    {
        $order = Order::factory()->for($this->branch)->create();
        $cashier = User::factory()->for($this->tenant)->withRole('cashier')->create();

        $request = $order->cancellationRequests()->create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->branch->id,
            'requested_by' => $cashier->id,
            'status' => OrderCancellationRequest::STATUS_PENDING,
            'reason' => 'Pelanggan berubah pikiran.',
            'requested_at' => now(),
        ]);

        Livewire::test(OwnerViewOrder::class, ['record' => $order->getKey()])
            ->assertOk()
            ->callAction('cancelOrder', data: [
                'reason' => 'Dibatalkan langsung oleh pemilik.',
            ])
            ->assertNotified();

        $this->assertSame('cancelled', $order->fresh()->status->value);
        // The pending request must not stay actionable after the order is
        // already cancelled; it is closed as superseded by the direct
        // cancellation, with the owner recorded as the reviewer.
        $this->assertDatabaseHas('order_cancellation_requests', [
            'id' => $request->id,
            'status' => OrderCancellationRequest::STATUS_SUPERSEDED,
            'reviewed_by' => $this->owner->id,
        ]);
    }

    public function test_owner_direct_cancel_action_is_hidden_for_a_paid_order(): void
    {
        $order = Order::factory()->for($this->branch)->create();
        $order->forceFill(['paid_amount' => '50000.00'])->save();

        Livewire::test(OwnerViewOrder::class, ['record' => $order->getKey()])
            ->assertOk()
            ->assertActionHidden('cancelOrder');
    }

    public function test_cancelled_order_detail_shows_who_cancelled_and_why(): void
    {
        $cashier = User::factory()->for($this->tenant)->withRole('cashier')->create(['name' => 'Kasir Pengaju']);
        $order = Order::factory()->for($this->branch)->create();
        $order->forceFill([
            'status' => 'cancelled',
            'cancelled_at' => now(),
            'cancelled_by' => $this->owner->id,
            'cancel_reason' => 'Pelanggan berubah pikiran.',
        ])->save();
        $order->cancellationRequests()->create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->branch->id,
            'requested_by' => $cashier->id,
            'reviewed_by' => $this->owner->id,
            'status' => OrderCancellationRequest::STATUS_APPROVED,
            'reason' => 'Pelanggan berubah pikiran.',
            'requested_at' => now(),
            'reviewed_at' => now(),
        ]);

        Livewire::test(OwnerViewOrder::class, ['record' => $order->getKey()])
            ->assertOk()
            ->assertSee('Pembatalan')
            ->assertSee('Dibatalkan Oleh')
            ->assertSee($this->owner->name)
            ->assertSee('Alasan Pembatalan')
            ->assertSee('Pelanggan berubah pikiran.')
            ->assertSee('Diajukan Oleh')
            ->assertSee('Kasir Pengaju')
            ->assertSee('Disetujui Oleh');
    }

    public function test_rejected_cancellation_request_is_visible_on_owner_and_app_order_detail(): void
    {
        $cashier = User::factory()->for($this->tenant)->withRole('cashier')->create(['name' => 'Kasir Pengaju']);
        $cashier->branches()->attach($this->branch->id, ['tenant_id' => $this->tenant->id]);
        $this->grant($cashier, 'orders.view');
        $this->owner->forceFill(['name' => 'Pemilik Penolak'])->save();

        $order = Order::factory()->for($this->branch)->create();
        $order->cancellationRequests()->create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->branch->id,
            'requested_by' => $cashier->id,
            'reviewed_by' => $this->owner->id,
            'status' => OrderCancellationRequest::STATUS_REJECTED,
            'reason' => 'Pelanggan salah pilih layanan dan minta dibatalkan.',
            'review_reason' => 'Order sudah masuk produksi, tetap harus diproses.',
            'requested_at' => '2027-01-02 08:15:00',
            'reviewed_at' => '2027-01-02 08:45:00',
        ]);

        // The order itself is not cancelled, but the rejected request must
        // still be visible so the owner/cashier can evaluate it.
        Livewire::test(OwnerViewOrder::class, ['record' => $order->getKey()])
            ->assertOk()
            ->assertSee('Pembatalan')
            ->assertSee('Riwayat Pengajuan Pembatalan')
            ->assertSee('Ditolak')
            ->assertSee('Diajukan Oleh')
            ->assertSee('Kasir Pengaju')
            ->assertSee('Waktu Pengajuan')
            ->assertSee('02 Jan 2027 08:15')
            ->assertSee('Alasan Pengajuan')
            ->assertSee('Pelanggan salah pilih layanan dan minta dibatalkan.')
            ->assertSee('Ditolak Oleh')
            ->assertSee('Pemilik Penolak')
            ->assertSee('Waktu Peninjauan')
            ->assertSee('02 Jan 2027 08:45')
            ->assertSee('Alasan Penolakan')
            ->assertSee('Order sudah masuk produksi, tetap harus diproses.');

        $this->actingAs($cashier);
        Filament::setCurrentPanel('app');
        Filament::setTenant($this->branch);
        Filament::bootCurrentPanel();

        Livewire::test(AppViewOrder::class, ['record' => $order->getKey()])
            ->assertOk()
            ->assertSee('Riwayat Pengajuan Pembatalan')
            ->assertSee('Ditolak')
            ->assertSee('Kasir Pengaju')
            ->assertSee('Pelanggan salah pilih layanan dan minta dibatalkan.')
            ->assertSee('Ditolak Oleh')
            ->assertSee('Pemilik Penolak')
            ->assertSee('Alasan Penolakan')
            ->assertSee('Order sudah masuk produksi, tetap harus diproses.');
    }

    public function test_pending_cancellation_request_is_visible_on_order_detail(): void
    {
        $cashier = User::factory()->for($this->tenant)->withRole('cashier')->create(['name' => 'Kasir Pengaju']);
        $order = Order::factory()->for($this->branch)->create();
        $order->cancellationRequests()->create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->branch->id,
            'requested_by' => $cashier->id,
            'status' => OrderCancellationRequest::STATUS_PENDING,
            'reason' => 'Pelanggan berubah pikiran sebelum dicuci.',
            'requested_at' => '2027-01-02 09:05:00',
        ]);

        Livewire::test(OwnerViewOrder::class, ['record' => $order->getKey()])
            ->assertOk()
            ->assertSee('Riwayat Pengajuan Pembatalan')
            ->assertSee('Menunggu Persetujuan')
            ->assertSee('Diajukan Oleh')
            ->assertSee('Kasir Pengaju')
            ->assertSee('02 Jan 2027 09:05')
            ->assertSee('Pelanggan berubah pikiran sebelum dicuci.')
            ->assertDontSee('Alasan Penolakan');
    }

    public function test_cancellation_request_history_shows_rejected_then_approved_requests(): void
    {
        $cashier = User::factory()->for($this->tenant)->withRole('cashier')->create(['name' => 'Kasir Pengaju']);
        $order = Order::factory()->for($this->branch)->create();
        $order->forceFill([
            'status' => 'cancelled',
            'cancelled_at' => '2027-01-02 10:00:00',
            'cancelled_by' => $this->owner->id,
            'cancel_reason' => 'Pelanggan tetap minta batal.',
        ])->save();
        $order->cancellationRequests()->create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->branch->id,
            'requested_by' => $cashier->id,
            'reviewed_by' => $this->owner->id,
            'status' => OrderCancellationRequest::STATUS_REJECTED,
            'reason' => 'Pengajuan pertama kasir.',
            'review_reason' => 'Coba tawarkan ganti layanan dulu.',
            'requested_at' => '2027-01-02 08:00:00',
            'reviewed_at' => '2027-01-02 08:30:00',
        ]);
        $order->cancellationRequests()->create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->branch->id,
            'requested_by' => $cashier->id,
            'reviewed_by' => $this->owner->id,
            'status' => OrderCancellationRequest::STATUS_APPROVED,
            'reason' => 'Pelanggan tetap minta batal.',
            'requested_at' => '2027-01-02 09:30:00',
            'reviewed_at' => '2027-01-02 10:00:00',
        ]);

        Livewire::test(OwnerViewOrder::class, ['record' => $order->getKey()])
            ->assertOk()
            ->assertSee('Dibatalkan Oleh')
            ->assertSee('Pengajuan pertama kasir.')
            ->assertSee('Coba tawarkan ganti layanan dulu.')
            ->assertSee('Disetujui Oleh')
            ->assertSee('Pelanggan tetap minta batal.');
    }

    public function test_directly_cancelled_order_without_request_shows_no_fake_requester(): void
    {
        $order = Order::factory()->for($this->branch)->create();
        $order->forceFill([
            'status' => 'cancelled',
            'cancelled_at' => '2027-01-02 11:20:00',
            'cancelled_by' => $this->owner->id,
            'cancel_reason' => 'Dibatalkan langsung oleh pemilik.',
        ])->save();

        Livewire::test(OwnerViewOrder::class, ['record' => $order->getKey()])
            ->assertOk()
            ->assertSee('Pembatalan')
            ->assertSee('Dibatalkan Oleh')
            ->assertSee($this->owner->name)
            ->assertSee('Waktu Dibatalkan')
            ->assertSee('02 Jan 2027 11:20')
            ->assertSee('Alasan Pembatalan')
            ->assertSee('Dibatalkan langsung oleh pemilik.')
            ->assertDontSee('Riwayat Pengajuan Pembatalan')
            ->assertDontSee('Diajukan Oleh');
    }

    public function test_order_without_cancellation_activity_shows_no_cancellation_block(): void
    {
        $order = Order::factory()->for($this->branch)->create();

        Livewire::test(OwnerViewOrder::class, ['record' => $order->getKey()])
            ->assertOk()
            ->assertDontSee('Riwayat Pengajuan Pembatalan')
            ->assertDontSee('Diajukan Oleh')
            ->assertDontSee('Dibatalkan Oleh');
    }

    public function test_owner_can_approve_refund_or_compensation_from_the_order_detail_page(): void
    {
        $this->assertTrue($this->owner->hasPermissionTo('finance.manage'));
        $this->assertTrue($this->owner->hasPermissionTo('finance.view'));
        $this->assertFalse(
            RolePermission::query()
                ->where('tenant_id', $this->tenant->id)
                ->where('role', 'tenant_owner')
                ->whereHas('permission', fn ($query) => $query->where('slug', 'finance.manage'))
                ->exists(),
        );

        $order = Order::factory()->for($this->branch)->create();

        $adjustment = $order->adjustments()->create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->branch->id,
            'type' => OrderAdjustment::TYPE_COMPENSATION,
            'status' => OrderAdjustment::STATUS_PENDING,
            'requested_amount' => '10000.00',
            'reason' => 'Kompensasi atas kerusakan pakaian.',
            'requested_by' => User::factory()->for($this->tenant)->withRole('cashier')->create()->id,
            'requested_at' => now(),
        ]);

        Livewire::test(OwnerViewOrder::class, ['record' => $order->getKey()])
            ->assertOk()
            ->assertActionVisible('approveAdjustment')
            ->assertActionVisible('rejectAdjustment')
            ->assertActionVisible('adjustmentHistory')
            ->callAction('approveAdjustment', data: [
                'adjustment_id' => $adjustment->id,
                'approved_amount' => '8500',
            ])
            ->assertNotified();

        $this->assertDatabaseHas('order_adjustments', [
            'id' => $adjustment->id,
            'status' => OrderAdjustment::STATUS_APPROVED,
            'approved_amount' => '8500.00',
            'approved_by' => $this->owner->id,
        ]);
    }
    public function test_requester_with_finance_manage_is_automatically_approved_without_a_second_review(): void
    {
        $manager = User::factory()->for($this->tenant)->withRole('branch_manager')->create();
        $manager->branches()->attach($this->branch->id, ['tenant_id' => $this->tenant->id]);
        $this->grant($manager, 'finance.manage');

        $order = Order::factory()->for($this->branch)->create();

        $this->actingAs($manager);

        $adjustment = app(ManageOrderAdjustment::class)->request(
            order: $order,
            type: OrderAdjustment::TYPE_COMPENSATION,
            amount: '8500',
            reason: 'Kompensasi disetujui langsung oleh pengaju yang berwenang.',
            user: $manager,
        );

        $this->assertSame(OrderAdjustment::STATUS_APPROVED, $adjustment->status);
        $this->assertSame('8500.00', $adjustment->approved_amount);
        $this->assertSame($manager->id, $adjustment->requested_by);
        $this->assertSame($manager->id, $adjustment->approved_by);
        $this->assertNotNull($adjustment->approved_at);
    }

    public function test_branch_manager_with_finance_manage_can_review_another_users_pending_adjustment(): void
    {
        $manager = User::factory()->for($this->tenant)->withRole('branch_manager')->create();
        $manager->branches()->attach($this->branch->id, ['tenant_id' => $this->tenant->id]);
        $this->grant($manager, 'finance.manage');

        $cashier = User::factory()->for($this->tenant)->withRole('cashier')->create();
        $cashier->branches()->attach($this->branch->id, ['tenant_id' => $this->tenant->id]);

        $order = Order::factory()->for($this->branch)->create();

        $this->actingAs($cashier);
        $adjustment = app(ManageOrderAdjustment::class)->request(
            order: $order,
            type: OrderAdjustment::TYPE_COMPENSATION,
            amount: '10000',
            reason: 'Pengajuan kompensasi oleh kasir.',
            user: $cashier,
        );

        $this->assertSame(OrderAdjustment::STATUS_PENDING, $adjustment->status);

        $this->actingAs($manager);
        $approved = app(ManageOrderAdjustment::class)->approve($adjustment, '9000', $manager);

        $this->assertSame(OrderAdjustment::STATUS_APPROVED, $approved->status);
        $this->assertSame('9000.00', $approved->approved_amount);
        $this->assertSame($manager->id, $approved->approved_by);
    }

    public function test_branch_manager_without_finance_manage_cannot_approve_adjustments(): void
    {
        $manager = User::factory()->for($this->tenant)->withRole('branch_manager')->create();
        $manager->branches()->attach($this->branch->id, ['tenant_id' => $this->tenant->id]);

        $cashier = User::factory()->for($this->tenant)->withRole('cashier')->create();
        $cashier->branches()->attach($this->branch->id, ['tenant_id' => $this->tenant->id]);

        $order = Order::factory()->for($this->branch)->create();
        $adjustment = $order->adjustments()->create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->branch->id,
            'type' => OrderAdjustment::TYPE_COMPENSATION,
            'status' => OrderAdjustment::STATUS_PENDING,
            'requested_amount' => '10000.00',
            'reason' => 'Pengajuan kompensasi.',
            'requested_by' => $cashier->id,
            'requested_at' => now(),
        ]);

        $this->actingAs($manager);

        try {
            app(ManageOrderAdjustment::class)->approve($adjustment, '9000', $manager);
            $this->fail('Manager tanpa finance.manage tidak boleh menyetujui penyesuaian.');
        } catch (DomainException $exception) {
            $this->assertSame('Anda tidak memiliki izin untuk mengelola penyesuaian order.', $exception->getMessage());
        }

        $this->assertDatabaseHas('order_adjustments', [
            'id' => $adjustment->id,
            'status' => OrderAdjustment::STATUS_PENDING,
            'approved_by' => null,
        ]);
    }

    public function test_filament_app_order_page_shows_success_when_authorized_requester_is_auto_approved(): void
    {
        $manager = User::factory()->for($this->tenant)->withRole('branch_manager')->create();
        $manager->branches()->attach($this->branch->id, ['tenant_id' => $this->tenant->id]);
        $this->grant($manager, 'orders.view');
        $this->grant($manager, 'finance.manage');

        $order = Order::factory()->for($this->branch)->create();

        $this->actingAs($manager);
        Filament::setCurrentPanel('app');
        Filament::setTenant($this->branch);
        Filament::bootCurrentPanel();

        Livewire::test(AppViewOrder::class, ['record' => $order->getKey()])
            ->assertOk()
            ->callAction('requestAdjustment', data: [
                'type' => OrderAdjustment::TYPE_COMPENSATION,
                'amount' => '8500',
                'reason' => 'Kompensasi disetujui langsung oleh manajer.',
            ])
            ->assertNotified('Pengajuan langsung disetujui');

        $this->assertDatabaseHas('order_adjustments', [
            'order_id' => $order->id,
            'status' => OrderAdjustment::STATUS_APPROVED,
            'requested_by' => $manager->id,
            'approved_by' => $manager->id,
            'approved_amount' => '8500.00',
        ]);
    }


    public function test_cashier_with_finance_manage_can_review_pending_adjustments(): void
    {
        $cashier = User::factory()->for($this->tenant)->withRole('cashier')->create();
        $cashier->branches()->attach($this->branch->id, ['tenant_id' => $this->tenant->id]);

        $order = Order::factory()->for($this->branch)->create();

        $requester = User::factory()->for($this->tenant)->withRole('cashier')->create();
        $requester->branches()->attach($this->branch->id, ['tenant_id' => $this->tenant->id]);

        $firstAdjustment = $order->adjustments()->create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->branch->id,
            'type' => OrderAdjustment::TYPE_COMPENSATION,
            'status' => OrderAdjustment::STATUS_PENDING,
            'requested_amount' => '10000.00',
            'reason' => 'Pengajuan untuk diuji persetujuannya.',
            'requested_by' => $requester->id,
            'requested_at' => now(),
        ]);

        $secondAdjustment = $order->adjustments()->create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->branch->id,
            'type' => OrderAdjustment::TYPE_COMPENSATION,
            'status' => OrderAdjustment::STATUS_PENDING,
            'requested_amount' => '5000.00',
            'reason' => 'Pengajuan untuk diuji penolakannya.',
            'requested_by' => $requester->id,
            'requested_at' => now(),
        ]);

        $this->grant($cashier, 'finance.manage');
        $this->actingAs($cashier);

        $approved = app(ManageOrderAdjustment::class)->approve($firstAdjustment, '9000', $cashier);

        $this->assertSame(OrderAdjustment::STATUS_APPROVED, $approved->status);
        $this->assertSame($cashier->id, $approved->approved_by);

        $rejected = app(ManageOrderAdjustment::class)->reject(
            $secondAdjustment,
            'Tidak memenuhi kebijakan kompensasi.',
            $cashier,
        );

        $this->assertSame(OrderAdjustment::STATUS_REJECTED, $rejected->status);
        $this->assertSame($cashier->id, $rejected->approved_by);
    }

    public function test_expired_subscription_keeps_order_adjustment_reviews_read_only_and_notifies_the_owner(): void
    {
        $this->grant($this->owner, 'finance.manage');

        $order = Order::factory()->for($this->branch)->create();

        $approvedAttempt = $order->adjustments()->create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->branch->id,
            'type' => OrderAdjustment::TYPE_COMPENSATION,
            'status' => OrderAdjustment::STATUS_PENDING,
            'requested_amount' => '10000.00',
            'reason' => 'Pengajuan yang tidak boleh disetujui setelah langganan habis.',
            'requested_by' => User::factory()->for($this->tenant)->withRole('cashier')->create()->id,
            'requested_at' => now(),
        ]);

        $rejectedAttempt = $order->adjustments()->create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->branch->id,
            'type' => OrderAdjustment::TYPE_COMPENSATION,
            'status' => OrderAdjustment::STATUS_PENDING,
            'requested_amount' => '5000.00',
            'reason' => 'Pengajuan yang tidak boleh ditolak setelah langganan habis.',
            'requested_by' => User::factory()->for($this->tenant)->withRole('cashier')->create()->id,
            'requested_at' => now(),
        ]);

        $this->tenant->update(['subscription_ends_at' => now()->subDay()]);

        $page = Livewire::test(OwnerViewOrder::class, ['record' => $order->getKey()])
            ->assertOk()
            ->callAction('approveAdjustment', data: [
                'adjustment_id' => $approvedAttempt->id,
                'approved_amount' => '10000',
            ])
            ->assertNotified('Gagal');

        $page->callAction('rejectAdjustment', data: [
            'adjustment_id' => $rejectedAttempt->id,
            'rejection_reason' => 'Tidak dapat diproses karena langganan telah berakhir.',
        ])->assertNotified('Gagal');

        $this->assertDatabaseHas('order_adjustments', [
            'id' => $approvedAttempt->id,
            'status' => OrderAdjustment::STATUS_PENDING,
            'approved_by' => null,
        ]);
        $this->assertDatabaseHas('order_adjustments', [
            'id' => $rejectedAttempt->id,
            'status' => OrderAdjustment::STATUS_PENDING,
            'approved_by' => null,
            'rejected_at' => null,
        ]);
    }

    public function test_pay_adjustment_picker_only_offers_active_leaf_expense_accounts(): void
    {
        $this->grant($this->owner, 'finance.manage');

        $groupAccount = ChartOfAccount::query()->create([
            'tenant_id' => $this->tenant->id,
            'code' => '6000',
            'name' => 'Beban Operasional',
            'account_type' => 'expense',
            'is_group' => true,
            'is_active' => true,
        ]);

        $leafAccount = ChartOfAccount::query()->create([
            'tenant_id' => $this->tenant->id,
            'parent_id' => $groupAccount->id,
            'code' => '6100',
            'name' => 'Beban Kompensasi Pelanggan',
            'account_type' => 'expense',
            'is_group' => false,
            'is_active' => true,
        ]);

        $inactiveLeafAccount = ChartOfAccount::query()->create([
            'tenant_id' => $this->tenant->id,
            'parent_id' => $groupAccount->id,
            'code' => '6200',
            'name' => 'Beban Kompensasi Tidak Aktif',
            'account_type' => 'expense',
            'is_group' => false,
            'is_active' => false,
        ]);

        $order = Order::factory()->for($this->branch)->create();

        $adjustment = $order->adjustments()->create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->branch->id,
            'type' => OrderAdjustment::TYPE_COMPENSATION,
            'status' => OrderAdjustment::STATUS_APPROVED,
            'requested_amount' => '10000.00',
            'approved_amount' => '10000.00',
            'reason' => 'Kompensasi yang siap dibayarkan.',
            'requested_by' => $this->owner->id,
            'approved_by' => $this->owner->id,
            'requested_at' => now(),
            'approved_at' => now(),
        ]);

        Livewire::test(OwnerViewOrder::class, ['record' => $order->getKey()])
            ->assertOk()
            ->mountAction('payAdjustment')
            ->fillForm(['adjustment_id' => $adjustment->id])
            ->assertFormFieldExists('expense_account_id', function (Select $field) use ($groupAccount, $leafAccount, $inactiveLeafAccount): bool {
                $options = $field->getOptions();

                return array_key_exists($leafAccount->id, $options)
                    && ! array_key_exists($groupAccount->id, $options)
                    && ! array_key_exists($inactiveLeafAccount->id, $options)
                    && $options[$leafAccount->id] === '6000 — Beban Operasional / 6100 — Beban Kompensasi Pelanggan';
            });

        $this->assertDatabaseHas('chart_of_accounts', ['id' => $groupAccount->id]);
        $this->assertDatabaseHas('chart_of_accounts', ['id' => $leafAccount->id]);
        $this->assertDatabaseHas('chart_of_accounts', ['id' => $inactiveLeafAccount->id]);
    }



    public function test_expired_subscription_still_blocks_compensation_payouts(): void
    {
        $this->grant($this->owner, 'finance.manage');

        $order = Order::factory()->for($this->branch)->create();
        $adjustment = $order->adjustments()->create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->branch->id,
            'type' => OrderAdjustment::TYPE_COMPENSATION,
            'status' => OrderAdjustment::STATUS_APPROVED,
            'requested_amount' => '10000.00',
            'approved_amount' => '10000.00',
            'reason' => 'Kompensasi yang disetujui sebelum langganan berakhir.',
            'requested_by' => $this->owner->id,
            'approved_by' => $this->owner->id,
            'requested_at' => now()->subDays(2),
            'approved_at' => now()->subDay(),
        ]);

        $this->tenant->update(['subscription_ends_at' => now()->subDay()]);

        try {
            app(ManageOrderAdjustment::class)->markPaid($adjustment, $this->owner);
            $this->fail('Payout kompensasi harus tetap diblokir setelah langganan berakhir.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('langganan', mb_strtolower($exception->getMessage()));
        }

        $this->assertDatabaseHas('order_adjustments', [
            'id' => $adjustment->id,
            'status' => OrderAdjustment::STATUS_APPROVED,
            'expense_id' => null,
            'paid_by' => null,
            'paid_at' => null,
        ]);
    }

    public function test_cashier_with_finance_manage_cannot_pay_approved_refund_adjustments(): void
    {
        $cashier = User::factory()->for($this->tenant)->withRole('cashier')->create();
        $cashier->branches()->attach($this->branch->id, ['tenant_id' => $this->tenant->id]);
        $this->grant($cashier, 'orders.view');
        $this->grant($cashier, 'finance.manage');

        $order = Order::factory()->for($this->branch)->create();
        $adjustment = $order->adjustments()->create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->branch->id,
            'type' => OrderAdjustment::TYPE_REFUND,
            'status' => OrderAdjustment::STATUS_APPROVED,
            'requested_amount' => '10000.00',
            'approved_amount' => '10000.00',
            'reason' => 'Refund yang telah disetujui.',
            'requested_by' => $this->owner->id,
            'approved_by' => $this->owner->id,
            'requested_at' => now(),
            'approved_at' => now(),
        ]);

        $this->actingAs($cashier);
        Filament::setCurrentPanel('app');
        Filament::setTenant($this->branch);
        Filament::bootCurrentPanel();

        Livewire::test(AppViewOrder::class, ['record' => $order->getKey()])
            ->assertOk()
            ->assertActionHidden('payAdjustment');

        try {
            app(ManageOrderAdjustment::class)->markPaid($adjustment, $cashier);
            $this->fail('Kasir tidak boleh merealisasikan pembayaran refund.');
        } catch (DomainException $exception) {
            $this->assertSame(
                'Hanya owner atau manajer cabang yang dapat merealisasikan pembayaran refund atau kompensasi.',
                $exception->getMessage(),
            );
        }

        $this->assertDatabaseHas('order_adjustments', [
            'id' => $adjustment->id,
            'status' => OrderAdjustment::STATUS_APPROVED,
            'payment_id' => null,
            'paid_by' => null,
            'paid_at' => null,
        ]);
    }

    public function test_operator_with_finance_manage_cannot_see_adjustment_review_actions(): void
    {
        $operator = User::factory()->for($this->tenant)->withRole('operator')->create();
        $operator->branches()->attach($this->branch->id, ['tenant_id' => $this->tenant->id]);
        $this->grant($operator, 'orders.view');
        $this->grant($operator, 'finance.manage');

        $order = Order::factory()->for($this->branch)->create();
        $order->adjustments()->create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->branch->id,
            'type' => OrderAdjustment::TYPE_COMPENSATION,
            'status' => OrderAdjustment::STATUS_PENDING,
            'requested_amount' => '10000.00',
            'reason' => 'Pengajuan kompensasi untuk menguji batas role operator.',
            'requested_by' => $this->owner->id,
            'requested_at' => now(),
        ]);

        // The Order pages are the cashier's workspace: operators cannot open
        // them at all, and finance.manage does not grant access either, so
        // the adjustment review actions are unreachable for operators.
        $this->actingAs($operator)
            ->get('/app/PUSAT/orders/'.$order->getKey())
            ->assertForbidden();
    }

}
