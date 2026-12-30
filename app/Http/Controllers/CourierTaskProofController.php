<?php

namespace App\Http\Controllers;

use App\Models\CourierTask;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CourierTaskProofController extends Controller
{
    public function show(Request $request, CourierTask $task): StreamedResponse
    {
        $actor = $request->user();

        abort_unless($actor instanceof User && $actor->is_active, 403);
        abort_unless((int) $actor->tenant_id === (int) $task->tenant_id, 404);
        abort_unless(
            in_array($actor->role, ['tenant_owner', 'branch_manager', 'cashier'], true)
                || (int) $task->courier_id === (int) $actor->getKey(),
            403,
        );
        abort_unless($actor->hasPermissionTo('courier_tasks.view'), 403);

        if ($actor->role !== 'tenant_owner') {
            $order = $task->order()->withoutGlobalScope('tenant')->first();
            $hasBranchAccess = $order !== null && $actor->branches()
                ->whereKey($order->branch_id)
                ->where('branches.tenant_id', $task->tenant_id)
                ->where('branches.is_active', true)
                ->exists();

            abort_unless($hasBranchAccess, 403);
        }

        $path = $request->query('variant') === 'thumbnail'
            ? $task->proof_thumbnail_path
            : $task->proof_photo_path;

        abort_unless($path !== null && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, null, [
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
