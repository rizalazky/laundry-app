<?php

namespace App\Http\Controllers;

use App\Models\OrderItemPhoto;
use App\Models\User;
use App\Services\OrderItemPhotoService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OrderItemPhotoController extends Controller
{
    public function show(Request $request, OrderItemPhoto $photo): StreamedResponse
    {
        $order = $photo->order;

        abort_unless($order !== null, 404);
        Gate::authorize('view', $order);

        $item = $photo->item;

        abort_unless(
            (int) $photo->tenant_id === (int) $order->tenant_id
                && $item !== null
                && (int) $item->order_id === (int) $order->getKey(),
            404,
        );

        $path = $request->query('variant') === 'thumbnail'
            ? $photo->thumbnail_path
            : $photo->path;

        abort_unless(Storage::disk($photo->disk)->exists($path), 404);

        return Storage::disk($photo->disk)->response($path, null, [
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function destroy(Request $request, OrderItemPhoto $photo, OrderItemPhotoService $photos): RedirectResponse
    {
        $order = $photo->order;

        abort_unless($order !== null, 404);
        Gate::authorize('view', $order);

        $actor = $request->user();

        abort_unless($actor instanceof User, 403);
        abort_unless(in_array($actor->role, ['tenant_owner', 'branch_manager'], true), 403);

        $photos->delete($photo, $actor);

        return back()->with('status', 'Foto kondisi awal berhasil dihapus.');
    }
}
