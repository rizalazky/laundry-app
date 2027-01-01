<?php

namespace Tests\Feature;

use App\Filament\Owner\Widgets\OnboardingChecklist;
use App\Models\Branch;
use App\Models\Order;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use App\Support\OwnerOnboardingChecklist;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class OwnerOnboardingChecklistTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_tenant_checklist_shows_incomplete_core_steps(): void
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        Branch::factory()->for($tenant)->create([
            'is_workshop' => false,
            'is_active' => true,
            'phone' => null,
            'address' => null,
        ]);

        $steps = collect(OwnerOnboardingChecklist::steps($tenant))->keyBy('key');

        $this->assertFalse($steps['outlet']['completed']);
        $this->assertFalse($steps['service']['completed']);
        $this->assertFalse($steps['cashier']['completed']);
        $this->assertFalse($steps['order']['completed']);
        $this->assertTrue($steps['payment_gateway']['optional']);
        $this->assertTrue($steps['workshop']['optional']);
        $this->assertSame(0, OwnerOnboardingChecklist::coreProgressPercent($tenant));
        $this->assertTrue(OwnerOnboardingChecklist::shouldShow($tenant, $owner));

        Filament::setCurrentPanel(Filament::getPanel('owner'));
        $this->actingAs($owner);
        Filament::setTenant($tenant);

        $this->assertTrue(OnboardingChecklist::canView());

        Livewire::test(OnboardingChecklist::class)
            ->assertSee('Mulai dalam beberapa langkah')
            ->assertSee('Buat layanan & harga pertama')
            ->assertSee('0%');
    }

    public function test_steps_are_checked_automatically_as_tenant_data_is_created(): void
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $outlet = Branch::factory()->for($tenant)->create([
            'is_workshop' => false,
            'is_active' => true,
            'phone' => '081200000001',
            'address' => 'Jl. Tes No. 1',
        ]);

        $this->assertSame(25, OwnerOnboardingChecklist::coreProgressPercent($tenant));

        Service::factory()->for($tenant)->create(['is_active' => true]);
        User::factory()->for($tenant)->withRole('cashier')->create();
        Order::factory()->for($tenant)->for($outlet, 'branch')->create();

        $steps = collect(OwnerOnboardingChecklist::steps($tenant))->keyBy('key');

        $this->assertTrue($steps['outlet']['completed']);
        $this->assertTrue($steps['service']['completed']);
        $this->assertTrue($steps['cashier']['completed']);
        $this->assertTrue($steps['order']['completed']);
        $this->assertSame(100, OwnerOnboardingChecklist::coreProgressPercent($tenant));

        // Tenant lama yang sudah lengkap tidak diganggu checklist,
        // meski langkah opsional belum dikerjakan.
        $this->assertFalse($steps['payment_gateway']['completed']);
        $this->assertFalse(OwnerOnboardingChecklist::shouldShow($tenant, $owner));
    }

    public function test_dismiss_is_saved_per_owner_user(): void
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $otherOwner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        Filament::setCurrentPanel(Filament::getPanel('owner'));
        $this->actingAs($owner);
        Filament::setTenant($tenant);

        Livewire::test(OnboardingChecklist::class)->call('dismiss');

        $tenant->refresh();

        $this->assertTrue(OwnerOnboardingChecklist::isDismissed($tenant, $owner));
        $this->assertFalse(OwnerOnboardingChecklist::shouldShow($tenant, $owner));
        $this->assertFalse(OwnerOnboardingChecklist::isDismissed($tenant, $otherOwner));
        $this->assertTrue(OwnerOnboardingChecklist::shouldShow($tenant, $otherOwner));
        $this->assertFalse(OnboardingChecklist::canView());
    }

    public function test_dismiss_hides_checklist_immediately_and_next_interaction_is_not_forbidden(): void
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        Filament::setCurrentPanel(Filament::getPanel('owner'));
        $this->actingAs($owner);
        Filament::setTenant($tenant);

        Livewire::test(OnboardingChecklist::class)
            ->assertSee('Mulai dalam beberapa langkah')
            ->call('dismiss')
            // Checklist hilang pada respons yang sama, tanpa reload.
            ->assertDontSee('Mulai dalam beberapa langkah')
            ->assertDontSee('Sembunyikan')
            // Interaksi Livewire berikutnya tidak boleh 403 hanya karena
            // checklist sudah disembunyikan.
            ->call('dismiss')
            ->assertOk()
            ->assertDontSee('Mulai dalam beberapa langkah');

        $this->assertTrue(OwnerOnboardingChecklist::isDismissed($tenant->refresh(), $owner));
    }

    public function test_checklist_is_not_visible_to_staff(): void
    {
        $tenant = Tenant::factory()->create();
        $cashier = User::factory()->for($tenant)->withRole('cashier')->create();

        Filament::setCurrentPanel(Filament::getPanel('owner'));
        $this->actingAs($cashier);
        Filament::setTenant($tenant);

        $this->assertFalse(OnboardingChecklist::canView());

        Livewire::test(OnboardingChecklist::class)->assertForbidden();
    }
}
