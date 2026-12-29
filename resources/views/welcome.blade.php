<!DOCTYPE html>
<html lang="id" class="scroll-smooth">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ config('app.name', 'Laundry App') }} — Aplikasi Kasir & Manajemen Laundry</title>
    <meta name="description" content="Kelola outlet, kasir, produksi, struk WhatsApp, tracking pesanan, QRIS, inventori, karyawan, dan keuangan laundry Anda dalam satu platform.">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen bg-slate-50 font-sans text-slate-900 antialiased">

    {{-- ===================== NAV ===================== --}}
    <header class="sticky top-0 z-40 border-b border-slate-200 bg-white/90 backdrop-blur">
        <nav class="mx-auto flex max-w-6xl items-center justify-between px-6 py-4" aria-label="Utama">
            <a href="{{ route('home') }}" class="flex items-center gap-2 font-bold tracking-tight">
                <span class="flex h-9 w-9 items-center justify-center rounded-lg bg-amber-500 text-slate-950" aria-hidden="true">
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M3 7a2 2 0 012-2h4l2 2h8a2 2 0 012 2v8a2 2 0 01-2 2H5a2 2 0 01-2-2V7z" opacity="0"/><circle cx="12" cy="13" r="5"/><path stroke-linecap="round" d="M5 4h14M7 4v3m10-3v3"/></svg>
                </span>
                {{ config('app.name', 'Laundry App') }}
            </a>
            <div class="hidden items-center gap-8 text-sm font-medium text-slate-600 md:flex">
                <a href="#fitur" class="hover:text-slate-950">Fitur</a>
                <a href="#cara-kerja" class="hover:text-slate-950">Cara Kerja</a>
                <a href="#multi-outlet" class="hover:text-slate-950">Multi-Outlet</a>
                <a href="#harga" class="hover:text-slate-950">Harga</a>
                <a href="#faq" class="hover:text-slate-950">FAQ</a>
            </div>
            <div class="flex items-center gap-3">
                <a href="{{ route('filament.app.auth.login') }}" class="hidden text-sm font-semibold text-slate-700 hover:text-slate-950 sm:inline">Masuk</a>
                <a href="{{ route('register') }}" class="inline-flex items-center justify-center rounded-lg bg-amber-500 px-4 py-2 text-sm font-semibold text-slate-950 shadow-sm transition hover:bg-amber-400">
                    Coba Gratis
                </a>
            </div>
        </nav>
    </header>

    <main>
        {{-- ===================== HERO ===================== --}}
        <section class="mx-auto max-w-6xl px-6 pb-16 pt-14 sm:pt-20">
            <div class="grid items-center gap-12 lg:grid-cols-2">
                <div>
                    <p class="text-sm font-semibold uppercase tracking-[0.18em] text-amber-700">Aplikasi laundry untuk pemilik & kasir</p>
                    <h1 class="mt-4 text-4xl font-bold leading-tight tracking-tight sm:text-5xl">
                        Kasir cepat, pelanggan tenang, bisnis laundry terkendali.
                    </h1>
                    <p class="mt-5 max-w-xl text-lg leading-8 text-slate-600">
                        Satu platform untuk mengelola outlet, pelanggan, transaksi, produksi, inventori, karyawan, dan keuangan —
                        lengkap dengan struk & link tracking via WhatsApp dan pembayaran QRIS.
                    </p>

                    @if (session('status'))
                        <div class="mt-6 rounded-lg border border-green-200 bg-green-50 p-4 text-sm text-green-800" role="status">
                            {{ session('status') }}
                        </div>
                    @endif

                    <div class="mt-8 flex flex-col gap-3 sm:flex-row">
                        <a href="{{ route('register') }}" class="inline-flex items-center justify-center rounded-lg bg-amber-500 px-6 py-3 text-sm font-semibold text-slate-950 shadow-sm transition hover:bg-amber-400">
                            Daftar pemilik laundry
                        </a>
                        <a href="#fitur" class="inline-flex items-center justify-center rounded-lg border border-slate-300 bg-white px-6 py-3 text-sm font-semibold text-slate-700 transition hover:bg-slate-100">
                            Lihat fitur
                        </a>
                    </div>
                    <p class="mt-4 text-sm text-slate-500">Mulai dengan masa trial, tanpa ribet.</p>
                </div>

                {{-- Product visual: CSS mock, replace with real screenshot when available --}}
                <div class="relative" aria-hidden="true">
                    <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-xl">
                        <div class="flex items-center justify-between border-b border-slate-100 pb-4">
                            <div>
                                <p class="text-xs font-medium uppercase tracking-wide text-slate-400">Dashboard outlet</p>
                                <p class="font-bold">Hari ini</p>
                            </div>
                            <span class="rounded-full bg-green-100 px-3 py-1 text-xs font-semibold text-green-800">Outlet buka</span>
                        </div>
                        <div class="mt-4 grid grid-cols-3 gap-3 text-center">
                            <div class="rounded-xl bg-slate-50 p-3">
                                <p class="text-lg font-bold">48</p>
                                <p class="text-xs text-slate-500">Pesanan</p>
                            </div>
                            <div class="rounded-xl bg-slate-50 p-3">
                                <p class="text-lg font-bold">12</p>
                                <p class="text-xs text-slate-500">Siap diambil</p>
                            </div>
                            <div class="rounded-xl bg-amber-50 p-3">
                                <p class="text-lg font-bold text-amber-800">QRIS</p>
                                <p class="text-xs text-slate-500">Terbayar</p>
                            </div>
                        </div>
                        <ul class="mt-4 space-y-3 text-sm">
                            <li class="flex items-center justify-between rounded-lg border border-slate-100 px-3 py-2">
                                <span>Cuci kiloan — 5 kg</span>
                                <span class="rounded-full bg-blue-100 px-2 py-0.5 text-xs font-semibold text-blue-800">Produksi</span>
                            </li>
                            <li class="flex items-center justify-between rounded-lg border border-slate-100 px-3 py-2">
                                <span>Cuci satuan — jas</span>
                                <span class="rounded-full bg-green-100 px-2 py-0.5 text-xs font-semibold text-green-800">Siap diambil</span>
                            </li>
                            <li class="flex items-center justify-between rounded-lg border border-slate-100 px-3 py-2">
                                <span>Struk + tracking terkirim</span>
                                <span class="rounded-full bg-emerald-100 px-2 py-0.5 text-xs font-semibold text-emerald-800">WhatsApp</span>
                            </li>
                        </ul>
                    </div>
                    <div class="absolute -bottom-6 -left-4 hidden w-56 rounded-2xl border border-slate-200 bg-white p-4 shadow-lg sm:block">
                        <p class="text-xs font-semibold text-emerald-700">WhatsApp pelanggan</p>
                        <p class="mt-1 text-sm text-slate-600">Pesanan Anda siap diambil. Lacak status & bayar QRIS di link tracking.</p>
                    </div>
                </div>
            </div>
        </section>

        {{-- ===================== PAIN POINTS ===================== --}}
        <section class="border-y border-slate-200 bg-white">
            <div class="mx-auto max-w-6xl px-6 py-16">
                <h2 class="text-3xl font-bold tracking-tight">Masih kelola laundry dengan catatan manual?</h2>
                <p class="mt-3 max-w-2xl text-slate-600">Masalah yang paling sering membuat pemilik laundry kehilangan waktu dan uang:</p>
                <div class="mt-10 grid gap-6 sm:grid-cols-2 lg:grid-cols-4">
                    @foreach ([
                        ['Struk hilang, pesanan tertukar', 'Catatan kertas sulit dilacak saat pelanggan bertanya status pesanannya.'],
                        ['Pelanggan terus bertanya', '“Sudah jadi belum?” — telepon dan chat yang sama setiap hari.'],
                        ['Uang tidak jelas ke mana', 'Omzet, pengeluaran, dan gaji karyawan tercatat terpisah-pisah.'],
                        ['Outlet bertambah, kontrol berkurang', 'Semakin banyak cabang, semakin sulit memantau produksi dan kasir.'],
                    ] as [$title, $body])
                        <div class="rounded-2xl border border-slate-200 bg-slate-50 p-6">
                            <h3 class="font-semibold">{{ $title }}</h3>
                            <p class="mt-2 text-sm leading-6 text-slate-600">{{ $body }}</p>
                        </div>
                    @endforeach
                </div>
            </div>
        </section>

        {{-- ===================== FEATURES ===================== --}}
        <section id="fitur" class="mx-auto max-w-6xl scroll-mt-24 px-6 py-16">
            <p class="text-sm font-semibold uppercase tracking-[0.18em] text-amber-700">Fitur</p>
            <h2 class="mt-3 text-3xl font-bold tracking-tight">Semua operasional laundry, satu aplikasi</h2>
            <div class="mt-10 grid gap-6 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ([
                    ['Kasir (POS) cepat', 'Buat pesanan kiloan & satuan, promo, pembayaran tunai, QRIS, DP, dan bayar nanti — dirancang untuk antrean jam sibuk.'],
                    ['Struk & tracking via WhatsApp', 'Satu tombol dari kasir: pelanggan menerima struk dan link tracking status pesanan. Tanpa biaya API WhatsApp.'],
                    ['Bayar QRIS dari link tracking', 'Pelanggan bisa melunasi dari halaman tracking, pembayaran langsung tercatat di kasir.'],
                    ['Produksi & workshop', 'Pantau tahap cuci, kering, setrika, hingga siap diambil — termasuk alur outlet ke workshop.'],
                    ['Kurir antar-jemput', 'Tugas kurir untuk penjemputan dan pengantaran tercatat dan terpantau.'],
                    ['Inventori', 'Stok deterjen, pewangi, plastik, dan bahan lain terkontrol per lokasi.'],
                    ['Laporan & akuntansi', 'Laporan penjualan, pengeluaran, dan pembukuan rapi untuk keputusan bisnis.'],
                    ['Karyawan & payroll', 'Absensi, peran & izin akses per staf, hingga penggajian.'],
                    ['Membership, loyalti & promo', 'Paket member, poin loyalti, voucher, dan promo untuk pelanggan setia.'],
                ] as [$title, $body])
                    <div class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
                        <span class="flex h-10 w-10 items-center justify-center rounded-lg bg-amber-100 text-amber-800" aria-hidden="true">
                            <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                        </span>
                        <h3 class="mt-4 font-semibold">{{ $title }}</h3>
                        <p class="mt-2 text-sm leading-6 text-slate-600">{{ $body }}</p>
                    </div>
                @endforeach
            </div>
        </section>

        {{-- ===================== HOW IT WORKS ===================== --}}
        <section id="cara-kerja" class="scroll-mt-24 border-y border-slate-200 bg-white">
            <div class="mx-auto max-w-6xl px-6 py-16">
                <p class="text-sm font-semibold uppercase tracking-[0.18em] text-amber-700">Cara kerja</p>
                <h2 class="mt-3 text-3xl font-bold tracking-tight">Dari pesanan masuk sampai diambil pelanggan</h2>
                <ol class="mt-10 grid gap-6 md:grid-cols-5">
                    @foreach ([
                        ['1. Kasir buat pesanan', 'Input layanan, berat/jumlah, dan pembayaran di POS.'],
                        ['2. Struk via WhatsApp', 'Pelanggan menerima struk + link tracking status pesanan.'],
                        ['3. Produksi terpantau', 'Status bergerak dari cuci, kering, setrika, sampai siap.'],
                        ['4. Notifikasi siap diambil', 'Kasir kirim pemberitahuan WhatsApp saat pesanan selesai.'],
                        ['5. Bayar QRIS', 'Pelanggan melunasi dari link tracking atau di kasir.'],
                    ] as [$title, $body])
                        <li class="rounded-2xl bg-slate-50 p-5">
                            <h3 class="font-semibold">{{ $title }}</h3>
                            <p class="mt-2 text-sm leading-6 text-slate-600">{{ $body }}</p>
                        </li>
                    @endforeach
                </ol>
            </div>
        </section>

        {{-- ===================== MULTI-OUTLET ===================== --}}
        <section id="multi-outlet" class="mx-auto max-w-6xl scroll-mt-24 px-6 py-16">
            <div class="grid items-center gap-10 lg:grid-cols-2">
                <div>
                    <p class="text-sm font-semibold uppercase tracking-[0.18em] text-amber-700">Multi-outlet & workshop</p>
                    <h2 class="mt-3 text-3xl font-bold tracking-tight">Satu outlet hari ini, banyak outlet nanti — tetap terkendali</h2>
                    <p class="mt-4 leading-7 text-slate-600">
                        Setiap outlet dan workshop punya konteks datanya sendiri. Pemilik memantau semua cabang dari satu dashboard,
                        kasir hanya melihat outletnya, dan produksi terpusat di workshop tetap terpantau statusnya.
                    </p>
                    <ul class="mt-6 space-y-3 text-sm text-slate-700">
                        @foreach (['Harga layanan bisa berbeda per outlet', 'Peran & izin akses per staf dan per cabang', 'Laporan gabungan dan per outlet', 'Data antar-bisnis terisolasi dan aman'] as $item)
                            <li class="flex gap-3">
                                <svg xmlns="http://www.w3.org/2000/svg" class="mt-0.5 h-5 w-5 shrink-0 text-amber-600" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                                <span>{{ $item }}</span>
                            </li>
                        @endforeach
                    </ul>
                </div>
                <div class="rounded-2xl bg-slate-900 p-6 text-white shadow-xl" aria-hidden="true">
                    <p class="text-sm font-semibold uppercase tracking-wide text-amber-400">Untuk pemilik</p>
                    <ul class="mt-4 space-y-4 text-sm">
                        <li class="flex justify-between border-b border-white/10 pb-3"><span>Outlet A</span><span class="font-semibold">Beroperasi</span></li>
                        <li class="flex justify-between border-b border-white/10 pb-3"><span>Outlet B</span><span class="font-semibold">Beroperasi</span></li>
                        <li class="flex justify-between border-b border-white/10 pb-3"><span>Workshop</span><span class="font-semibold">Produksi berjalan</span></li>
                        <li class="flex justify-between"><span>Laporan hari ini</span><span class="font-semibold text-amber-400">Siap dilihat</span></li>
                    </ul>
                </div>
            </div>
        </section>

        {{-- ===================== PRICING ===================== --}}
        {{-- Data paket sama persis dengan halaman billing owner: App\Models\Plan + relasi features. --}}
        <section id="harga" class="scroll-mt-24 border-y border-slate-200 bg-white">
            <div class="mx-auto max-w-6xl px-6 py-16">
                <p class="text-center text-sm font-semibold uppercase tracking-[0.18em] text-amber-700">Paket berlangganan</p>
                <h2 class="mt-3 text-center text-3xl font-bold tracking-tight">Pilih paket yang tepat untuk bisnis laundry Anda</h2>
                <p class="mx-auto mt-3 max-w-2xl text-center text-slate-600">Daftar gratis dan mulai dengan masa trial. Setelah trial, pembayaran paket dilakukan langsung dari halaman billing di dashboard owner melalui Midtrans — tanpa perlu menghubungi admin.</p>

                @php
                    // Query yang sama dengan Billing::getViewData() agar harga di landing
                    // selalu sama dengan harga di halaman billing. Controller boleh
                    // melewatkan $plans; jika tidak, query langsung di sini.
                    // rescue(): landing tidak boleh 500 hanya karena tabel plans
                    // belum termigrasi (mis. ExampleTest tanpa RefreshDatabase)
                    // atau database sedang tidak tersedia; tampilkan fallback kosong.
                    $plans = $plans ?? rescue(
                        fn () => \App\Models\Plan::query()
                            ->where('is_active', true)
                            ->with('features')
                            ->orderBy('sort_order')
                            ->orderBy('name')
                            ->get(),
                        collect(),
                        report: false,
                    );

                    $hasYearlyPricing = $plans->contains(fn ($plan) => $plan->yearly_price !== null);
                @endphp

                @if ($hasYearlyPricing)
                    <div class="mt-8 flex flex-col items-center gap-3">
                        <p class="text-sm font-medium text-slate-600">Pilih periode pembayaran</p>
                        <div class="inline-flex rounded-full bg-slate-100 p-1.5 shadow-inner" role="group" aria-label="Periode berlangganan">
                            <button type="button" data-billing-toggle="monthly" aria-pressed="true" class="rounded-full bg-white px-6 py-2.5 text-sm font-semibold text-slate-950 shadow-sm transition">Bulanan</button>
                            <button type="button" data-billing-toggle="yearly" aria-pressed="false" class="flex items-center gap-2 rounded-full px-6 py-2.5 text-sm font-semibold text-slate-500 transition hover:text-slate-900">Tahunan <span class="rounded-full bg-emerald-100 px-2 py-0.5 text-xs font-bold text-emerald-700">Lebih hemat</span></button>
                        </div>
                    </div>
                @endif

                <div class="mt-10 grid gap-6 md:grid-cols-3">
                    @forelse ($plans as $plan)
                        <div class="flex flex-col rounded-2xl border {{ $plan->code === 'pro' ? 'border-amber-400 ring-2 ring-amber-200' : 'border-slate-200' }} bg-white p-6 shadow-sm">
                            @if ($plan->code === 'pro')
                                <p class="mb-3 inline-flex w-fit rounded-full bg-amber-100 px-3 py-1 text-xs font-semibold text-amber-800">Untuk bisnis bertumbuh</p>
                            @endif
                            <h3 class="text-lg font-bold">{{ $plan->name }}</h3>
                            @if ($plan->description)
                                <p class="mt-1 text-sm text-slate-600">{{ $plan->description }}</p>
                            @endif

                            @foreach (['monthly' => ['price' => $plan->monthly_price, 'label' => 'Tagihan bulanan', 'per' => 'per bulan'], 'yearly' => ['price' => $plan->yearly_price, 'label' => 'Tagihan tahunan', 'per' => 'per tahun']] as $interval => $pricing)
                                <div class="mt-5 {{ $interval === 'yearly' ? 'hidden' : '' }}" data-billing-price="{{ $interval }}">
                                    <p class="text-xs text-slate-500">{{ $pricing['label'] }}</p>
                                    <p class="mt-1 text-3xl font-extrabold tracking-tight">
                                        @if ($pricing['price'] === null)
                                            Tidak tersedia
                                        @elseif ((float) $pricing['price'] <= 0)
                                            Trial gratis
                                        @else
                                            {{ $plan->currency }} {{ \App\Support\MoneyFormatter::format($pricing['price']) }}
                                        @endif
                                    </p>
                                    <p class="mt-1 text-xs text-slate-500">
                                        @if ($pricing['price'] !== null && (float) $pricing['price'] <= 0)
                                            Harga paket tampil di halaman billing dashboard
                                        @else
                                            {{ $pricing['per'] }}
                                        @endif
                                    </p>
                                </div>
                            @endforeach

                            @if ($plan->features->isNotEmpty())
                                <div class="mt-6 flex-1">
                                    <p class="mb-2 text-sm font-medium">Fitur dan limit</p>
                                    <ul class="space-y-2 text-sm">
                                        @foreach ($plan->features as $feature)
                                            <li class="flex items-start justify-between gap-3">
                                                <span class="text-slate-600">{{ match ($feature->feature_code) {
                                                    'max_outlets' => 'Maksimal Outlet',
                                                    'max_users' => 'Maksimal Pengguna',
                                                    default => str($feature->feature_code)->replace('_', ' ')->title(),
                                                } }}</span>
                                                <span class="text-right font-medium">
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
                                <p class="mt-6 flex-1 text-sm text-slate-500">Detail fitur dan limit belum dikonfigurasi.</p>
                            @endif

                            <a href="{{ route('register') }}" class="mt-8 inline-flex items-center justify-center rounded-lg {{ $plan->code === 'pro' ? 'bg-amber-500 text-slate-950 hover:bg-amber-400' : 'border border-slate-300 bg-white text-slate-700 hover:bg-slate-100' }} px-6 py-3 text-sm font-semibold transition">
                                Mulai trial {{ $plan->name }}
                            </a>
                        </div>
                    @empty
                        <p class="text-center text-slate-600 md:col-span-3">Informasi paket segera tersedia. <a class="font-semibold text-amber-700 underline" href="{{ route('register') }}">Daftar untuk mulai trial</a>.</p>
                    @endforelse
                </div>

                @if ($hasYearlyPricing)
                    <script>
                        document.querySelectorAll('[data-billing-toggle]').forEach(function (button) {
                            button.addEventListener('click', function () {
                                var interval = button.getAttribute('data-billing-toggle');
                                document.querySelectorAll('[data-billing-price]').forEach(function (price) {
                                    price.classList.toggle('hidden', price.getAttribute('data-billing-price') !== interval);
                                });
                                document.querySelectorAll('[data-billing-toggle]').forEach(function (toggle) {
                                    var active = toggle === button;
                                    toggle.setAttribute('aria-pressed', active ? 'true' : 'false');
                                    toggle.classList.toggle('bg-white', active);
                                    toggle.classList.toggle('text-slate-950', active);
                                    toggle.classList.toggle('shadow-sm', active);
                                    toggle.classList.toggle('text-slate-500', !active);
                                });
                            });
                        });
                    </script>
                @endif
            </div>
        </section>

        {{-- ===================== FAQ ===================== --}}
        <section id="faq" class="mx-auto max-w-3xl scroll-mt-24 px-6 py-16">
            <h2 class="text-center text-3xl font-bold tracking-tight">Pertanyaan umum</h2>
            <div class="mt-10 space-y-4">
                @foreach ([
                    ['Apakah pelanggan perlu install aplikasi?', 'Tidak. Pelanggan cukup membuka link tracking dari WhatsApp untuk melihat status pesanan dan membayar QRIS.'],
                    ['Apakah WhatsApp-nya berbayar?', 'Notifikasi dikirim kasir melalui tombol WhatsApp di aplikasi, tanpa biaya API WhatsApp tambahan.'],
                    ['Bisa untuk banyak outlet?', 'Bisa. Setiap outlet dan workshop terpisah datanya, pemilik memantau semuanya dari satu dashboard.'],
                    ['Bagaimana cara mulai?', 'Daftar gratis sebagai pemilik laundry untuk mendapatkan masa trial, buat outlet pertama, masukkan layanan dan harga, lalu kasir bisa langsung membuat pesanan.'],
                    ['Bagaimana cara membayar paket?', 'Setelah masa trial, owner membayar paket langsung dari halaman billing di dashboard melalui Midtrans. Tidak perlu menghubungi admin untuk aktivasi.'],
                    ['Apakah data bisnis saya aman?', 'Data setiap bisnis terisolasi, akses staf dibatasi peran dan izin, dan login dilindungi verifikasi email serta MFA.'],
                ] as [$question, $answer])
                    <details class="rounded-2xl border border-slate-200 bg-white p-5">
                        <summary class="cursor-pointer font-semibold">{{ $question }}</summary>
                        <p class="mt-2 text-sm leading-6 text-slate-600">{{ $answer }}</p>
                    </details>
                @endforeach
            </div>
        </section>

        {{-- ===================== FINAL CTA ===================== --}}
        <section class="mx-auto max-w-6xl px-6 pb-20">
            <div class="rounded-3xl bg-slate-900 px-6 py-14 text-center text-white">
                <h2 class="text-3xl font-bold tracking-tight">Siap membuat laundry Anda lebih rapi?</h2>
                <p class="mx-auto mt-3 max-w-xl text-slate-300">Daftar hari ini, buat outlet pertama, dan rasakan kasir yang lebih cepat dengan pelanggan yang selalu tahu status pesanannya.</p>
                <a href="{{ route('register') }}" class="mt-8 inline-flex items-center justify-center rounded-lg bg-amber-500 px-8 py-3 text-sm font-semibold text-slate-950 transition hover:bg-amber-400">
                    Daftar pemilik laundry
                </a>
            </div>
        </section>
    </main>

    {{-- ===================== FOOTER ===================== --}}
    <footer class="border-t border-slate-200 bg-white">
        <div class="mx-auto flex max-w-6xl flex-col items-center justify-between gap-4 px-6 py-8 text-sm text-slate-500 sm:flex-row">
            <p>&copy; {{ now()->year }} {{ config('app.name', 'Laundry App') }}. Aplikasi kasir & manajemen laundry.</p>
            <div class="flex gap-6">
                <a href="#fitur" class="hover:text-slate-950">Fitur</a>
                <a href="#harga" class="hover:text-slate-950">Harga</a>
                <a href="{{ route('filament.app.auth.login') }}" class="hover:text-slate-950">Masuk</a>
                <a href="{{ route('register') }}" class="hover:text-slate-950">Daftar</a>
            </div>
        </div>
    </footer>
</body>
</html>
