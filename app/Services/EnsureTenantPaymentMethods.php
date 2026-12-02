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
        ['code' => 'edc_credit', 'name' => 'EDC Credit', 'category' => 'edc_credit'],
    ];

    public function handle(Tenant $tenant): void
    {
        $now = now();

        DB::table('payment_methods')->insertOrIgnore(array_map(
            fn (array $method): array => [
                'tenant_id' => $tenant->getKey(),
                ...$method,
                'processing_type' => 'manual',
                'available_to_all_branches' => true,
                'is_builtin' => true,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            self::BUILT_INS,
        ));
    }
}
