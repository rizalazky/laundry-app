<x-filament-panels::page>
    <div class="space-y-4">
        <div class="grid gap-3 sm:grid-cols-2">
            <div>
                <label for="subscriptionSearch" class="mb-1 block text-sm font-medium">Cari tenant atau paket</label>
                <x-filament::input.wrapper>
                    <x-filament::input
                        id="subscriptionSearch"
                        type="search"
                        wire:model.live.debounce.300ms="search"
                        placeholder="Nama tenant, email owner, atau paket..."
                    />
                </x-filament::input.wrapper>
            </div>
            <div>
                <label for="subscriptionStatus" class="mb-1 block text-sm font-medium">Status subscription</label>
                <x-filament::input.wrapper>
                    <select id="subscriptionStatus" wire:model.live="status" class="w-full border-0 bg-transparent text-sm focus:ring-0">
                        <option value="all">Semua status</option>
                        <option value="trialing">Trial</option>
                        <option value="active">Aktif</option>
                        <option value="past_due">Menunggak</option>
                        <option value="expired">Kedaluwarsa</option>
                        <option value="cancelled">Dibatalkan</option>
                    </select>
                </x-filament::input.wrapper>
            </div>
        </div>

        <div class="overflow-x-auto rounded-xl border border-gray-200 bg-white shadow-sm dark:border-gray-800 dark:bg-gray-900">
            <table class="w-full divide-y divide-gray-200 text-sm dark:divide-gray-800">
                <thead class="bg-gray-50 dark:bg-gray-800">
                    <tr>
                        <th class="px-4 py-3 text-left font-semibold">Tenant</th>
                        <th class="px-4 py-3 text-left font-semibold">Paket</th>
                        <th class="px-4 py-3 text-left font-semibold">Status</th>
                        <th class="px-4 py-3 text-left font-semibold">Periode Trial</th>
                        <th class="px-4 py-3 text-left font-semibold">Periode Berbayar</th>
                        <th class="px-4 py-3 text-left font-semibold">Grace Period</th>
                        <th class="px-4 py-3 text-left font-semibold">Diperbarui</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                    @forelse ($subscriptions as $subscription)
                        <tr wire:key="subscription-{{ $subscription->id }}">
                            <td class="px-4 py-3">
                                <div class="font-medium">{{ $subscription->tenant?->name ?? 'Tenant #'.$subscription->tenant_id }}</div>
                                <div class="text-xs text-gray-500">{{ $subscription->tenant?->owner_email ?? '—' }}</div>
                            </td>
                            <td class="px-4 py-3">
                                <div class="font-medium">{{ $subscription->plan?->name ?? '—' }}</div>
                                <div class="text-xs text-gray-500">{{ $subscription->plan?->code ?? 'Paket tidak tersedia' }}</div>
                            </td>
                            <td class="whitespace-nowrap px-4 py-3">
                                <x-filament::badge :color="match ($subscription->status) {
                                    'active' => 'success',
                                    'trialing' => 'info',
                                    'past_due' => 'warning',
                                    'expired', 'cancelled' => 'danger',
                                    default => 'gray',
                                }">
                                    {{ str($subscription->status)->replace('_', ' ')->title() }}
                                </x-filament::badge>
                            </td>
                            <td class="whitespace-nowrap px-4 py-3 text-gray-600 dark:text-gray-300">
                                {{ $subscription->trial_starts_at?->format('d M Y') ?? '—' }}
                                @if ($subscription->trial_ends_at)
                                    <div class="text-xs text-gray-500">s.d. {{ $subscription->trial_ends_at->format('d M Y H:i') }}</div>
                                @endif
                            </td>
                            <td class="whitespace-nowrap px-4 py-3 text-gray-600 dark:text-gray-300">
                                {{ $subscription->current_period_start?->format('d M Y') ?? '—' }}
                                @if ($subscription->current_period_end)
                                    <div class="text-xs text-gray-500">s.d. {{ $subscription->current_period_end->format('d M Y H:i') }}</div>
                                @endif
                            </td>
                            <td class="whitespace-nowrap px-4 py-3 text-gray-600 dark:text-gray-300">
                                {{ $subscription->grace_ends_at?->format('d M Y H:i') ?? '—' }}
                            </td>
                            <td class="whitespace-nowrap px-4 py-3 text-gray-500">
                                {{ $subscription->updated_at?->format('d M Y H:i') ?? '—' }}
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="px-4 py-10 text-center text-gray-500">Tidak ada data subscription yang cocok.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div>{{ $subscriptions->links() }}</div>
    </div>
</x-filament-panels::page>
