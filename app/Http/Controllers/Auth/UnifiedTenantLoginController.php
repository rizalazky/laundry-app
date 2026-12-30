<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Tenant;
use App\Models\User;
use App\Services\EntitlementService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class UnifiedTenantLoginController extends Controller
{
    public function logout(Request $request): RedirectResponse
    {
        User::withoutEvents(fn () => Auth::logout());

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    public function create(): View|RedirectResponse
    {
        if (Auth::check()) {
            return $this->redirectFor(Auth::user());
        }

        return view('auth.unified-login');
    }

    public function store(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'remember' => ['sometimes', 'boolean'],
        ]);

        if (! Auth::attempt([
            'email' => $credentials['email'],
            'password' => $credentials['password'],
            'is_active' => true,
        ], $request->boolean('remember'))) {
            return redirect()->route('login')
                ->withErrors(['email' => 'Email atau password tidak sesuai.'])
                ->onlyInput('email');
        }

        $request->session()->regenerate();

        $user = $request->user();

        if (! $user instanceof User || ! in_array($user->role, [
            'tenant_owner',
            'branch_manager',
            'cashier',
            'operator',
            'courier',
        ], true)) {
            User::withoutEvents(fn () => Auth::logout());
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')
                ->withErrors(['email' => 'Akun ini tidak memiliki akses ke portal tenant.'])
                ->onlyInput('email');
        }

        return $this->redirectFor($user);
    }

    private function redirectFor(User $user): RedirectResponse
    {
        if ($user->role === 'super_admin') {
            return redirect()->to(url('/admin'));
        }

        if (! $user->is_active || $user->tenant_id === null) {
            User::withoutEvents(fn () => Auth::logout());

            return redirect()->route('login')
                ->withErrors(['email' => 'Akun tidak aktif atau belum terhubung ke perusahaan.']);
        }

        if ($user->role !== 'tenant_owner') {
            $tenant = Tenant::query()->find($user->tenant_id);

            if ($tenant === null || ! app(EntitlementService::class)->canWrite($tenant)) {
                User::withoutEvents(fn () => Auth::logout());
                request()->session()->invalidate();
                request()->session()->regenerateToken();

                return redirect()->route('login')
                    ->withErrors(['email' => 'Masa aktif langganan perusahaan telah berakhir. Hubungi Owner perusahaan.']);
            }
        }

        if ($user->role === 'tenant_owner') {
            $tenant = Tenant::query()
                ->whereKey($user->tenant_id)
                ->where('is_active', true)
                ->first();

            if ($tenant !== null) {
                return redirect()->to(url('/owner/'.$tenant->slug));
            }
        } else {
            $branch = $user->branches()
                ->where('branches.tenant_id', $user->tenant_id)
                ->where('branches.is_active', true)
                ->orderBy('branches.id')
                ->first();

            if ($branch instanceof Branch) {
                return redirect()->to(url('/app/'.$branch->code));
            }
        }

        User::withoutEvents(fn () => Auth::logout());

        return redirect()->route('login')
            ->withErrors(['email' => 'Akun belum memiliki perusahaan atau cabang aktif yang dapat diakses.']);
    }
}
