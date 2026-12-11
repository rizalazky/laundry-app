<x-filament-panels::page>
    <div class="space-y-8">\n    <div class="rounded-2xl bg-white p-5 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10 sm:p-6">
        <div class="flex flex-col justify-between gap-5 lg:flex-row lg:items-center">
            <div class="min-w-0 space-y-2">
                <div class="flex flex-wrap items-center gap-2">
                    <p class="text-xs font-semibold uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Langganan Anda</p>
                    <x-filament::badge :color="match ($subscription?->status) {
                        'active' => 'success',
                        'trialing' => 'info',
                        'past_due', 'grace_period' => 'warning',
                        'expired', 'cancelled' => 'danger',
                        default => 'gray',
                    }">
                        {{ str($subscription?->status ?? 'unknown')->replace('_', ' ')->title() }}
                    </x-filament::badge>
                </div>
                <div class="flex flex-wrap items-baseline gap-x-3 gap-y-1">
                    <h2 class="text-2xl font-bold tracking-tight text-gray-950 dark:text-white">{{ $subscription?->plan?->name ?? 'Belum berlangganan' }}</h2>
                    @if ($subscription?->current_period_end)
                        <span class="text-sm text-gray-500 dark:text-gray-400">Aktif sampai {{ $subscription->current_period_end->format('d M Y') }}</span>
                    @elseif ($subscription?->trial_ends_at)
                        <span class="text-sm text-gray-500 dark:text-gray-400">Trial sampai {{ $subscription->trial_ends_at->format('d M Y') }}</span>
                    @endif
                </div>
                <p class="text-sm text-gray-500 dark:text-gray-400">Kelola paket dan penagihan untuk operasional laundry Anda.</p>
            </div>
            <div class="grid grid-cols-2 gap-3 sm:min-w-64">
                <div class="rounded-xl bg-gray-50 px-4 py-3 dark:bg-gray-800">
                    <p class="text-xs text-gray-500 dark:text-gray-400">Mulai periode</p>
                    <p class="mt-1 text-sm font-semibold text-gray-950 dark:text-white">{{ $subscription?->current_period_start?->format('d M Y') ?? '—' }}</p>
                </div>
                <div class="rounded-xl bg-gray-50 px-4 py-3 dark:bg-gray-800">
                    <p class="text-xs text-gray-500 dark:text-gray-400">Akhir periode</p>
                    <p class="mt-1 text-sm font-semibold text-gray-950 dark:text-white">{{ $subscription?->current_period_end?->format('d M Y') ?? '—' }}</p>
                </div>
            </div>
        </div>
    </div>


        <section class="rounded-2xl bg-white p-6 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <div class="mb-8 text-center">
                <p class="text-sm font-semibold uppercase tracking-wider text-primary-600 dark:text-primary-400">Paket berlangganan</p>
                <h2 class="mt-2 text-3xl font-bold tracking-tight text-gray-950 dark:text-white sm:text-4xl">Pilih paket yang tepat untuk bisnis laundry Anda</h2>
                <p class="mx-auto mt-3 max-w-2xl text-sm leading-6 text-gray-500 dark:text-gray-400">Sesuaikan paket dengan kebutuhan outlet dan tim Anda. Anda dapat mengubah paket kapan saja.</p>
            </div>

            <div class="mb-8 flex flex-col items-center gap-3">
                <p class="text-sm font-medium text-gray-600 dark:text-gray-300">Pilih periode pembayaran</p>
                <div class="inline-flex rounded-full bg-gray-100 p-1.5 shadow-inner dark:bg-gray-800" role="group" aria-label="Periode berlangganan">
                    <button
                        type="button"
                        wire:click="$set('billingInterval', 'monthly')"
                        aria-pressed="{{ $billingInterval === 'monthly' ? 'true' : 'false' }}"
                        class="rounded-full px-6 py-2.5 text-sm font-semibold transition {{ $billingInterval === 'monthly' ? 'bg-white text-gray-950 shadow-sm dark:bg-gray-700 dark:text-white' : 'text-gray-500 hover:text-gray-900 dark:text-gray-400 dark:hover:text-white' }}"
                    >Bulanan</button>
                    <button
                        type="button"
                        wire:click="$set('billingInterval', 'yearly')"
                        aria-pressed="{{ $billingInterval === 'yearly' ? 'true' : 'false' }}"
                        class="flex items-center gap-2 rounded-full px-6 py-2.5 text-sm font-semibold transition {{ $billingInterval === 'yearly' ? 'bg-white text-gray-950 shadow-sm dark:bg-gray-700 dark:text-white' : 'text-gray-500 hover:text-gray-900 dark:text-gray-400 dark:hover:text-white' }}"
                    >Tahunan <span class="rounded-full bg-emerald-100 px-2 py-0.5 text-xs font-bold text-emerald-700 dark:bg-emerald-900/50 dark:text-emerald-300">Lebih hemat</span></button>
                </div>
            </div>

            @if ($plans->isEmpty())
                <p class="py-6 text-center text-sm text-gray-500 dark:text-gray-400">
                    Belum ada paket yang tersedia. Silakan hubungi administrator platform.
                </p>
            @else
                <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                    @foreach ($plans as $plan)
                        @php
                            $planPrice = $billingInterval === 'yearly' ? $plan->yearly_price : $plan->monthly_price;
                            $currentPrice = $subscription?->plan
                                ? ($billingInterval === 'yearly' ? $subscription->plan->yearly_price : $subscription->plan->monthly_price)
                                : null;
                            $isCurrentPlan = $subscription?->plan_id === $plan->id;
                            $isInitialPurchase = $subscription && $subscription->current_period_start === null && $subscription->current_period_end === null;
                            $isUpgrade = !$isInitialPurchase && $currentPrice !== null && $planPrice !== null && (float) $planPrice > (float) $currentPrice;
                            $isDowngrade = !$isInitialPurchase && $currentPrice !== null && $planPrice !== null && (float) $planPrice < (float) $currentPrice;
                        @endphp

                        <article class="relative flex h-full flex-col rounded-2xl border {{ $isCurrentPlan ? 'border-primary-400 ring-2 ring-primary-400/30' : 'border-gray-200 dark:border-gray-700' }} bg-white p-6 transition duration-200 hover:-translate-y-1 hover:shadow-lg dark:bg-gray-900">
                            <div class="flex items-start justify-between gap-3">
                                <div>
                                    <h3 class="text-lg font-semibold text-gray-950 dark:text-white">{{ $plan->name }}</h3>
                                    @if ($plan->description)
                                        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ $plan->description }}</p>
                                    @endif
                                </div>
                                @if ($isCurrentPlan)
                                    <x-filament::badge color="success">Paket saat ini</x-filament::badge>
                                @endif
                            </div>

                            <div class="mt-5">
                                <p class="text-xs text-gray-500 dark:text-gray-400">{{ $billingInterval === 'yearly' ? 'Tagihan tahunan' : 'Tagihan bulanan' }}</p>
                                <p class="mt-1 text-3xl font-extrabold tracking-tight text-gray-950 dark:text-white">
                                    @if ($planPrice === null)
                                        Tidak tersedia
                                    @elseif ((float) $planPrice <= 0)
                                        Gratis
                                    @else
                                        {{ $plan->currency }} {{ \App\Support\MoneyFormatter::format($planPrice) }}
                                    @endif
                                </p>
                                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                    {{ $billingInterval === 'yearly' ? 'per tahun' : 'per bulan' }}
                                </p>
                            </div>

                            @if ($plan->features->isNotEmpty())
                                <div class="mt-5 flex-1">
                                    <p class="mb-2 text-sm font-medium text-gray-950 dark:text-white">Fitur dan limit</p>
                                    <ul class="space-y-2 text-sm">
                                        @foreach ($plan->features as $feature)
                                            <li class="flex items-start justify-between gap-3">
                                                <span class="text-gray-600 dark:text-gray-300">{{ match ($feature->feature_code) {
                                                    'max_outlets' => 'Maksimal Outlet',
                                                    'max_users' => 'Maksimal Pengguna',
                                                    default => str($feature->feature_code)->replace('_', ' ')->title(),
                                                } }}</span>
                                                <span class="text-right font-medium text-gray-950 dark:text-white">
                                                    @if (is_bool($feature->value))
                                                        {{ $feature->value ? 'Termasuk' : 'Tidak termasuk' }}
                                                    @elseif ($feature->value === 'unlimited')
                                                        Tanpa batas
                                                    @elseif ($feature->value === null)
                                                        —
                                                    @else
                                                        {{ $feature->value }}
                                                    @endif
                                                </span>
                                            </li>
                                        @endforeach
                                    </ul>
                                </div>
                            @else
                                <p class="mt-5 flex-1 text-sm text-gray-500 dark:text-gray-400">Detail fitur dan limit belum dikonfigurasi.</p>
                            @endif

                            <div class="mt-6">
                                @if ($isCurrentPlan)
                                    <div class="flex w-full items-center justify-center gap-2 rounded-xl bg-primary-50 px-4 py-3 text-sm font-semibold text-primary-700 dark:bg-primary-950/40 dark:text-primary-300">
                                        <x-filament::icon icon="heroicon-m-check-circle" class="h-5 w-5" />
                                        Paket saat ini
                                    </div>
                                @elseif ($planPrice !== null)
                                    <x-filament::button
                                        class="w-full"
                                        size="lg"
                                        wire:click="startCheckout({{ $plan->id }})"
                                        wire:loading.attr="disabled"
                                        wire:target="startCheckout({{ $plan->id }})"
                                    >
                                        Upgrade plan
                                        <x-slot name="icon">
                                            <x-filament::icon icon="heroicon-m-arrow-up-right" />
                                        </x-slot>
                                    </x-filament::button>
                                @endif
                            </div>
                        </article>
                    @endforeach
                </div>
            @endif


        </section>

        @if ($checkoutSession)
            @php $quote = $checkoutSession->quote_snapshot ?? []; @endphp
            <div
                class="fixed inset-0 z-[100] flex items-center justify-center overflow-y-auto bg-gray-950/60 p-4 backdrop-blur-sm"
                role="dialog"
                aria-modal="true"
                aria-labelledby="checkout-review-title"
            >
                <div class="my-auto w-full max-w-2xl overflow-hidden rounded-2xl bg-white shadow-2xl ring-1 ring-gray-950/10 dark:bg-gray-900 dark:ring-white/10">
                    <div class="flex items-start justify-between border-b border-gray-200 px-6 py-5 dark:border-gray-800">
                        <div>
                            <p class="text-xs font-semibold uppercase tracking-wider text-primary-600 dark:text-primary-400">Checkout</p>
                            <h2 id="checkout-review-title" class="mt-1 text-xl font-bold text-gray-950 dark:text-white">Review pembelian</h2>
                            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Pastikan detail paket dan pembayaran sudah benar.</p>
                        </div>
                        <button type="button" wire:click="cancelCheckout" aria-label="Tutup review" class="rounded-lg p-2 text-gray-400 transition hover:bg-gray-100 hover:text-gray-700 dark:hover:bg-gray-800 dark:hover:text-gray-200">
                            <x-filament::icon icon="heroicon-m-x-mark" class="h-5 w-5" />
                        </button>
                    </div>
                    <div class="max-h-[70vh] space-y-4 overflow-y-auto p-6">
                <div class="grid gap-4 md:grid-cols-2">
                    <div class="rounded-xl bg-gray-50 p-4 dark:bg-gray-800">
                        <p class="text-xs text-gray-500 dark:text-gray-400">Paket yang dipilih</p>
                        <p class="mt-1 text-lg font-semibold text-gray-950 dark:text-white">{{ $quote['plan_name'] ?? $checkoutSession->plan?->name }}</p>
                        <p class="text-sm text-gray-600 dark:text-gray-300">{{ ucfirst($quote['billing_interval'] ?? $checkoutSession->billing_interval) }}</p>
                        <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">Harga paket</p>
                        <p class="font-semibold text-gray-950 dark:text-white">
                            {{ $quote['currency'] ?? 'IDR' }} {{ \App\Support\MoneyFormatter::format($quote['unit_price'] ?? 0) }}
                        </p>
                    </div>

                    @if (($quote['change_type'] ?? null) === 'downgrade')
                        <div class="rounded-xl border border-info-200 p-4 dark:border-info-800">
                            <x-filament::badge color="info">Downgrade terjadwal</x-filament::badge>
                            <p class="mt-3 text-sm text-gray-700 dark:text-gray-200">Tidak ada invoice atau pembayaran sekarang. Paket saat ini tetap aktif sampai periode berakhir.</p>
                            <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">Paket baru mulai</p>
                            <p class="font-semibold text-gray-950 dark:text-white">{{ isset($quote['effective_at']) ? \Illuminate\Support\Carbon::parse($quote['effective_at'])->format('d M Y H:i') : '—' }}</p>
                            <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">Tagihan periode berikutnya</p>
                            <p class="text-lg font-bold text-gray-950 dark:text-white">{{ $quote['currency'] ?? 'IDR' }} {{ \App\Support\MoneyFormatter::format($quote['next_period_amount'] ?? 0) }}</p>
                        </div>
                    @elseif (($quote['change_type'] ?? null) === 'upgrade')
                        <div class="rounded-xl border border-primary-200 p-4 dark:border-primary-800">
                            <x-filament::badge color="success">Upgrade prorata</x-filament::badge>
                            <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">Paket saat ini</p>
                            <p class="font-medium text-gray-950 dark:text-white">{{ $quote['current_plan_name'] ?? '—' }}</p>
                            <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">Selisih harga paket</p>
                            <p class="font-medium text-gray-950 dark:text-white">{{ $quote['currency'] ?? 'IDR' }} {{ \App\Support\MoneyFormatter::format($quote['price_difference'] ?? 0) }}</p>
                            <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">Dibayar sekarang (prorata)</p>
                            <p class="text-2xl font-bold text-primary-700 dark:text-primary-300">{{ $quote['currency'] ?? 'IDR' }} {{ \App\Support\MoneyFormatter::format($quote['amount_due_now'] ?? 0) }}</p>
                            <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">Paket baru aktif setelah pembayaran tervalidasi.</p>
                        </div>
                    @else
                        <div class="rounded-xl bg-gray-50 p-4 dark:bg-gray-800">
                            <p class="text-xs text-gray-500 dark:text-gray-400">Total pembayaran setelah konfirmasi</p>
                            <p class="mt-1 text-2xl font-bold text-gray-950 dark:text-white">{{ $quote['currency'] ?? 'IDR' }} {{ \App\Support\MoneyFormatter::format($quote['amount_due_now'] ?? 0) }}</p>
                            <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">Periode layanan: {{ isset($quote['period_start']) ? \Illuminate\Support\Carbon::parse($quote['period_start'])->format('d M Y') : '—' }} – {{ isset($quote['period_end']) ? \Illuminate\Support\Carbon::parse($quote['period_end'])->format('d M Y') : '—' }}</p>
                        </div>
                    @endif
                </div>

                @if ($checkoutSession->status === 'quote_changed')
                    <div class="mt-4 rounded-lg border border-warning-300 bg-warning-50 p-3 text-sm text-warning-800 dark:border-warning-700 dark:bg-warning-950 dark:text-warning-200">
                        Harga atau periode berubah sejak checkout dimulai. Tinjau ringkasan terbaru sebelum mengonfirmasi.
                    </div>
                @endif

                <div class="mt-5 flex flex-wrap gap-3">
                    <x-filament::button wire:click="confirmCheckout" wire:loading.attr="disabled" wire:target="confirmCheckout">
                        Konfirmasi {{ ($quote['change_type'] ?? null) === 'downgrade' ? 'jadwal downgrade' : 'pembelian' }}
                    </x-filament::button>
                    <x-filament::button color="gray" outlined wire:click="cancelCheckout" wire:loading.attr="disabled" wire:target="cancelCheckout">
                        Batalkan
                    </x-filament::button>
                </div>

                    </div>
                </div>
            </div>
        @endif

        @if ($scheduledPlanChange)
            <section class="rounded-2xl bg-white p-6 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                <h2 class="mb-4 text-xl font-bold text-gray-950 dark:text-white">Perubahan paket terjadwal</h2>
                <div class="flex flex-col justify-between gap-4 sm:flex-row sm:items-center">
                    <div>
                        <x-filament::badge color="{{ $scheduledPlanChange->status === 'scheduled' ? 'info' : 'warning' }}">{{ $scheduledPlanChange->status === 'scheduled' ? 'Scheduled' : 'Invoice diterbitkan' }}</x-filament::badge>
                        <p class="mt-2 font-semibold text-gray-950 dark:text-white">{{ $scheduledPlanChange->fromPlan?->name }} → {{ $scheduledPlanChange->toPlan?->name }}</p>
                        @if ($scheduledPlanChange->status === 'scheduled')
                            <p class="text-sm text-gray-600 dark:text-gray-300">Berlaku {{ $scheduledPlanChange->effective_at->format('d M Y H:i') }}. Invoice akan dibuat saat periode saat ini berakhir.</p>
                        @else
                            <p class="text-sm text-gray-600 dark:text-gray-300">Invoice sudah diterbitkan. Paket berubah setelah pembayaran tervalidasi.</p>
                        @endif
                    </div>
                    @if ($scheduledPlanChange->status === 'scheduled')
                        <x-filament::button color="gray" outlined wire:click="cancelScheduledDowngrade" wire:confirm="Batalkan jadwal downgrade ini?">
                            Batalkan jadwal
                        </x-filament::button>
                    @endif
                </div>
            </section>
        @endif

        @if ($upgradeBreakdown)
            <section class="rounded-2xl bg-white p-6 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                <h2 class="mb-3 text-xl font-bold text-gray-950 dark:text-white">Rincian upgrade yang menunggu pembayaran</h2>
                <p class="text-sm text-gray-600 dark:text-gray-300">Total invoice prorata tersimpan: {{ $upgradeBreakdown['invoice']->currency }} {{ \App\Support\MoneyFormatter::format($upgradeBreakdown['invoice']->total_amount) }}.</p>
            </section>
        @endif

        <section class="rounded-2xl bg-white p-6 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <div class="mb-5">
                <h2 class="text-xl font-bold text-gray-950 dark:text-white">Riwayat pembayaran</h2>
                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Invoice menampilkan periode layanan, bukan hanya tanggal penerbitan atau pembayaran.</p>
            </div>

            {{ $this->table }}

            @unless ($gatewayConfigured)
                <p class="mt-4 text-sm text-warning-600">Payment gateway belum dikonfigurasi. Hubungi administrator platform.</p>
            @endunless
        </section>
    </div>
</x-filament-panels::page>
