<?php

namespace App\Http\Controllers;

use App\Models\TransferPaymentSubmission;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class TransferPaymentProofController
{
    public function __invoke(TransferPaymentSubmission $submission): StreamedResponse
    {
        $user = Auth::user();

        abort_unless(
            $user !== null
            && $user->is_active
            && $user->role === 'tenant_owner'
            && $user->tenant_id !== null
            && (int) $submission->tenant_id === (int) $user->tenant_id,
            403,
        );

        abort_unless(filled($submission->proof_path), 404);
        abort_unless(Storage::disk('local')->exists($submission->proof_path), 404);

        return Storage::disk('local')->response($submission->proof_path);
    }
}
