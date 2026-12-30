<?php

namespace App\Support;

use App\Filament\App\Pages\PaymentGatewaySettings;
use App\Filament\App\Resources\Services\ServiceResource;
use App\Filament\Owner\Resources\Branches\BranchResource;
use App\Filament\Owner\Resources\Orders\OrderResource;
use App\Filament\Owner\Resources\Users\UserResource;
use App\Models\Branch;
use App\Models\Order;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\TenantPaymentGatewayConfiguration;
use App\Models\User;

/**
 * Langkah awal owner baru, terdeteksi otomatis dari data tenant.
 *
 * Langkah inti (wajib) menentukan progress dan kapan checklist hilang;
 * langkah opsional hanya panduan tambahan dan tidak menahan checklist.
 */
class OwnerOnboardingChecklist
{
    private const DISMISSED_SETTING = 'onboarding_checklist_dismissed_user_ids';

    /**
     * @return array<int, array{key: string, title: string, description: string, completed: bool, optional: bool, action_label: string, url: string}>
     */
    public static function steps(Tenant $tenant): array
    {
        $outlet = Branch::query()
            ->where('tenant_id', $tenant->getKey())
            ->where('is_workshop', false)
            ->where('is_active', true)
            ->oldest('id')
            ->first();

        $hasService = Service::query()
            ->where('tenant_id', $tenant->getKey())
            ->where('is_active', true)
            ->exists();

        $hasCashier = User::query()
            ->where('tenant_id', $tenant->getKey())
            ->where('role', 'cashier')
            ->where('is_active', true)
            ->exists();

        $hasOrder = Order::query()
            ->where('tenant_id', $tenant->getKey())
            ->exists();

        $hasPaymentGateway = TenantPaymentGatewayConfiguration::query()
            ->where('tenant_id', $tenant->getKey())
            ->where('is_active', true)
            ->get()
            ->contains(fn (TenantPaymentGatewayConfiguration $config): bool => $config->isConfigured());

        $hasWorkshop = Branch::query()
            ->where('tenant_id', $tenant->getKey())
            ->where('is_workshop', true)
            ->where('is_active', true)
            ->exists();

        return [
            [
                'key' => 'outlet',
                'title' => 'Lengkapi profil outlet pertama',
                'description' => 'Pastikan nama, nomor WhatsApp, dan alamat outlet sudah benar agar tampil di nota dan halaman tracking pelanggan.',
                'completed' => $outlet !== null
                    && filled($outlet->phone)
                    && filled($outlet->address),
                'optional' => false,
                'action_label' => $outlet === null ? 'Buat Outlet' : 'Lengkapi Outlet',
                'url' => $outlet === null
                    ? BranchResource::getUrl('create', ['tenant' => $tenant], panel: 'owner')
                    : BranchResource::getUrl('edit', ['tenant' => $tenant, 'record' => $outlet], panel: 'owner'),
            ],
            [
                'key' => 'service',
                'title' => 'Buat layanan & harga pertama',
                'description' => 'Tambahkan layanan seperti cuci kiloan atau satuan beserta harganya, supaya kasir bisa membuat order.',
                'completed' => $hasService,
                'optional' => false,
                'action_label' => 'Buat Layanan',
                'url' => ServiceResource::getUrl('create', ['tenant' => $tenant], panel: 'owner'),
            ],
            [
                'key' => 'cashier',
                'title' => 'Tambah karyawan kasir',
                'description' => 'Buat akun kasir untuk outlet Anda. Kasir yang akan menginput order pelanggan di POS.',
                'completed' => $hasCashier,
                'optional' => false,
                'action_label' => 'Tambah Karyawan',
                'url' => UserResource::getUrl('create', ['tenant' => $tenant], panel: 'owner'),
            ],
            [
                'key' => 'order',
                'title' => 'Buat order pertama',
                'description' => 'Minta kasir membuat order pertama di POS, atau pantau order yang masuk dari halaman Pesanan.',
                'completed' => $hasOrder,
                'optional' => false,
                'action_label' => 'Lihat Pesanan',
                'url' => OrderResource::getUrl('index', ['tenant' => $tenant], panel: 'owner'),
            ],
            [
                'key' => 'payment_gateway',
                'title' => 'Atur pembayaran QRIS (Midtrans)',
                'description' => 'Hubungkan akun Midtrans usaha Anda agar pelanggan bisa membayar QRIS dari halaman tracking.',
                'completed' => $hasPaymentGateway,
                'optional' => true,
                'action_label' => 'Atur Payment Gateway',
                'url' => PaymentGatewaySettings::getUrl(['tenant' => $tenant], panel: 'owner'),
            ],
            [
                'key' => 'workshop',
                'title' => 'Tambah workshop produksi',
                'description' => 'Bila produksi dipusatkan di tempat terpisah, tambahkan workshop dan tetapkan sebagai tujuan paket produksi outlet.',
                'completed' => $hasWorkshop,
                'optional' => true,
                'action_label' => 'Tambah Workshop',
                'url' => BranchResource::getUrl('create', ['tenant' => $tenant], panel: 'owner'),
            ],
        ];
    }

    public static function coreProgressPercent(Tenant $tenant): int
    {
        $core = array_filter(self::steps($tenant), fn (array $step): bool => ! $step['optional']);

        if ($core === []) {
            return 100;
        }

        $completed = count(array_filter($core, fn (array $step): bool => $step['completed']));

        return (int) round($completed / count($core) * 100);
    }

    public static function isCoreComplete(Tenant $tenant): bool
    {
        return self::coreProgressPercent($tenant) === 100;
    }

    public static function isDismissed(Tenant $tenant, User $user): bool
    {
        $dismissed = $tenant->getGeneralSetting(self::DISMISSED_SETTING, []);

        return is_array($dismissed)
            && in_array((int) $user->getKey(), array_map('intval', $dismissed), true);
    }

    public static function dismiss(Tenant $tenant, User $user): void
    {
        $dismissed = $tenant->getGeneralSetting(self::DISMISSED_SETTING, []);
        $dismissed = is_array($dismissed) ? array_map('intval', $dismissed) : [];

        if (! in_array((int) $user->getKey(), $dismissed, true)) {
            $dismissed[] = (int) $user->getKey();
        }

        $tenant->updateGeneralSettings([self::DISMISSED_SETTING => $dismissed]);
    }

    public static function shouldShow(Tenant $tenant, User $user): bool
    {
        return ! self::isDismissed($tenant, $user)
            && ! self::isCoreComplete($tenant);
    }
}
