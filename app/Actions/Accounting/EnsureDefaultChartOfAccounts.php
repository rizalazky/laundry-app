<?php

namespace App\Actions\Accounting;

use App\Models\Tenant;
use DomainException;
use Illuminate\Support\Facades\DB;

class EnsureDefaultChartOfAccounts
{
    /**
     * Starter accounts retained for compatibility with existing posting flows.
     * Existing account rows remain posting accounts; category rows are added
     * above them so historical journal foreign keys and balances are untouched.
     *
     * @var list<array{code: string, name: string, account_type: string}>
     */
    private const DEFAULT_ACCOUNTS = [
        ['code' => '1000', 'name' => 'Kas', 'account_type' => 'asset'],
        ['code' => '1010', 'name' => 'Bank', 'account_type' => 'asset'],
        ['code' => '1020', 'name' => 'Saldo QRIS / E-Wallet', 'account_type' => 'asset'],
        ['code' => '1030', 'name' => 'Piutang Settlement EDC', 'account_type' => 'asset'],
        ['code' => '1100', 'name' => 'Piutang Usaha', 'account_type' => 'asset'],
        ['code' => '1200', 'name' => 'Persediaan Bahan', 'account_type' => 'asset'],
        ['code' => '1500', 'name' => 'Peralatan', 'account_type' => 'asset'],
        ['code' => '2000', 'name' => 'Utang Usaha', 'account_type' => 'liability'],
        ['code' => '2100', 'name' => 'Utang Pajak', 'account_type' => 'liability'],
        ['code' => '3000', 'name' => 'Modal Pemilik', 'account_type' => 'equity'],
        ['code' => '3100', 'name' => 'Prive', 'account_type' => 'equity'],
        ['code' => '3200', 'name' => 'Saldo Laba', 'account_type' => 'equity'],
        ['code' => '3300', 'name' => 'Distribusi Laba Investor', 'account_type' => 'equity'],
        ['code' => '4000', 'name' => 'Pendapatan Jasa Laundry', 'account_type' => 'revenue'],
        ['code' => '4050', 'name' => 'Diskon Penjualan', 'account_type' => 'revenue'],
        ['code' => '4060', 'name' => 'Retur Penjualan', 'account_type' => 'revenue'],
        ['code' => '4100', 'name' => 'Pendapatan Lain-lain', 'account_type' => 'revenue'],
        ['code' => '5000', 'name' => 'Beban Bahan', 'account_type' => 'expense'],
        ['code' => '5100', 'name' => 'Beban Gaji', 'account_type' => 'expense'],
        ['code' => '5200', 'name' => 'Beban Sewa', 'account_type' => 'expense'],
        ['code' => '5300', 'name' => 'Beban Listrik dan Air', 'account_type' => 'expense'],
        ['code' => '5400', 'name' => 'Beban Operasional', 'account_type' => 'expense'],
        ['code' => '5500', 'name' => 'Beban MDR', 'account_type' => 'expense'],
    ];

    /**
     * High-level categories based on the five account classes in the supplied
     * specification. Detailed reference COA codes/names will be mapped separately.
     *
     * @var list<array{code: string, name: string, account_type: string, parent: ?string}>
     */
    private const GROUP_ACCOUNTS = [
        ['code' => 'G100', 'name' => 'Aset', 'account_type' => 'asset', 'parent' => null],
        ['code' => 'G110', 'name' => 'Kas', 'account_type' => 'asset', 'parent' => 'G100'],
        ['code' => 'G120', 'name' => 'Bank', 'account_type' => 'asset', 'parent' => 'G100'],
        ['code' => 'G130', 'name' => 'Uang Virtual & Clearing', 'account_type' => 'asset', 'parent' => 'G100'],
        ['code' => 'G140', 'name' => 'Piutang', 'account_type' => 'asset', 'parent' => 'G100'],
        ['code' => 'G150', 'name' => 'Persediaan', 'account_type' => 'asset', 'parent' => 'G100'],
        ['code' => 'G160', 'name' => 'Aset Tetap', 'account_type' => 'asset', 'parent' => 'G100'],
        ['code' => 'G200', 'name' => 'Kewajiban', 'account_type' => 'liability', 'parent' => null],
        ['code' => 'G210', 'name' => 'Utang Usaha', 'account_type' => 'liability', 'parent' => 'G200'],
        ['code' => 'G220', 'name' => 'Utang Pajak', 'account_type' => 'liability', 'parent' => 'G200'],
        ['code' => 'G300', 'name' => 'Ekuitas', 'account_type' => 'equity', 'parent' => null],
        ['code' => 'G310', 'name' => 'Modal', 'account_type' => 'equity', 'parent' => 'G300'],
        ['code' => 'G320', 'name' => 'Saldo Laba & Distribusi', 'account_type' => 'equity', 'parent' => 'G300'],
        ['code' => 'G400', 'name' => 'Pendapatan', 'account_type' => 'revenue', 'parent' => null],
        ['code' => 'G410', 'name' => 'Pendapatan Jasa', 'account_type' => 'revenue', 'parent' => 'G400'],
        ['code' => 'G420', 'name' => 'Pendapatan Lainnya', 'account_type' => 'revenue', 'parent' => 'G400'],
        ['code' => 'G500', 'name' => 'Biaya', 'account_type' => 'expense', 'parent' => null],
        ['code' => 'G510', 'name' => 'Biaya Operasional', 'account_type' => 'expense', 'parent' => 'G500'],
        ['code' => 'G520', 'name' => 'Biaya SDM', 'account_type' => 'expense', 'parent' => 'G500'],
        ['code' => 'G530', 'name' => 'Biaya Bank & Pembayaran', 'account_type' => 'expense', 'parent' => 'G500'],
    ];

