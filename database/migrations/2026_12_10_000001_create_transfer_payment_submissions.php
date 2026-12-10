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
            $table->unsignedBigInteger('bank_account_id')->nullable()->after('payment_method_id');
            $table->unsignedBigInteger('bank_coa_id')->nullable()->after('bank_account_id');
            $table->json('bank_details_snapshot')->nullable()->after('method_details_snapshot');
            $table->foreign(['bank_account_id', 'tenant_id'], 'payments_bank_tenant_foreign')
                ->references(['id', 'tenant_id'])->on('bank_accounts')->restrictOnDelete();
            $table->foreign(['bank_coa_id', 'tenant_id'], 'payments_bank_coa_tenant_foreign')
                ->references(['id', 'tenant_id'])->on('chart_of_accounts')->restrictOnDelete();
        });

        Schema::create('transfer_payment_submissions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('order_id');
            $table->foreignId('payment_method_id')->constrained('payment_methods')->restrictOnDelete();
            $table->unsignedBigInteger('bank_account_id');
            $table->unsignedBigInteger('bank_coa_id');
            $table->json('bank_details_snapshot');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('verified_by')->nullable();
            $table->unsignedBigInteger('rejected_by')->nullable();
            $table->unsignedBigInteger('payment_id')->nullable()->unique();
            $table->decimal('amount', 12, 2);
            $table->string('proof_path')->nullable();
            $table->string('reference', 255)->nullable();
            $table->text('notes')->nullable();
            $table->string('status', 20)->default('pending');
            $table->boolean('part_of_full_settlement')->default(false);
            $table->string('idempotency_key', 64)->nullable();
            $table->timestamp('submitted_at');
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamps();

            $table->unique(['order_id', 'idempotency_key'], 'transfer_submission_order_idempotency_unique');
            $table->index(['tenant_id', 'status', 'submitted_at'], 'transfer_submission_review_index');
            $table->index(['branch_id', 'submitted_at']);

            $table->foreign(['branch_id', 'tenant_id'], 'transfer_submission_branch_tenant_foreign')
                ->references(['id', 'tenant_id'])->on('branches')->restrictOnDelete();
            $table->foreign('order_id')->references('id')->on('orders')->restrictOnDelete();
            $table->foreign(['bank_account_id', 'tenant_id'], 'transfer_submission_bank_tenant_foreign')
                ->references(['id', 'tenant_id'])->on('bank_accounts')->restrictOnDelete();
            $table->foreign(['bank_coa_id', 'tenant_id'], 'transfer_submission_bank_coa_tenant_foreign')
                ->references(['id', 'tenant_id'])->on('chart_of_accounts')->restrictOnDelete();
            $table->foreign('verified_by')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('rejected_by')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('payment_id')->references('id')->on('payments')->restrictOnDelete();
        });

        $this->restoreSqlitePaymentLedgerTriggers();
    }

    public function down(): void
    {
        Schema::dropIfExists('transfer_payment_submissions');

        Schema::table('payments', function (Blueprint $table): void {
            $table->dropForeign('payments_bank_tenant_foreign');
            $table->dropForeign('payments_bank_coa_tenant_foreign');
            $table->dropColumn(['bank_account_id', 'bank_coa_id', 'bank_details_snapshot']);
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
                SELECT RAISE(ABORT, 'Payment ledger entries cannot be deleted outside an authorized tenant reset.');
            END;
        SQL);
    }
};
