<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Verifikasi Email — {{ config('app.name', 'Laundry App') }}</title>
    @vite('resources/css/filament/app/theme.css')
    @filamentStyles
</head>
<body class="min-h-screen bg-gray-50 font-sans text-gray-950 antialiased dark:bg-gray-950 dark:text-white">
    <main class="mx-auto flex min-h-screen max-w-xl items-center justify-center px-4 py-10">
        <div class="w-full rounded-xl border border-gray-200 bg-white p-6 text-center shadow-sm sm:p-10 dark:border-gray-800 dark:bg-gray-900">
            <p class="text-sm font-semibold uppercase tracking-wider text-primary-600 dark:text-primary-400">Satu langkah lagi</p>
            <h1 class="mt-2 text-2xl font-bold tracking-tight">Verifikasi alamat email Anda</h1>
            <p class="mt-3 text-sm leading-6 text-gray-600 dark:text-gray-400">
                Kami sudah mengirim tautan verifikasi ke <strong>{{ auth()->user()->email }}</strong>.
                Verifikasi email untuk mengaktifkan masa trial dan membuka akses aplikasi.
            </p>

            @if (session('status') === 'verification-link-sent')
                <p class="mt-5 rounded-lg bg-success-50 p-3 text-sm text-success-700 dark:bg-success-950/30 dark:text-success-300">
                    Tautan verifikasi baru berhasil dikirim.
                </p>
            @endif

            @if (session('status') && session('status') !== 'verification-link-sent')
                <p class="mt-5 rounded-lg bg-success-50 p-3 text-sm text-success-700 dark:bg-success-950/30 dark:text-success-300">
                    {{ session('status') }}
                </p>
            @endif

            <form method="POST" action="{{ route('verification.send') }}" class="mt-6">
                @csrf
                <x-filament::button type="submit" class="w-full">
                    Kirim ulang email verifikasi
                </x-filament::button>
            </form>

            <form method="POST" action="{{ route('logout') }}" class="mt-4">
                @csrf
                <x-filament::button type="submit" color="gray" class="w-full">
                    Keluar
                </x-filament::button>
            </form>

            <p class="mt-3 text-xs leading-5 text-gray-500 dark:text-gray-400">
                Salah akun atau email tidak kunjung masuk? Keluar dulu, lalu masuk atau daftar dengan email yang benar.
            </p>
        </div>
    </main>
    @filamentScripts
</body>
</html>