    /** @var array<string, string> */
    private const ACCOUNT_GROUPS = [
        '1000' => 'G110', '1010' => 'G120', '1020' => 'G130', '1030' => 'G130',
        '1100' => 'G140', '1200' => 'G150', '1500' => 'G160',
        '2000' => 'G210', '2100' => 'G220',
        '3000' => 'G310', '3100' => 'G320', '3200' => 'G320', '3300' => 'G320',
        '4000' => 'G410', '4050' => 'G410', '4060' => 'G410', '4100' => 'G420',
        '5000' => 'G510', '5100' => 'G520', '5200' => 'G510',
        '5300' => 'G510', '5400' => 'G510', '5500' => 'G530',
    ];

    public function handle(Tenant|int $tenant): void
    {
        $tenantId = $tenant instanceof Tenant ? $tenant->getKey() : $tenant;
        $now = now();

        foreach (self::DEFAULT_ACCOUNTS as $account) {
            DB::table('chart_of_accounts')->insertOrIgnore([
                'tenant_id' => $tenantId,
                'code' => $account['code'],
                'name' => $account['name'],
                'account_type' => $account['account_type'],
                'is_system' => true,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $groupIds = [];

        foreach (self::GROUP_ACCOUNTS as $group) {
            $parentId = $group['parent'] === null ? null : ($groupIds[$group['parent']] ?? null);

            if ($group['parent'] !== null && $parentId === null) {
                throw new DomainException('Parent kategori COA tidak berhasil diprovisikan: '.$group['parent']);
            }

            DB::table('chart_of_accounts')->insertOrIgnore([
                'tenant_id' => $tenantId,
                'parent_id' => $parentId,
                'code' => $group['code'],
                'name' => $group['name'],
                'account_type' => $group['account_type'],
                'is_group' => true,
                'is_system' => true,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $storedGroup = DB::table('chart_of_accounts')
                ->where('tenant_id', $tenantId)
                ->where('code', $group['code'])
                ->first();

            if ($storedGroup === null || ! $storedGroup->is_group || $storedGroup->account_type !== $group['account_type']) {
                throw new DomainException('Kode kategori COA telah digunakan oleh akun yang tidak sesuai: '.$group['code']);
            }

            $groupIds[$group['code']] = (int) $storedGroup->id;
        }

        $this->ensureEmployeeLoanReceivableAccount($tenantId, $groupIds['G140'], $now);

        foreach (self::ACCOUNT_GROUPS as $accountCode => $groupCode) {
            $accountId = DB::table('chart_of_accounts')
                ->where('tenant_id', $tenantId)
                ->where('code', $accountCode)
                ->value('id');

            if ($accountId !== null) {
                DB::table('chart_of_accounts')
                    ->where('tenant_id', $tenantId)
                    ->where('id', $accountId)
                    ->whereNull('parent_id')
                    ->update(['parent_id' => $groupIds[$groupCode], 'updated_at' => $now]);
            }
        }
    }

    private function ensureEmployeeLoanReceivableAccount(int $tenantId, int $parentId, mixed $now): void
    {
        $attributes = [
            'tenant_id' => $tenantId,
            'branch_id' => null,
            'parent_id' => $parentId,
            'code' => '1110',
            'name' => 'Piutang Kasbon Karyawan',
            'account_type' => 'asset',
            'is_group' => false,
            'is_system' => true,
            'is_active' => true,
        ];

        DB::table('chart_of_accounts')->insertOrIgnore([
            ...$attributes,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $account = DB::table('chart_of_accounts')
            ->where('tenant_id', $tenantId)
            ->where('code', '1110')
            ->first();

        $isValid = $account !== null
            && $account->branch_id === null
            && (int) $account->parent_id === $parentId
            && $account->name === $attributes['name']
            && $account->account_type === $attributes['account_type']
            && ! (bool) $account->is_group
            && (bool) $account->is_system
            && (bool) $account->is_active;

        if (! $isValid) {
            throw new DomainException(
                'Kode COA 1110 telah digunakan atau konfigurasinya tidak sesuai. '
                .'Periksa akun Piutang Kasbon Karyawan pada tenant ini sebelum melanjutkan.',
            );
        }
    }
}
