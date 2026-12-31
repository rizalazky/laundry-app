<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table): void {
            $table->unsignedBigInteger('edc_machine_id')->nullable()->after('bank_coa_id');
            $table->json('edc_machine_snapshot')->nullable()->after('bank_details_snapshot');
            $table->foreign(['edc_machine_id', 'tenant_id'], 'payments_edc_machine_tenant_foreign')
                ->references(['id', 'tenant_id'])->on('edc_machines')->restrictOnDelete();
        });

        $this->restoreSqlitePaymentLedgerTriggers();
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table): void {
            $table->dropForeign('payments_edc_machine_tenant_foreign');
            $table->dropColumn(['edc_machine_id', 'edc_machine_snapshot']);
        });

        $this->restoreSqlitePaymentLedgerTriggers();
    }

    private function restoreSqlitePaymentLedgerTriggers(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            return;
        }

        DB::unprepared('DROP TRIGGER IF EXISTS payments_prevent_update');
        DB::unprepared('DROP TRIGGER IF EXISTS payments_prevent_replace');
        DB::unprepared('DROP TRIGGER IF EXISTS payments_prevent_delete');

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER payments_prevent_update
            BEFORE UPDATE ON payments
            BEGIN
                SELECT RAISE(ABORT, 'Payment ledger entries cannot be modified.');
            END;
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER payments_prevent_replace
            BEFORE INSERT ON payments
            WHEN EXISTS (
                SELECT 1 FROM payments WHERE id = NEW.id
            ) OR (
                NEW.idempotency_key IS NOT NULL
                AND EXISTS (
                    SELECT 1
                    FROM payments
                    WHERE order_id = NEW.order_id
                      AND idempotency_key = NEW.idempotency_key
                )
            )
            BEGIN
                SELECT RAISE(ABORT, 'Payment ledger entries cannot be replaced.');
            END;
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER payments_prevent_delete
            BEFORE DELETE ON payments
            WHEN NOT EXISTS (
                SELECT 1 FROM tenant_reset_authorizations
                WHERE tenant_id = OLD.tenant_id
            )
            BEGIN
                SELECT RAISE(ABORT, 'Payment ledger entries cannot be deleted.');
            END;
        SQL);
    }
};
