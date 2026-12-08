<?php

namespace Tests\Feature;

use App\Actions\Accounting\ReviewCashDrawerRequest;
use App\Actions\Accounting\SubmitCashDrawerRequest;
use App\Filament\Owner\Resources\CashDrawerRequests\CashDrawerRequestResource;
use App\Models\BankAccount;
use App\Models\Branch;
use App\Models\CashDrawerRequest;
use App\Models\ChartOfAccount;
use App\Models\Journal;
use App\Models\Permission;
use App\Models\RolePermission;
use App\Models\Tenant;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CashDrawerRequestWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_cashier_can_submit_request_only_for_assigned_branch(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $otherBranch = Branch::factory()->for($tenant)->create();
        $cashier = User::factory()->for($tenant)->withRole('cashier')->create();
        $cashier->branches()->attach($branch);
        $this->grantRequestPermission($tenant, 'cashier');

        $this->actingAs($cashier);

        $request = app(SubmitCashDrawerRequest::class)->handle($tenant->id, $branch->id, '500000', 'Pembelian deterjen dan kebutuhan operasional');

        $this->assertSame(CashDrawerRequest::STATUS_PENDING, $request->status);
        $this->assertSame($branch->id, $request->branch_id);

        try {
            app(SubmitCashDrawerRequest::class)->handle($tenant->id, $otherBranch->id, '100000', 'Tidak boleh lintas cabang');
            $this->fail('Cashier must not submit requests for an unassigned branch.');
        } catch (\DomainException $exception) {
            $this->assertStringContainsString('bukan cabang yang ditugaskan', $exception->getMessage());
        }

        $this->assertDatabaseCount('cash_drawer_requests', 1);
    }

    public function test_owner_can_approve_and_reject_but_rejected_request_cannot_be_fulfilled(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $cashier = User::factory()->for($tenant)->withRole('cashier')->create();
        $cashier->branches()->attach($branch);
        $this->grantRequestPermission($tenant, 'cashier');

        $this->actingAs($cashier);
        $approved = app(SubmitCashDrawerRequest::class)->handle($tenant->id, $branch->id, '250000', 'Kas kecil');
        $rejected = app(SubmitCashDrawerRequest::class)->handle($tenant->id, $branch->id, '150000', 'Pembelian alat');

        $this->actingAs($owner);
        $approved = app(ReviewCashDrawerRequest::class)->approve($approved->id, 'Disetujui');
        $rejected = app(ReviewCashDrawerRequest::class)->reject($rejected->id, 'Anggaran belum tersedia');

        $this->assertSame(CashDrawerRequest::STATUS_APPROVED, $approved->status);
        $this->assertSame(CashDrawerRequest::STATUS_REJECTED, $rejected->status);

        [$bankCoa] = $this->bankAccounts($tenant);
        try {
            app(ReviewCashDrawerRequest::class)->fulfill($rejected->id, $bankCoa->id, 'CASH-REJECT-001');
            $this->fail('Rejected request must not be fulfilled.');
        } catch (\DomainException $exception) {
            $this->assertStringContainsString('telah disetujui', $exception->getMessage());
        }

        $this->assertDatabaseCount('journals', 0);
    }

    public function test_fulfillment_creates_balanced_journal_and_is_single_use(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $cashier = User::factory()->for($tenant)->withRole('cashier')->create();
        $cashier->branches()->attach($branch);
        $this->grantRequestPermission($tenant, 'cashier');
        [$bankCoa] = $this->bankAccounts($tenant);

        $this->actingAs($cashier);
        $request = app(SubmitCashDrawerRequest::class)->handle($tenant->id, $branch->id, '350000', 'Kas operasional outlet');

        $this->actingAs($owner);
        app(ReviewCashDrawerRequest::class)->approve($request->id);

        $fulfilled = app(ReviewCashDrawerRequest::class)->fulfill($request->id, $bankCoa->id, 'CASH-DRAWER-001');

        $this->assertSame(CashDrawerRequest::STATUS_FULFILLED, $fulfilled->status);
        $this->assertSame($bankCoa->id, $fulfilled->source_coa_id);
        $this->assertNull($fulfilled->source_bank_id);
        $this->assertDatabaseHas('journals', [
            'tenant_id' => $tenant->id,
            'branch_id' => $branch->id,
            'reference_type' => 'cash_drawer_request',
            'reference_id' => $request->id,
        ]);

        $journal = Journal::query()->where('reference_type', 'cash_drawer_request')->where('reference_id', $request->id)->firstOrFail();
        $this->assertSame('350000.00', number_format((float) $journal->entries()->sum('debit'), 2, '.', ''));
        $this->assertSame('350000.00', number_format((float) $journal->entries()->sum('credit'), 2, '.', ''));

        try {
            app(ReviewCashDrawerRequest::class)->fulfill($request->id, $bankCoa->id, 'CASH-DRAWER-001');
            $this->fail('Fulfillment must be single-use.');
        } catch (\DomainException $exception) {
            $this->assertStringContainsString('telah disetujui', $exception->getMessage());
        }

        $this->assertDatabaseCount('journals', 1);
    }

    public function test_owner_can_fulfill_request_from_tenant_cash_account(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $cashier = User::factory()->for($tenant)->withRole('cashier')->create();
        $cashier->branches()->attach($branch);
        $this->grantRequestPermission($tenant, 'cashier');

        $cashAccount = ChartOfAccount::withoutGlobalScope('tenant')->firstOrCreate(
            [
                'tenant_id' => $tenant->id,
                'code' => '1000',
            ],
            [
                'name' => 'Kas Besar Tenant',
                'account_type' => 'asset',
                'is_group' => false,
                'is_system' => true,
                'is_active' => true,
                'branch_id' => null,
            ],
        );

        $this->actingAs($cashier);
        $request = app(SubmitCashDrawerRequest::class)->handle($tenant->id, $branch->id, '125000', 'Tambahan kas laci');

        $this->actingAs($owner);
        app(ReviewCashDrawerRequest::class)->approve($request->id);
        $fulfilled = app(ReviewCashDrawerRequest::class)->fulfill($request->id, $cashAccount->id, 'CASH-BESAR-001');

        $this->assertSame(CashDrawerRequest::STATUS_FULFILLED, $fulfilled->status);
        $this->assertSame($cashAccount->id, $fulfilled->source_coa_id);

        $journal = Journal::query()
            ->where('reference_type', 'cash_drawer_request')
            ->where('reference_id', $request->id)
            ->firstOrFail();

        $creditEntry = $journal->entries()->where('credit', '>', 0)->firstOrFail();
        $this->assertSame('1000', $creditEntry->account?->code);
        $this->assertSame('125000.00', number_format((float) $creditEntry->credit, 2, '.', ''));
    }

    public function test_owner_resource_is_tenant_scoped_and_not_available_to_staff(): void
    {
        $tenant = Tenant::factory()->create();
        $foreignTenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $staff = User::factory()->for($tenant)->withRole('branch_manager')->create();
        $localBranch = Branch::factory()->for($tenant)->create();
        $foreignBranch = Branch::factory()->for($foreignTenant)->create();
        $local = $this->makeRequest($tenant, $localBranch, $owner);
        $foreign = $this->makeRequest($foreignTenant, $foreignBranch, User::factory()->for($foreignTenant)->withRole('tenant_owner')->create());

        $this->actingAs($owner);
        Filament::setCurrentPanel('owner');

        $this->assertTrue(CashDrawerRequestResource::canAccess());
        $ids = CashDrawerRequestResource::getEloquentQuery()->pluck('id')->all();
        $this->assertSame([$local->id], $ids);
        $this->assertNotContains($foreign->id, $ids);

        $this->actingAs($staff);
        $this->assertFalse(CashDrawerRequestResource::canAccess());
    }

    public function test_owner_cannot_review_another_tenants_request(): void
    {
        $tenant = Tenant::factory()->create();
        $foreignTenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $foreignBranch = Branch::factory()->for($foreignTenant)->create();
        $foreignOwner = User::factory()->for($foreignTenant)->withRole('tenant_owner')->create();
        $foreignRequest = $this->makeRequest($foreignTenant, $foreignBranch, $foreignOwner);

        $this->actingAs($owner);

        try {
            app(ReviewCashDrawerRequest::class)->approve($foreignRequest->id);
            $this->fail('An owner must not approve another tenant request.');
        } catch (\DomainException $exception) {
            $this->assertStringContainsString('tidak ditemukan', $exception->getMessage());
        }

        $this->assertDatabaseHas('cash_drawer_requests', [
            'id' => $foreignRequest->id,
            'status' => CashDrawerRequest::STATUS_PENDING,
        ]);
    }

    private function grantRequestPermission(Tenant $tenant, string $role): void
    {
        $permission = Permission::query()->firstOrCreate(
            ['slug' => 'cash_drawer_requests.create'],
            ['name' => 'Ajukan Permintaan Kas Laci', 'group' => 'Keuangan'],
        );

        RolePermission::query()->firstOrCreate([
            'tenant_id' => $tenant->id,
            'role' => $role,
            'permission_id' => $permission->id,
        ]);
    }

    private function bankAccounts(Tenant $tenant): array
    {
        $bankCoa = ChartOfAccount::withoutGlobalScope('tenant')->create([
            'tenant_id' => $tenant->id,
            'code' => '9301',
            'name' => 'Bank Operasional',
            'account_type' => 'asset',
            'is_system' => false,
            'is_active' => true,
        ]);

        $bank = BankAccount::withoutGlobalScope('tenant')->create([
            'tenant_id' => $tenant->id,
            'coa_id' => $bankCoa->id,
            'bank_name' => 'Bank Operasional',
            'account_number' => 'CASH-'.$tenant->id,
            'holder_name' => 'Owner',
            'is_active' => true,
        ]);

        return [$bankCoa];
    }

    private function makeRequest(Tenant $tenant, Branch $branch, User $requester): CashDrawerRequest
    {
        return CashDrawerRequest::withoutGlobalScope('tenant')->create([
            'tenant_id' => $tenant->id,
            'branch_id' => $branch->id,
            'requested_by' => $requester->id,
            'amount' => '100000.00',
            'purpose' => 'Test cash drawer request',
            'status' => CashDrawerRequest::STATUS_PENDING,
            'requested_at' => now(),
        ]);
    }
}
