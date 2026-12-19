<?php

namespace Tests\Feature;

use App\Filament\Owner\Resources\StockMovements\Pages\CreateStockPurchase;
use App\Filament\Owner\Resources\StockMovements\StockMovementResource;
use App\Actions\Inventory\RecordStockPurchase;
use App\Models\BankAccount;
use App\Models\Branch;
use App\Models\ChartOfAccount;
use App\Models\Journal;
use App\Models\StockMovement;
use App\Models\InventoryItem;
use App\Models\InventoryUnit;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class OwnerStockPurchaseTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_record_a_supplier_purchase_for_a_selected_branch_with_unit_conversion(): void
    {
        [$tenant, $branch, $owner, $item, $supplier, $purchaseUnit] = $this->context();

        $this->actingAs($owner);
        Filament::setCurrentPanel('owner');
        Filament::setTenant($tenant);

        $this->assertTrue(StockMovementResource::canCreate());

        Livewire::test(CreateStockPurchase::class)
            ->fillForm([
                'branch_id' => $branch->id,
                'inventory_item_id' => $item->id,
                'supplier_id' => $supplier->id,
                'quantity' => '2',
                'unit_cost' => '100000',
                'payment_source_type' => 'cash',
                'notes' => 'Pembelian stok awal',
            ])
            ->call('create')
            ->assertHasNoFormErrors()
            ->assertNotified();

        $this->assertDatabaseHas('stock_movements', [
            'tenant_id' => $tenant->id,
            'branch_id' => $branch->id,
            'inventory_item_id' => $item->id,
            'supplier_id' => $supplier->id,
            'supplier_name_snapshot' => $supplier->name,
            'movement_type' => 'purchase',
            'purchase_quantity' => '2.0000',
            'purchase_unit_id' => $purchaseUnit->id,
            'purchase_unit_name_snapshot' => 'Dus',
            'purchase_conversion_factor' => '5.000000',
            'quantity' => '10.0000',
            'unit_cost' => '20000.00',
            'payment_source_type' => 'cash',
            'purchase_total_cost' => '200000.00',
            'notes' => 'Pembelian stok awal',
        ]);

        $this->assertDatabaseHas('location_stocks', [
            'tenant_id' => $tenant->id,
            'branch_id' => $branch->id,
            'inventory_item_id' => $item->id,
            'quantity' => '10.0000',
        ]);
        $movement = StockMovement::query()
            ->where('tenant_id', $tenant->id)
            ->where('inventory_item_id', $item->id)
            ->firstOrFail();
        $journal = Journal::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenant->id)
            ->where('reference_type', 'stock_purchase')
            ->where('reference_id', $movement->getKey())
            ->firstOrFail();
        $inventoryAccount = ChartOfAccount::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenant->id)
            ->where('code', '1200')
            ->firstOrFail();
        $cashAccount = $branch->cashAccount()->firstOrFail();

        $this->assertDatabaseHas('journal_entries', [
            'tenant_id' => $tenant->id,
            'journal_id' => $journal->getKey(),
            'coa_id' => $inventoryAccount->getKey(),
            'debit' => '200000.00',
            'credit' => '0.00',
        ]);
        $this->assertDatabaseHas('journal_entries', [
            'tenant_id' => $tenant->id,
            'journal_id' => $journal->getKey(),
            'coa_id' => $cashAccount->getKey(),
            'debit' => '0.00',
            'credit' => '200000.00',
        ]);
    }

    public function test_purchase_quantity_precision_errors_are_attached_to_the_quantity_field(): void
    {
        [$tenant, $branch, $owner, $item, $supplier] = $this->context();

        $this->actingAs($owner);
        Filament::setCurrentPanel('owner');
        Filament::setTenant($tenant);

        Livewire::test(CreateStockPurchase::class)
            ->fillForm([
                'branch_id' => $branch->id,
                'inventory_item_id' => $item->id,
                'supplier_id' => $supplier->id,
                'quantity' => '1.5',
                'unit_cost' => '1000',
                'payment_source_type' => 'cash',
            ])
            ->call('create')
            ->assertHasFormErrors(['quantity'])
            ->assertNotNotified()
            ->assertNoRedirect();

        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_purchase_quantity_precision_is_capped_at_four_decimal_places(): void
    {
        [$tenant, $branch, $owner, $item, $supplier, $purchaseUnit] = $this->context();
        $purchaseUnit->update(['decimal_places' => 6]);

        $this->actingAs($owner);
        Filament::setCurrentPanel('owner');
        Filament::setTenant($tenant);

        Livewire::test(CreateStockPurchase::class)
            ->fillForm([
                'branch_id' => $branch->id,
                'inventory_item_id' => $item->id,
                'supplier_id' => $supplier->id,
                'quantity' => '1.23456',
                'unit_cost' => '1000',
                'payment_source_type' => 'cash',
            ])
            ->call('create')
            ->assertHasFormErrors(['quantity'])
            ->assertNotNotified()
            ->assertNoRedirect();

        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_owner_purchase_form_rejects_a_branch_from_another_tenant(): void
    {
        [$tenant, , $owner, $item, $supplier] = $this->context();
        $otherTenant = Tenant::factory()->create();
        $foreignBranch = Branch::factory()->for($otherTenant)->create();

        $this->actingAs($owner);
        Filament::setCurrentPanel('owner');
        Filament::setTenant($tenant);

        Livewire::test(CreateStockPurchase::class)
            ->fillForm([
                'branch_id' => $foreignBranch->id,
                'inventory_item_id' => $item->id,
                'supplier_id' => $supplier->id,
                'quantity' => '1',
                'unit_cost' => '1000',
                'payment_source_type' => 'cash',
            ])
            ->call('create')
            ->assertHasFormErrors(['branch_id'])
            ->assertNotNotified()
            ->assertNoRedirect();

        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_owner_purchase_form_rejects_a_foreign_tenant_supplier(): void
    {
        [$tenant, $branch, $owner, $item] = $this->context();
        $otherTenant = Tenant::factory()->create();
        $foreignSupplier = Supplier::query()->create([
            'tenant_id' => $otherTenant->id,
            'name' => 'Supplier Tenant Lain',
        ]);

        $this->actingAs($owner);
        Filament::setCurrentPanel('owner');
        Filament::setTenant($tenant);

        Livewire::test(CreateStockPurchase::class)
            ->fillForm([
                'branch_id' => $branch->id,
                'inventory_item_id' => $item->id,
                'supplier_id' => $foreignSupplier->id,
                'quantity' => '1',
                'unit_cost' => '1000',
                'payment_source_type' => 'cash',
            ])
            ->call('create')
            ->assertHasFormErrors(['supplier_id'])
            ->assertNotNotified()
            ->assertNoRedirect();

        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_inactive_owner_cannot_access_the_stock_purchase_page(): void
    {
        [$tenant, , $owner] = $this->context();
        $owner->update(['is_active' => false]);

        $this->actingAs($owner);
        Filament::setCurrentPanel('owner');
        Filament::setTenant($tenant);

        $this->assertFalse(StockMovementResource::canAccess());
        $this->assertFalse(StockMovementResource::canCreate());

        $this->get('/owner/'.$tenant->slug.'/stock-movements/create')
            ->assertForbidden();
    }

    public function test_owner_can_record_a_bank_purchase_and_post_it_to_the_selected_bank_account(): void
    {
        [$tenant, $branch, $owner, $item, $supplier] = $this->context();
        $bankAccount = $this->bankAccount($tenant);

        $this->actingAs($owner);
        Filament::setCurrentPanel('owner');
        Filament::setTenant($tenant);

        Livewire::test(CreateStockPurchase::class)
            ->fillForm([
                'branch_id' => $branch->id,
                'inventory_item_id' => $item->id,
                'supplier_id' => $supplier->id,
                'quantity' => '2',
                'unit_cost' => '100000',
                'payment_source_type' => 'bank',
                'bank_account_id' => $bankAccount->id,
            ])
            ->call('create')
            ->assertHasNoFormErrors()
            ->assertNotified();

        $movement = StockMovement::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $journal = Journal::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenant->id)
            ->where('reference_type', 'stock_purchase')
            ->where('reference_id', $movement->getKey())
            ->firstOrFail();

        $this->assertDatabaseHas('stock_movements', [
            'id' => $movement->getKey(),
            'payment_source_type' => 'bank',
            'bank_account_id' => $bankAccount->getKey(),
            'purchase_total_cost' => '200000.00',
        ]);
        $this->assertDatabaseHas('journal_entries', [
            'tenant_id' => $tenant->id,
            'journal_id' => $journal->getKey(),
            'coa_id' => $bankAccount->coa_id,
            'debit' => '0.00',
            'credit' => '200000.00',
        ]);
    }

    public function test_owner_can_record_a_supplier_credit_purchase_and_post_accounts_payable(): void
    {
        [$tenant, $branch, $owner, $item, $supplier] = $this->context();

        $this->actingAs($owner);
        Filament::setCurrentPanel('owner');
        Filament::setTenant($tenant);

        Livewire::test(CreateStockPurchase::class)
            ->fillForm([
                'branch_id' => $branch->id,
                'inventory_item_id' => $item->id,
                'supplier_id' => $supplier->id,
                'quantity' => '2',
                'unit_cost' => '100000',
                'payment_source_type' => 'payable',
            ])
            ->call('create')
            ->assertHasNoFormErrors()
            ->assertNotified();

        $movement = StockMovement::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $journal = Journal::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenant->id)
            ->where('reference_type', 'stock_purchase')
            ->where('reference_id', $movement->getKey())
            ->firstOrFail();
        $payableAccount = ChartOfAccount::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenant->id)
            ->where('code', '2000')
            ->firstOrFail();

        $this->assertDatabaseHas('stock_movements', [
            'id' => $movement->getKey(),
            'payment_source_type' => 'payable',
            'bank_account_id' => null,
            'purchase_total_cost' => '200000.00',
        ]);
        $this->assertDatabaseHas('journal_entries', [
            'tenant_id' => $tenant->id,
            'journal_id' => $journal->getKey(),
            'coa_id' => $payableAccount->getKey(),
            'debit' => '0.00',
            'credit' => '200000.00',
        ]);
    }

    public function test_owner_cannot_use_a_bank_account_from_another_tenant_for_a_stock_purchase(): void
    {
        [$tenant, $branch, $owner, $item, $supplier] = $this->context();
        $otherTenant = Tenant::factory()->create();
        $foreignBankAccount = $this->bankAccount($otherTenant);

        $this->actingAs($owner);
        Filament::setCurrentPanel('owner');
        Filament::setTenant($tenant);

        Livewire::test(CreateStockPurchase::class)
            ->fillForm([
                'branch_id' => $branch->id,
                'inventory_item_id' => $item->id,
                'supplier_id' => $supplier->id,
                'quantity' => '1',
                'unit_cost' => '1000',
                'payment_source_type' => 'bank',
                'bank_account_id' => $foreignBankAccount->id,
            ])
            ->call('create')
            ->assertHasFormErrors(['bank_account_id'])
            ->assertNotNotified()
            ->assertNoRedirect();

        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('journals', 0);
    }

    public function test_stock_purchase_is_rejected_when_inventory_account_is_unavailable(): void
    {
        [$tenant, $branch, $owner, $item, $supplier] = $this->context();
        $updated = ChartOfAccount::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenant->id)
            ->where('code', '1200')
            ->update(['is_active' => false]);

        $this->assertSame(1, $updated);

        try {
            app(RecordStockPurchase::class)->handle(
                branch: $branch,
                user: $owner,
                inventoryItemId: $item->id,
                supplierId: $supplier->id,
                purchaseQuantity: '1',
                purchaseUnitCost: '1000',
                paymentSourceType: 'cash',
            );

            $this->fail('A stock purchase must be rejected when its inventory posting account is unavailable.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('payment_source_type', $exception->errors());
        }

        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('location_stocks', 0);
        $this->assertDatabaseCount('journals', 0);
        $this->assertDatabaseCount('journal_entries', 0);
    }

    public function test_stock_and_journal_are_rolled_back_together_when_journal_posting_fails(): void
    {
        [$tenant, $branch, $owner, $item, $supplier] = $this->context();

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER fail_stock_purchase_journal
            BEFORE INSERT ON journals
            WHEN NEW.reference_type = 'stock_purchase'
            BEGIN
                SELECT RAISE(ABORT, 'forced stock purchase journal failure');
            END;
        SQL);

        try {
            app(RecordStockPurchase::class)->handle(
                branch: $branch,
                user: $owner,
                inventoryItemId: $item->id,
                supplierId: $supplier->id,
                purchaseQuantity: '1',
                purchaseUnitCost: '1000',
                paymentSourceType: 'cash',
            );

            $this->fail('A failed journal insert must abort the stock purchase.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('forced stock purchase journal failure', $exception->getMessage());
        }

        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('location_stocks', 0);
        $this->assertDatabaseCount('journals', 0);
        $this->assertDatabaseCount('journal_entries', 0);
    }

    private function bankAccount(Tenant $tenant): BankAccount
    {
        $bankCoa = ChartOfAccount::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenant->id)
            ->where('code', '1010')
            ->firstOrFail();

        return BankAccount::query()->create([
            'tenant_id' => $tenant->id,
            'coa_id' => $bankCoa->getKey(),
            'bank_name' => 'Bank Contoh',
            'account_number' => '1234567890',
            'holder_name' => 'Laundry Test',
            'is_active' => true,
        ]);
    }

    private function context(): array
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $baseUnit = InventoryUnit::query()->create([
            'tenant_id' => $tenant->id,
            'code' => 'kg',
            'name' => 'Kilogram',
            'decimal_places' => 2,
            'is_active' => true,
        ]);
        $purchaseUnit = InventoryUnit::query()->create([
            'tenant_id' => $tenant->id,
            'code' => 'box',
            'name' => 'Dus',
            'decimal_places' => 0,
            'is_active' => true,
        ]);
        $item = InventoryItem::query()->create([
            'tenant_id' => $tenant->id,
            'sku' => 'DET-001',
            'name' => 'Detergen',
            'unit' => 'Kilogram',
            'base_unit_id' => $baseUnit->id,
            'purchase_unit_id' => $purchaseUnit->id,
            'purchase_unit_conversion_factor' => 5,
            'item_category' => 'raw_material',
            'min_stock' => 0,
        ]);
        $supplier = Supplier::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Supplier Lokal',
        ]);

        return [$tenant, $branch, $owner, $item, $supplier, $purchaseUnit];
    }
}
