<?php

namespace Tests\Feature;

use App\Filament\Owner\Resources\Attendances\AttendanceResource;
use App\Filament\Owner\Resources\CommissionLogs\CommissionLogResource;
use App\Filament\Owner\Resources\EmployeeLoans\EmployeeLoanResource;
use App\Filament\Owner\Resources\Payrolls\PayrollResource;
use App\Models\Attendance;
use App\Models\Branch;
use App\Models\Tenant;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OwnerPayrollHrManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_hr_resources_are_restricted_to_active_tenant_owners(): void
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $staff = User::factory()->for($tenant)->withRole('branch_manager')->create();
        $inactiveOwner = User::factory()->for($tenant)->withRole('tenant_owner')->create(['is_active' => false]);

        $resources = [
            AttendanceResource::class,
            EmployeeLoanResource::class,
            CommissionLogResource::class,
            PayrollResource::class,
        ];

        $this->actingAs($owner);
        foreach ($resources as $resource) {
            $this->assertTrue($resource::canAccess());
        }

        $this->actingAs($staff);
        foreach ($resources as $resource) {
            $this->assertFalse($resource::canAccess());
        }

        $this->actingAs($inactiveOwner);
        foreach ($resources as $resource) {
            $this->assertFalse($resource::canAccess());
        }
    }

    public function test_owner_attendance_query_is_company_wide_but_tenant_isolated(): void
    {
        $tenant = Tenant::factory()->create();
        $otherTenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $employee = User::factory()->for($tenant)->withRole('operator')->create();
        $otherOwner = User::factory()->for($otherTenant)->withRole('tenant_owner')->create();
        $otherEmployee = User::factory()->for($otherTenant)->withRole('operator')->create();

        $branch = Branch::factory()->for($tenant)->create();
        $otherBranch = Branch::factory()->for($otherTenant)->create();

        $attendance = Attendance::query()->create([
            'tenant_id' => $tenant->id,
            'branch_id' => $branch->id,
            'user_id' => $employee->id,
            'clock_in' => now()->subHours(8),
            'clock_out' => now(),
            'status' => 'present',
        ]);

        $foreignAttendance = Attendance::query()->create([
            'tenant_id' => $otherTenant->id,
            'branch_id' => $otherBranch->id,
            'user_id' => $otherEmployee->id,
            'clock_in' => now()->subHours(8),
            'clock_out' => now(),
            'status' => 'present',
        ]);

        Filament::setCurrentPanel('owner');
        $this->actingAs($owner);

        $this->assertSame([$attendance->id], AttendanceResource::getEloquentQuery()->pluck('id')->all());
        $this->assertNotContains($foreignAttendance->id, AttendanceResource::getEloquentQuery()->pluck('id')->all());
    }

    public function test_owner_panel_discovers_payroll_and_hr_resources(): void
    {
        $panel = Filament::getPanel('owner');

        foreach ([
            AttendanceResource::class,
            EmployeeLoanResource::class,
            CommissionLogResource::class,
            PayrollResource::class,
        ] as $resource) {
            $this->assertContains($resource, $panel->getResources());
        }
    }
}
