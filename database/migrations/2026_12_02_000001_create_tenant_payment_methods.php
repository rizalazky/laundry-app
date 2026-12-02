<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const BUILT_INS = [
        ['code' => 'cash', 'name' => 'Tunai', 'category' => 'cash'],
        ['code' => 'transfer', 'name' => 'Transfer Bank', 'category' => 'transfer'],
        ['code' => 'qris', 'name' => 'QRIS Statis', 'category' => 'qris'],
        ['code' => 'edc_debit', 'name' => 'EDC Debit', 'category' => 'edc_debit'],
        ['code' => 'edc_credit', 'name' => 'EDC Credit', 'category' => 'edc_credit'],
    ];

    public function up(): void
    {
        Schema::create('payment_methods', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('code', 64);
            $table->string('name', 100);
            $table->string('category', 24);
            $table->string('processing_type', 16)->default('manual');
            $table->text('instructions')->nullable();
            $table->string('bank_name', 100)->nullable();
            $table->string('account_number', 100)->nullable();
            $table->string('account_holder', 100)->nullable();
            $table->boolean('available_to_all_branches')->default(true);
            $table->boolean('is_builtin')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['tenant_id', 'code']);
            $table->index(['tenant_id', 'is_active', 'processing_type']);
        });

        Schema::create('payment_method_branches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('payment_method_id')->constrained('payment_methods')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->unique(['tenant_id', 'payment_method_id', 'branch_id'], 'payment_method_branch_unique');
            $table->index(['tenant_id', 'branch_id']);
        });

        Schema::table('payments', function (Blueprint $table): void {
            $table->foreignId('payment_method_id')
                ->nullable()
                ->after('method')
                ->constrained('payment_methods')
                ->restrictOnDelete();
            $table->string('method_name_snapshot', 100)->nullable()->after('payment_method_id');
            $table->json('method_details_snapshot')->nullable()->after('method_name_snapshot');
        });

        $this->restoreSqlitePaymentLedgerTriggers();

        $now = now();

        foreach (DB::table('tenants')->select('id')->orderBy('id')->cursor() as $tenant) {
            foreach (self::BUILT_INS as $method) {
                DB::table('payment_methods')->insertOrIgnore([
                    'tenant_id' => $tenant->id,
                    'code' => $method['code'],
                    'name' => $method['name'],
                    'category' => $method['category'],
                    'processing_type' => 'manual',
                    'available_to_all_branches' => true,
                    'is_builtin' => true,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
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
            BEGIN
                SELECT RAISE(ABORT, 'Payment ledger entries cannot be deleted.');
            END;
        SQL);
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('payment_method_id');
            $table->dropColumn(['method_name_snapshot', 'method_details_snapshot']);
        });

        Schema::dropIfExists('payment_method_branches');
        Schema::dropIfExists('payment_methods');

        $this->restoreSqlitePaymentLedgerTriggers();
    }
};
