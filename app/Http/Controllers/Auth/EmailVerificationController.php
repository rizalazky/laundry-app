<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Foundation\Auth\EmailVerificationRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class EmailVerificationController extends Controller
{
    public function notice(Request $request): View|RedirectResponse
    {
        if ($request->user()->hasVerifiedEmail()) {
            return $this->redirectToPortal($request->user());
        }

        return view('auth.verify-email');
    }

    public function verify(EmailVerificationRequest $request): RedirectResponse
    {
        if (! $request->user()->hasVerifiedEmail()) {
            $request->fulfill();
        }

        return $this->redirectToPortal($request->user())
            ->with('status', 'Email berhasil diverifikasi. Masa trial Anda sudah dimulai.');
    }

    public function resend(Request $request): RedirectResponse
    {
        if ($request->user()->hasVerifiedEmail()) {
            return $this->redirectToPortal($request->user());
        }

        $request->user()->sendEmailVerificationNotification();

        return back()->with('status', 'verification-link-sent');
    }

    private function redirectToPortal(User $user): RedirectResponse
    {
        if (! $user->is_active || $user->tenant_id === null) {
            return redirect('/login');
        }

        if ($user->role === 'tenant_owner') {
            $slug = $user->tenant()
                ->where('is_active', true)
                ->value('slug');

            return $slug !== null
                ? redirect('/owner/'.$slug)
                : redirect('/login');
        }

        $branch = $user->branches()
            ->where('branches.tenant_id', $user->tenant_id)
            ->where('branches.is_active', true)
            ->orderBy('branches.id')
            ->first();

        return $branch instanceof Branch
            ? redirect('/app/'.$branch->code)
            : redirect('/login');
    }
}
