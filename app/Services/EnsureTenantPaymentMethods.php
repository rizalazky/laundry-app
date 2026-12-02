<?php

namespace App\Services;

use App\Models\Tenant;
use Illuminate\Support\Facades\DB;

class EnsureTenantPaymentMethods
{
    private const BUILT_INS = [
        ['code' => 'cash', 'name' => 'Tunai', 'category' => 'cash'],
        ['code' => 'transfer', 'name' => 'Transfer Bank', 'category' => 'transfer'],
        ['code' => 'qris', 'name' => 'QRIS Statis', 'category' => 'qris'],
        ['code' => 'edc_debit', 'name' => 'EDC Debit', 'category' => 'edc_debit'],
        ['code' => 'edc_credit', 'name' => 'EDC Credit', 'category' => 'edc_credit'],\n        ['code' => 'midtrans', 'name' => 'Pembayaran Online (Midtrans)', 'category' => 'gateway', 'processing_type' => 'gateway', 'is_active' => false],
    ];

    public function handle(Tenant $tenant): void
    {
        $now = now();

        DB::table('payment_methods')->insertOrIgnore(array_map(
            fn (array $method): array => [
                'tenant_id' => $tenant->getKey(),
                ...$method,
                'processing_type' => $method['processing_type'] ?? 'manual',
                'available_to_all_branches' => true,
                'is_builtin' => true,
                'is_active' => $method['is_active'] ?? true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            self::BUILT_INS,
        ));
    }
}
