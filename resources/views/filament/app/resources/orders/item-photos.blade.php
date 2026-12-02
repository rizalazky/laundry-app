@php
    $photos = $item->photos;
    $canDeletePhotos = in_array(auth()->user()?->role, ['tenant_owner', 'branch_manager'], true);
@endphp

<div class="flex flex-wrap gap-3">
    @forelse ($photos as $photo)
        <div class="w-28 space-y-1">
            <a href="{{ route('orders.item-photos.show', $photo) }}" target="_blank" rel="noopener">
                <img
                    src="{{ route('orders.item-photos.show', ['photo' => $photo, 'variant' => 'thumbnail']) }}"
                    alt="Foto kondisi awal {{ $photo->original_name }}"
                    class="h-24 w-28 rounded-lg border object-cover"
                    loading="lazy"
                >
            </a>
            <p class="truncate text-xs text-gray-500" title="{{ $photo->original_name }}">{{ $photo->original_name }}</p>
            @if ($canDeletePhotos)
                <form method="POST" action="{{ route('orders.item-photos.destroy', $photo) }}" onsubmit="return confirm('Hapus foto kondisi awal ini?')">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="text-xs font-medium text-danger-600 hover:underline">
                        Hapus foto
                    </button>
                </form>
            @endif
        </div>
    @empty
        <p class="text-sm text-gray-500">Belum ada foto kondisi awal.</p>
    @endforelse
</div>
