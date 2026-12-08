<?php

namespace Tests\Feature;

use App\Actions\Accounting\CreateJournal;
use App\Actions\Accounting\EnsureDefaultChartOfAccounts;
use App\Actions\TenantDataReset\ResetTenantData;
use App\Models\Branch;
use App\Models\ChartOfAccount;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemPhoto;
use App\Models\Payment;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\TenantResetLog;
use App\Models\User;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TenantDataResetTest extends TestCase
{
    use RefreshDatabase;

    public function test_transactions_only_purges_order_data_and_preserves_cash_book_balance(): void
    {
        Storage::fake('local');

        [$tenant, $branch, $owner, $order, $payment, $cashAccount] = $this->makePaidOrderWithJournals();
        $item = $order->items()->firstOrFail();
        $progressId = DB::table('order_item_progress')->insertGetId([
            'tenant_id' => $tenant->id,
            'order_id' => $order->id,
            'order_item_id' => $item->id,
            'status' => 'received',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $statusLogId = DB::table('order_item_status_logs')->insertGetId([
            'tenant_id' => $tenant->id,
            'order_id' => $order->id,
            'order_item_id' => $item->id,
            'user_id' => $owner->id,
            'from_status' => null,
            'to_status' => 'received',
            'note' => 'Initial status',
            'created_at' => now(),
        ]);
        $loyaltyRuleId = DB::table('loyalty_point_rules')->insertGetId([
            'tenant_id' => $tenant->id,
            'branch_id' => $branch->id,
            'name' => 'Test loyalty rule',
            'target_type' => 'transaction',
            'member_tier_id' => null,
            'amount_step' => '10000.00',
            'points_per_step' => 1,
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDay(),
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $loyaltyLotId = DB::table('loyalty_point_lots')->insertGetId([
            'tenant_id' => $tenant->id,
            'customer_id' => $order->customer_id,
            'loyalty_point_rule_id' => $loyaltyRuleId,
            'transaction_id' => $order->id,
            'points_awarded' => 5,
            'points_remaining' => 5,
            'expires_at' => now()->addYear(),
            'expired_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $photoPath = 'order-item-photos/'.$tenant->id.'/'.$order->id.'/'.$item->id.'/photo.webp';
        $thumbnailPath = 'order-item-photos/'.$tenant->id.'/'.$order->id.'/'.$item->id.'/photo.thumb.webp';

        Storage::disk('local')->put($photoPath, 'photo');
        Storage::disk('local')->put($thumbnailPath, 'thumbnail');

        $photo = OrderItemPhoto::query()->create([
            'tenant_id' => $tenant->id,
            'order_id' => $order->id,
            'order_item_id' => $item->id,
            'uploaded_by' => $owner->id,
            'disk' => 'local',
            'path' => $photoPath,
            'thumbnail_path' => $thumbnailPath,
            'original_name' => 'photo.png',
            'mime_type' => 'image/png',
            'size_bytes' => 5,
            'width' => 10,
            'height' => 10,
        ]);

        app(CreateJournal::class)->handle(
            tenantId: $tenant->id,
            branchId: $branch->id,
            journalDate: now(),
            referenceType: null,
            referenceId: null,
            description: 'Beban operasional yang harus tetap ada',
            entries: [
                ['account_code' => '5000', 'debit' => '2000.00', 'credit' => '0.00'],
                ['account_code' => '1000', 'debit' => '0.00', 'credit' => '2000.00'],
            ],
            createdBy: $owner->id,
        );

        $this->actingAs($owner);

        $log = app(ResetTenantData::class)->handle(
            actor: $owner,
            scope: TenantResetLog::SCOPE_TRANSACTIONS_ONLY,
        );

        $this->assertDatabaseMissing('orders', ['tenant_id' => $tenant->id, 'id' => $order->id]);
        $this->assertDatabaseMissing('order_items', ['id' => $item->id]);
        $this->assertDatabaseMissing('order_item_progress', ['id' => $progressId]);
        $this->assertDatabaseMissing('order_item_status_logs', ['id' => $statusLogId]);
        $this->assertDatabaseMissing('loyalty_point_lots', ['id' => $loyaltyLotId]);
        $this->assertDatabaseMissing('order_item_photos', ['id' => $photo->id]);
        Storage::disk('local')->assertMissing($photoPath);
        Storage::disk('local')->assertMissing($thumbnailPath);
        $this->assertDatabaseMissing('payments', ['id' => $payment->id]);
        $this->assertDatabaseHas('journals', [
            'tenant_id' => $tenant->id,
            'description' => 'Beban operasional yang harus tetap ada',
        ]);
        $this->assertDatabaseHas('tenant_reset_logs', [
            'id' => $log->id,
            'tenant_id' => $tenant->id,
            'reset_scope' => TenantResetLog::SCOPE_TRANSACTIONS_ONLY,
        ]);

        $cashBalance = DB::table('journal_entries')
            ->join('journals', 'journals.id', '=', 'journal_entries.journal_id')
            ->where('journals.tenant_id', $tenant->id)
            ->where('journal_entries.coa_id', $cashAccount->id)
            ->selectRaw('SUM(journal_entries.debit - journal_entries.credit) as balance')
            ->value('balance');

        $this->assertEquals(48000.00, round((float) $cashBalance, 2));
        $this->assertGreaterThan(0, $log->records_purged_count);
        $this->assertArrayHasKey('journal_entries', $log->details['deleted_by_table']);
    }

    public function test_full_financial_reset_rebuilds_opening_balances_from_owner_input(): void
    {
        [$tenant, , $owner, $order, $payment, $cashAccount] = $this->makePaidOrderWithJournals();
        $item = $order->items()->firstOrFail();

        $reset = app(ResetTenantData::class);
        $accounts = $reset->availableOpeningBalanceAccounts($tenant->id);
        $openingBalances = array_map(
            fn (ChartOfAccount $account): array => [
                'coa_id' => (string) $account->getKey(),
                'amount' => (int) $account->getKey() === (int) $cashAccount->getKey() ? '12345.67' : '0.00',
            ],
            $accounts,
        );

        $this->actingAs($owner);

        $log = $reset->handle(
            actor: $owner,
            scope: TenantResetLog::SCOPE_FULL_FINANCIALS,
            openingBalances: $openingBalances,
        );

        $this->assertDatabaseMissing('orders', ['tenant_id' => $tenant->id, 'id' => $order->id]);
        $this->assertDatabaseMissing('payments', ['id' => $payment->id]);
        $this->assertDatabaseMissing('order_items', ['id' => $item->id]);
        $this->assertDatabaseHas('journals', [
            'tenant_id' => $tenant->id,
            'reference_type' => 'tenant_reset_opening_balance_'.$log->id,
            'reference_id' => $cashAccount->id,
        ]);
        $this->assertSame(1, DB::table('journals')->where('tenant_id', $tenant->id)->count());
        $this->assertSame(2, DB::table('journal_entries')->where('tenant_id', $tenant->id)->count());

        $cashBalance = DB::table('journal_entries')
            ->join('journals', 'journals.id', '=', 'journal_entries.journal_id')
            ->where('journals.tenant_id', $tenant->id)
            ->where('journal_entries.coa_id', $cashAccount->id)
            ->selectRaw('SUM(journal_entries.debit - journal_entries.credit) as balance')
            ->value('balance');

        $this->assertEquals(12345.67, round((float) $cashBalance, 2));
        $this->assertSame(TenantResetLog::SCOPE_FULL_FINANCIALS, $log->reset_scope);
    }

    public function test_reset_only_removes_records_belonging_to_the_owners_tenant(): void
    {
        [$tenant, , $owner, $order, $payment] = $this->makePaidOrderWithJournals();

        // Build the foreign tenant fixture without the first tenant's authenticated owner.
        auth()->logout();

        [$foreignTenant, , , $foreignOrder, $foreignPayment] = $this->makePaidOrderWithJournals();

        $this->actingAs($owner);

        app(ResetTenantData::class)->handle(
            actor: $owner,
            scope: TenantResetLog::SCOPE_TRANSACTIONS_ONLY,
        );

        $this->assertDatabaseMissing('orders', [
            'tenant_id' => $tenant->id,
            'id' => $order->id,
        ]);
        $this->assertDatabaseMissing('payments', [
            'tenant_id' => $tenant->id,
            'id' => $payment->id,
        ]);
        $this->assertDatabaseHas('orders', [
            'tenant_id' => $foreignTenant->id,
            'id' => $foreignOrder->id,
        ]);
        $this->assertDatabaseHas('payments', [
            'tenant_id' => $foreignTenant->id,
            'id' => $foreignPayment->id,
        ]);
    }

    public function test_reset_is_blocked_while_an_order_is_active(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $customer = Customer::factory()->for($tenant)->create();
        $owner = $this->makeOwner($tenant);

        $order = Order::factory()->for($branch)->for($customer)->create([
            'tenant_id' => $tenant->id,
            'status' => 'received',
            'payment_status' => 'unpaid',
            'paid_amount' => '0.00',
        ]);

        $this->actingAs($owner);

        try {
            app(ResetTenantData::class)->handle(
                actor: $owner,
                scope: TenantResetLog::SCOPE_TRANSACTIONS_ONLY,
            );

            $this->fail('Reset must be blocked while an order is active.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('order yang belum selesai', $exception->getMessage());
        }

        $this->assertDatabaseHas('orders', ['tenant_id' => $tenant->id, 'id' => $order->id]);
        $this->assertDatabaseCount('tenant_reset_logs', 0);
    }

    public function test_full_financial_reset_is_blocked_while_customer_deposit_is_outstanding(): void
    {
        $tenant = Tenant::factory()->create();
        $owner = $this->makeOwner($tenant);

        Customer::factory()->for($tenant)->create([
            'deposit_balance' => '10000.00',
        ]);

        $this->actingAs($owner);

        try {
            app(ResetTenantData::class)->handle(
                actor: $owner,
                scope: TenantResetLog::SCOPE_FULL_FINANCIALS,
            );

            $this->fail('Full financial reset must preserve outstanding customer deposits.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('saldo deposit', $exception->getMessage());
        }

        $this->assertDatabaseCount('tenant_reset_logs', 0);
    }

    /**
     * @return array{0: Tenant, 1: Branch, 2: User, 3: Order, 4: Payment, 5: ChartOfAccount}
     */
    private function makePaidOrderWithJournals(): array
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $customer = Customer::factory()->for($tenant)->create();
        $service = Service::factory()->for($tenant)->create();
        $owner = $this->makeOwner($tenant);

        app(EnsureDefaultChartOfAccounts::class)->handle($tenant->id);

        $cashAccount = ChartOfAccount::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenant->id)
            ->where('code', '1000')
            ->whereNull('branch_id')
            ->firstOrFail();

        $order = Order::factory()->for($branch)->for($customer)->create([
            'tenant_id' => $tenant->id,
            'status' => 'completed',
            'payment_status' => 'paid',
            'paid_amount' => '50000.00',
        ]);

        OrderItem::factory()->for($order)->for($service)->create();

        $payment = Payment::factory()->for($order)->create([
            'tenant_id' => $tenant->id,
            'branch_id' => $branch->id,
            'amount' => '50000.00',
        ]);

        $this->actingAs($owner);

        app(CreateJournal::class)->handle(
            tenantId: $tenant->id,
            branchId: $branch->id,
            journalDate: now(),
            referenceType: 'order',
            referenceId: $order->id,
            description: 'Pendapatan order '.$order->invoice_no,
            entries: [
                ['account_code' => '1100', 'debit' => '50000.00', 'credit' => '0.00'],
                ['account_code' => '4000', 'debit' => '0.00', 'credit' => '50000.00'],
            ],
            createdBy: $owner->id,
        );

        app(CreateJournal::class)->handle(
            tenantId: $tenant->id,
            branchId: $branch->id,
            journalDate: now(),
            referenceType: 'payment',
            referenceId: $payment->id,
            description: 'Pembayaran order '.$order->invoice_no,
            entries: [
                ['account_code' => '1000', 'debit' => '50000.00', 'credit' => '0.00'],
                ['account_code' => '1100', 'debit' => '0.00', 'credit' => '50000.00'],
            ],
            createdBy: $owner->id,
        );

        return [$tenant, $branch, $owner, $order, $payment, $cashAccount];
    }

    private function makeOwner(Tenant $tenant): User
    {
        return User::factory()->for($tenant)->withRole('tenant_owner')->create();
    }
}
