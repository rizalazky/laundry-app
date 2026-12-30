<?php

namespace Tests\Feature;

use App\Filament\Auth\PasswordResetAccess;
use App\Filament\Auth\RequestPasswordReset;
use App\Filament\Auth\ResetPassword;
use App\Models\Tenant;
use App\Models\User;
use Filament\Auth\Notifications\ResetPassword as ResetPasswordNotification;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Livewire\Livewire;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_page_shows_forgot_password_link(): void
    {
        $this->get('/login')
            ->assertOk()
            ->assertSee('Lupa kata sandi?')
            ->assertSee(route('filament.app.auth.password-reset.request'), false);
    }

    public function test_password_reset_pages_are_registered_on_all_panels(): void
    {
        foreach (['app', 'owner', 'admin'] as $panel) {
            $this->get(route("filament.{$panel}.auth.password-reset.request"))
                ->assertOk()
                ->assertSee('Lupa kata sandi?');
        }
    }

    public function test_staff_do_not_receive_password_reset_email(): void
    {
        Notification::fake();
        Filament::setCurrentPanel('app');

        foreach (['branch_manager', 'cashier'] as $role) {
            $staff = User::factory()->withRole($role)->create();

            Livewire::test(RequestPasswordReset::class)
                ->fillForm(['email' => $staff->email])
                ->call('request')
                ->assertNotified('Periksa email Anda');

            $this->assertDatabaseMissing('password_reset_tokens', ['email' => $staff->email]);
        }

        Notification::assertNothingSent();

        foreach (['operator', 'courier'] as $role) {
            $staff = User::factory()->withRole($role)->create();
            $this->assertFalse(PasswordResetAccess::allows($staff, Filament::getPanel('app')));
        }
    }

    public function test_request_page_tells_employees_to_contact_the_owner(): void
    {
        $this->get(route('filament.app.auth.password-reset.request'))
            ->assertOk()
            ->assertSee('Karyawan, silakan hubungi pemilik usaha untuk mengubah kata sandi Anda.');
    }

    public function test_tenant_owner_can_request_reset_from_the_shared_login_panel(): void
    {
        Notification::fake();
        Filament::setCurrentPanel('app');

        $owner = User::factory()->withRole('tenant_owner')->create();

        Livewire::test(RequestPasswordReset::class)
            ->fillForm(['email' => $owner->email])
            ->call('request')
            ->assertNotified('Periksa email Anda');

        Notification::assertSentTo($owner, ResetPasswordNotification::class);
    }

    public function test_unknown_email_gets_the_same_generic_response_and_no_email(): void
    {
        Notification::fake();
        Filament::setCurrentPanel('app');

        Livewire::test(RequestPasswordReset::class)
            ->fillForm(['email' => 'tidak-terdaftar@example.com'])
            ->call('request')
            ->assertNotified('Periksa email Anda');

        Notification::assertNothingSent();
        $this->assertDatabaseMissing('password_reset_tokens', [
            'email' => 'tidak-terdaftar@example.com',
        ]);
    }

    public function test_tenant_user_cannot_request_reset_through_admin_panel(): void
    {
        Notification::fake();
        Filament::setCurrentPanel('admin');

        $staff = User::factory()->withRole('cashier')->create();

        Livewire::test(RequestPasswordReset::class)
            ->fillForm(['email' => $staff->email])
            ->call('request')
            ->assertNotified('Periksa email Anda');

        Notification::assertNothingSent();
    }

    public function test_super_admin_can_request_reset_through_admin_panel(): void
    {
        Notification::fake();
        Filament::setCurrentPanel('admin');

        $admin = User::factory()->superAdmin()->create();

        Livewire::test(RequestPasswordReset::class)
            ->fillForm(['email' => $admin->email])
            ->call('request')
            ->assertNotified('Periksa email Anda');

        Notification::assertSentTo($admin, ResetPasswordNotification::class);
    }

    public function test_valid_token_resets_password(): void
    {
        Filament::setCurrentPanel('app');

        $tenant = Tenant::factory()->create();
        $staff = User::factory()->for($tenant)->withRole('tenant_owner')->create([
            'password' => 'password-lama',
        ]);
        $token = Password::broker()->createToken($staff);

        Livewire::test(ResetPassword::class, ['email' => $staff->email, 'token' => $token])
            ->fillForm([
                'password' => 'password-baru-123',
                'passwordConfirmation' => 'password-baru-123',
            ])
            ->call('resetPassword')
            ->assertNotified('Kata sandi berhasil diatur ulang');

        $this->assertTrue(Hash::check('password-baru-123', $staff->fresh()->password));
    }

    public function test_invalid_token_is_rejected(): void
    {
        Filament::setCurrentPanel('app');

        $staff = User::factory()->withRole('cashier')->create([
            'password' => 'password-lama',
        ]);
        Password::broker()->createToken($staff);

        Livewire::test(ResetPassword::class, ['email' => $staff->email, 'token' => 'token-salah'])
            ->fillForm([
                'password' => 'password-baru-123',
                'passwordConfirmation' => 'password-baru-123',
            ])
            ->call('resetPassword')
            ->assertNotified('Tautan tidak valid atau sudah kedaluwarsa');

        $this->assertTrue(Hash::check('password-lama', $staff->fresh()->password));
    }

    public function test_expired_token_is_rejected(): void
    {
        Filament::setCurrentPanel('app');

        $staff = User::factory()->withRole('tenant_owner')->create([
            'password' => 'password-lama',
        ]);
        $token = Password::broker()->createToken($staff);

        DB::table('password_reset_tokens')
            ->where('email', $staff->email)
            ->update(['created_at' => now()->subMinutes(61)]);

        Livewire::test(ResetPassword::class, ['email' => $staff->email, 'token' => $token])
            ->fillForm([
                'password' => 'password-baru-123',
                'passwordConfirmation' => 'password-baru-123',
            ])
            ->call('resetPassword')
            ->assertNotified('Tautan tidak valid atau sudah kedaluwarsa');

        $this->assertTrue(Hash::check('password-lama', $staff->fresh()->password));
    }

    public function test_existing_staff_token_cannot_reset_password(): void
    {
        Filament::setCurrentPanel('app');

        $staff = User::factory()->withRole('cashier')->create([
            'password' => 'password-lama',
        ]);
        $token = Password::broker()->createToken($staff);

        Livewire::test(ResetPassword::class, ['email' => $staff->email, 'token' => $token])
            ->fillForm([
                'password' => 'password-baru-123',
                'passwordConfirmation' => 'password-baru-123',
            ])
            ->call('resetPassword')
            ->assertNotified('Tautan tidak valid atau sudah kedaluwarsa');

        $this->assertTrue(Hash::check('password-lama', $staff->fresh()->password));
    }
}
